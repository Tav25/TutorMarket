<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Private 1:1 student/tutor text conversations; independent of the financial schema. */
final class Messenger {
    private const SCHEMA='marlevox_messenger_schema';
    private const VERSION=1;
    private const PAGE=50;

    public static function table(string $name): string {
        global $wpdb;
        if (!in_array($name,['conversations','messages'],true)) throw new \InvalidArgumentException('Unknown messenger table');
        return $wpdb->prefix.'marlevox_'.$name;
    }

    /** Lazy schema install: a failure here never disables the rest of MarleVox. */
    public static function migrate(): void {
        if ((int)get_option(self::SCHEMA,0)===self::VERSION) return;
        global $wpdb;
        $lock='mv_msg_schema_'.md5($wpdb->prefix);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) throw new \RuntimeException('Messenger schema busy');
        try {
            wp_cache_delete(self::SCHEMA,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            if ((int)get_option(self::SCHEMA,0)===self::VERSION) return;
            require_once ABSPATH.'wp-admin/includes/upgrade.php';
            $c=self::table('conversations');$m=self::table('messages');$charset=$wpdb->get_charset_collate();
            dbDelta("CREATE TABLE $c (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 student_id bigint unsigned NOT NULL,
 tutor_id bigint unsigned NOT NULL,
 last_message_id bigint unsigned NOT NULL DEFAULT 0,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY pair (student_id,tutor_id),
 KEY student_recent (student_id,last_message_id),
 KEY tutor_recent (tutor_id,last_message_id)
) ENGINE=InnoDB $charset;");
            if ($wpdb->last_error) throw new \RuntimeException('Conversation schema error');
            dbDelta("CREATE TABLE $m (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 conversation_id bigint unsigned NOT NULL,
 sender_id bigint unsigned NOT NULL,
 recipient_id bigint unsigned NOT NULL,
 client_key varchar(64) NOT NULL,
 body text NOT NULL,
 created_at datetime NOT NULL,
 read_at datetime DEFAULT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY sender_request (sender_id,client_key),
 KEY thread (conversation_id,id),
 KEY unread (recipient_id,read_at,conversation_id,id),
 KEY sender_recent (sender_id,created_at)
) ENGINE=InnoDB $charset;");
            if ($wpdb->last_error) throw new \RuntimeException('Message schema error');
            foreach ([$c,$m] as $table) {
                $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
                if (strtoupper((string)$engine)!=='INNODB') throw new \RuntimeException('Messenger table missing');
            }
            update_option(self::SCHEMA,self::VERSION,false);
            if ((int)get_option(self::SCHEMA,0)!==self::VERSION) throw new \RuntimeException('Messenger schema not saved');
        } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }

    public static function role(int $user): string {
        if (!$user || !Auth::verified($user) || user_can($user,'manage_options') || user_can($user,'tcs_manage')) return '';
        if (Auth::role($user,'student')) return 'student';
        if (Auth::role($user,'tutor')) return 'tutor';
        return '';
    }
    private static function pair(int $user,int $peer): array {
        $role=self::role($user);
        if ($role==='' || !$peer || $peer===$user) throw new \DomainException('Диалог недоступен.');
        return $role==='student'?[$user,$peer]:[$peer,$user];
    }
    private static function row(string $sql): ?object {
        global $wpdb;$result=$wpdb->get_row($sql);
        if ($wpdb->last_error) throw new \RuntimeException('Messenger database read failed');
        return $result;
    }
    private static function rows(string $sql): array {
        global $wpdb;$result=$wpdb->get_results($sql);
        if ($wpdb->last_error || !is_array($result)) throw new \RuntimeException('Messenger database read failed');
        return $result;
    }
    private static function conversation(int $student,int $tutor): ?object {
        global $wpdb;$c=self::table('conversations');
        return self::row($wpdb->prepare("SELECT * FROM $c WHERE student_id=%d AND tutor_id=%d",$student,$tutor));
    }
    private static function booked(int $student,int $tutor): bool {
        global $wpdb;$b=Database::table('bookings');
        $row=self::row($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND tutor_id=%d LIMIT 1",$student,$tutor));
        return $row!==null;
    }
    private static function published(int $tutor): bool {
        $id=Profiles::profileId($tutor);
        return $id>0 && get_post_status($id)==='publish';
    }
    /** An existing dialog is readable by its members even if the other account is inactive.
     * Starting a dialog: student -> published tutor; tutor -> own booked student.
     */
    private static function access(int $user,int $peer): array {
        [$student,$tutor]=self::pair($user,$peer);
        $conversation=self::conversation($student,$tutor);
        $active=self::role($student)==='student' && self::role($tutor)==='tutor';
        if (!$conversation && (!$active || !(($user===$student && self::published($tutor)) || self::booked($student,$tutor)))) throw new \DomainException('Диалог недоступен.');
        return [$student,$tutor,$conversation,$active];
    }
    private static function person(int $id,string $role): array {
        $account=get_userdata($id);$name=$account?($account->display_name?:'Пользователь'):'Аккаунт удалён';$photo='';
        if ($role==='tutor' && $account) {
            $profile=Profiles::profileId($id);
            if ($profile && get_post_status($profile)==='publish') {
                $name=get_the_title($profile)?:$name;
                $photo=get_the_post_thumbnail_url($profile,'thumbnail')?:'';
            }
        }
        return ['id'=>$id,'name'=>wp_strip_all_tags($name),'role'=>$role,'photo'=>$photo?wp_make_link_relative($photo):''];
    }
    private static function message(object $row,int $user): array {
        return ['id'=>(int)$row->id,'mine'=>(int)$row->sender_id===$user,'body'=>(string)$row->body,
            'created_at'=>str_replace(' ','T',$row->created_at).'Z','read'=>$row->read_at!==null];
    }
    public static function unread(int $user): int {
        global $wpdb;$m=self::table('messages');$c=self::table('conversations');
        $role=self::role($user);if ($role==='') throw new \DomainException('Нет доступа.');
        $column=$role==='student'?'student_id':'tutor_id';
        $row=self::row($wpdb->prepare("SELECT COUNT(*) AS n FROM $m m JOIN $c c ON c.id=m.conversation_id WHERE m.recipient_id=%d AND m.read_at IS NULL AND c.$column=%d",$user,$user));
        return (int)$row->n;
    }
    public static function dialogs(int $user,int $before=0): array {
        global $wpdb;$c=self::table('conversations');$m=self::table('messages');
        $role=self::role($user);if ($role==='') throw new \DomainException('Нет доступа.');
        $column=$role==='student'?'student_id':'tutor_id';$other=$role==='student'?'tutor_id':'student_id';$otherRole=$role==='student'?'tutor':'student';
        $limit=self::PAGE+1;
        $cursor=$before?$wpdb->prepare(' AND c.last_message_id<%d',$before):'';
        $rows=self::rows($wpdb->prepare("SELECT c.$other AS peer,c.last_message_id,m.body,m.created_at,m.sender_id,
 (SELECT COUNT(*) FROM $m u WHERE u.conversation_id=c.id AND u.recipient_id=%d AND u.read_at IS NULL) AS unread
 FROM $c c JOIN $m m ON m.id=c.last_message_id WHERE c.$column=%d $cursor ORDER BY c.last_message_id DESC LIMIT %d",$user,$user,$limit));
        $more=count($rows)>self::PAGE;$rows=array_slice($rows,0,self::PAGE);$items=[];
        foreach ($rows as $row) {
            $person=self::person((int)$row->peer,$otherRole);
            $items[]=$person+['last_id'=>(int)$row->last_message_id,'preview'=>mb_substr((string)$row->body,0,120),
                'mine'=>(int)$row->sender_id===$user,'created_at'=>str_replace(' ','T',$row->created_at).'Z','unread'=>(int)$row->unread];
        }
        return ['dialogs'=>$items,'next'=>$more?(int)end($rows)->last_message_id:0,'unread'=>self::unread($user)];
    }

    public static function thread(int $user,int $peer,int $after=0,int $before=0): array {
        global $wpdb;$m=self::table('messages');
        [$student,$tutor,$c,$active]=self::access($user,$peer);
        $person=self::person($peer,$user===$student?'tutor':'student');
        $rows=[];$more=false;$readThrough=0;
        if ($c) {
            $where=$wpdb->prepare('conversation_id=%d',(int)$c->id);
            if ($after) $where.=$wpdb->prepare(' AND id>%d',$after);
            elseif ($before) $where.=$wpdb->prepare(' AND id<%d',$before);
            $order=$after?'ASC':'DESC';
            $rows=self::rows("SELECT * FROM $m WHERE $where ORDER BY id $order LIMIT ".(self::PAGE+1));
            $more=count($rows)>self::PAGE;$rows=array_slice($rows,0,self::PAGE);
            if (!$after) $rows=array_reverse($rows);
            $read=self::row($wpdb->prepare("SELECT COALESCE(MAX(id),0) AS n FROM $m WHERE conversation_id=%d AND sender_id=%d AND read_at IS NOT NULL",(int)$c->id,$user));
            $readThrough=(int)$read->n;
        }
        return ['person'=>$person,'can_send'=>$active,'messages'=>array_map(static fn($r)=>self::message($r,$user),$rows),
            'more'=>$more,'read_through'=>$readThrough];
    }
    public static function send(int $user,int $peer,string $text,string $key): array {
        global $wpdb;$m=self::table('messages');$c=self::table('conversations');
        $text=trim(str_replace(["\r\n","\r"],"\n",$text));
        if ($text==='' || !preg_match('//u',$text) || mb_strlen($text)>4000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$text)) throw new \DomainException('Введите сообщение от 1 до 4000 символов.');
        if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D',$key)) throw new \DomainException('Обновите страницу и повторите отправку.');
        [$student,$tutor,, $active]=self::access($user,$peer);
        if (!$active) throw new \DomainException('Отправка недоступна.');
        $lock='mv_msg_sender_'.md5($wpdb->prefix.'|'.$user);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$lock))!==1) throw new \DomainException('Повторите отправку через несколько секунд.');
        try {
            return Database::transaction(static function() use ($wpdb,$m,$c,$user,$peer,$text,$key,$student,$tutor) {
                // Duplicate retry returns the saved message, never a second copy.
                $old=self::row($wpdb->prepare("SELECT * FROM $m WHERE sender_id=%d AND client_key=%s",$user,$key));
                if ($old) {
                    if ((int)$old->recipient_id!==$peer || $old->body!==$text) throw new \DomainException('Этот ключ отправки уже использован.');
                    return self::message($old,$user);
                }
                $recent=self::row($wpdb->prepare("SELECT COUNT(*) AS n FROM $m WHERE sender_id=%d AND created_at>=%s",$user,gmdate('Y-m-d H:i:s',time()-60)));
                if ((int)$recent->n>=20) throw new \DomainException('Слишком много сообщений. Подождите минуту.');
                Database::query($wpdb->prepare("INSERT INTO $c (student_id,tutor_id,created_at) VALUES (%d,%d,%s) ON DUPLICATE KEY UPDATE id=id",$student,$tutor,Database::now()));
                $dialog=self::row($wpdb->prepare("SELECT id FROM $c WHERE student_id=%d AND tutor_id=%d FOR UPDATE",$student,$tutor));
                if (!$dialog) throw new \RuntimeException('Conversation missing');
                $now=Database::now();
                if ($wpdb->insert($m,['conversation_id'=>(int)$dialog->id,'sender_id'=>$user,'recipient_id'=>$peer,'client_key'=>$key,'body'=>$text,'created_at'=>$now])===false) throw new \RuntimeException('Message insert failed');
                $id=(int)$wpdb->insert_id;
                Database::query($wpdb->prepare("UPDATE $c SET last_message_id=%d WHERE id=%d",$id,(int)$dialog->id));
                return self::message((object)['id'=>$id,'sender_id'=>$user,'body'=>$text,'created_at'=>$now,'read_at'=>null],$user);
            });
        } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
    /** Mark only messages addressed to this user in the requested dialog up through a displayed ID. */
    public static function markRead(int $user,int $peer,int $through): int {
        global $wpdb;$m=self::table('messages');
        [,, $c]=self::access($user,$peer);
        if ($c && $through>0) Database::query($wpdb->prepare("UPDATE $m SET read_at=%s WHERE conversation_id=%d AND recipient_id=%d AND id<=%d AND read_at IS NULL",Database::now(),(int)$c->id,$user,$through));
        return self::unread($user);
    }

    public static function hooks(): void {
        add_action('rest_api_init',static function() {
            register_rest_route('marlevox/v1','/messages',[
                'methods'=>'POST',
                'permission_callback'=>static fn()=>self::role(get_current_user_id())!=='',
                'callback'=>[self::class,'api'],
            ]);
        });
    }
    public static function api(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
        $user=get_current_user_id();
        if (self::role($user)==='') return new \WP_Error('mv_forbidden','Войдите в личный кабинет.',['status'=>403]);
        try {
            self::migrate();$params=$request->get_json_params();
            if (!is_array($params)) throw new \DomainException('Некорректный запрос.');
            $id=static fn($key)=>isset($params[$key])&&is_scalar($params[$key])?max(0,(int)$params[$key]):0;
            $value=static fn($key)=>isset($params[$key])&&is_string($params[$key])?$params[$key]:'';
            $peer=$id('peer');
            $result=match($value('action')) {
                'list'=>self::dialogs($user,$id('before')),
                'thread'=>self::thread($user,$peer,$id('after'),$id('before')),
                'send'=>['message'=>self::send($user,$peer,$value('body'),$value('key'))],
                'read'=>['unread'=>self::markRead($user,$peer,$id('through'))],
                'unread'=>['unread'=>self::unread($user)],
                default=>throw new \DomainException('Неизвестный запрос.'),
            };
            $response=new \WP_REST_Response($result,200);
            $response->header('Cache-Control','private, no-store');
            return $response;
        } catch (\DomainException $e) {return new \WP_Error('mv_message_request',$e->getMessage(),['status'=>400]);}
        catch (\Throwable $e) {error_log('MarleVox messenger: database or schema error');return new \WP_Error('mv_message_error','Сообщения временно недоступны. Повторите позже.',['status'=>503]);}
    }

    public static function link(string $role,int $peer): string {
        return Dashboard::link($role,'messages',['peer'=>$peer]);
    }
    public static function button(int $tutor): string {
        if (self::role(get_current_user_id())!=='student' || !Auth::role($tutor,'tutor')) return '';
        return '<a class="button mv-message-link" href="'.esc_url(self::link('student',$tutor)).'">Написать преподавателю</a>';
    }
    public static function assets(): string {
        $config=['url'=>wp_make_link_relative(rest_url('marlevox/v1/messages')),'nonce'=>wp_create_nonce('wp_rest')];
        $base=plugins_url('assets/',dirname(__DIR__).'/tutor-core-system.php');
        return '<link rel="stylesheet" href="'.esc_url($base.'messenger.css?v='.VERSION).'"><span hidden data-mv-message-config="'.esc_attr(wp_json_encode($config)).'"></span><script src="'.esc_url($base.'messenger.js?v='.VERSION).'" defer></script>';
    }
    public static function render(int $user): string {
        if ($user!==get_current_user_id() || self::role($user)==='') return '<p>Нет доступа к сообщениям.</p>';
        $peer=isset($_GET['peer'])&&is_scalar($_GET['peer'])?absint($_GET['peer']):0;
        return '<div class="mv-messenger" data-mv-messenger data-peer="'.$peer.'">
            <aside class="mv-msg-sidebar" aria-label="Диалоги"><div class="mv-msg-list-head"><h2>Диалоги</h2><p data-list-status role="status"></p></div>
            <div class="mv-msg-list" data-msg-list></div><button type="button" class="mv-msg-more" data-msg-more hidden>Ещё диалоги</button></aside>
            <div class="mv-msg-thread" data-msg-thread><header class="mv-msg-header"><button type="button" class="mv-msg-back" data-msg-back aria-label="К диалогам">←</button><div class="mv-msg-person" data-msg-person>Выберите диалог</div></header>
            <div class="mv-msg-history" data-msg-history role="log" aria-label="История сообщений" aria-live="polite">
            <button type="button" class="mv-msg-older" data-msg-older hidden>Загрузить предыдущие</button><div data-msg-items></div><p class="mv-msg-empty" data-msg-empty>Здесь появится переписка.</p></div>
            <div class="mv-msg-notice" data-msg-status role="status"></div><form class="mv-msg-form" data-msg-form hidden><label class="mv-msg-sr" for="mv-message-text">Сообщение</label><textarea id="mv-message-text" rows="2" maxlength="4000" placeholder="Написать сообщение…" required></textarea><button type="submit">Отправить</button></form></div>
            <noscript>Для переписки включите JavaScript.</noscript></div>';
    }
}

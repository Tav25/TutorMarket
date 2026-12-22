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
        $p=Database::table('packages');
        $row=self::row($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND tutor_id=%d UNION ALL SELECT id FROM $p WHERE student_id=%d AND tutor_id=%d LIMIT 1",$student,$tutor,$student,$tutor));
        return $row!==null;
    }
    private static function publicProfile(int $tutor): int {
        $ids=get_posts(['post_type'=>'tutor_profile','post_status'=>'publish','author'=>$tutor,'fields'=>'ids','numberposts'=>1,'orderby'=>'ID','order'=>'ASC']);
        return (int)($ids[0]??0);
    }
    private static function published(int $tutor): bool {return self::publicProfile($tutor)>0;}
    /** An existing dialog is readable by its members even if the other account is inactive.
     * Starting a dialog: student -> published tutor; tutor -> own booked student or package purchaser.
     */
    private static function access(int $user,int $peer): array {
        [$student,$tutor]=self::pair($user,$peer);
        $conversation=self::conversation($student,$tutor);
        $active=self::role($student)==='student' && self::role($tutor)==='tutor';
        if (!$conversation && !self::booked($student,$tutor) && !($active && $user===$student && self::published($tutor))) throw new \DomainException('Диалог недоступен.');
        return [$student,$tutor,$conversation,$active];
    }
    private static function person(int $id,string $role): array {
        $account=get_userdata($id);$name=$account?($account->display_name?:'Пользователь'):'Аккаунт удалён';$photo='';$url='';$languages=[];$portrait=null;
        if ($role==='tutor' && $account) {
            $profile=self::publicProfile($id);
            if ($profile && get_post_status($profile)==='publish') {
                $name=get_the_title($profile)?:$name;
                $photo=get_the_post_thumbnail_url($profile,'thumbnail')?:'';
                $url=wp_make_link_relative(get_permalink($profile));
                $languages=LanguageProfiles::names(LanguageProfiles::values($profile));
                if (!$photo && ($index=TutorPhotos::demoIndex($profile))!==null) {
                    $photo=plugins_url($index===0?'assets/elena-sokolova-blonde.png':'assets/demo-tutors.png',dirname(__DIR__).'/tutor-core-system.php');
                    if ($index!==0) $portrait=['x'=>($index%4)*100/3,'y'=>intdiv($index,4)*50];
                }
            }
        }
        return ['id'=>$id,'name'=>wp_strip_all_tags($name),'role'=>$role,'photo'=>$photo?wp_make_link_relative($photo):'','profile_url'=>$url,'languages'=>$languages,'portrait'=>$portrait];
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

    /** Read-only address book. Students see messages and active services; tutors retain historical contacts.
     * Visiting a profile or opening an empty thread is not a contact. */
    public static function contacts(int $user,string $search='',int $offset=0): array {
        global $wpdb;
        $role=self::role($user);if ($role==='') throw new \DomainException('Нет доступа.');
        $student=$role==='student';$column=$student?'student_id':'tutor_id';$other=$student?'tutor_id':'student_id';
        $c=self::table('conversations');$m=self::table('messages');$b=Database::table('bookings');$p=Database::table('packages');
        // A student's address book is limited to actual messages or active services.
        // Historical events still contribute to the last activity of an eligible tutor.
        if ($student) {
            $sources=$wpdb->prepare("SELECT tutor_id AS peer,last_message_id AS last_id,NULL AS activity,(last_message_id>0) AS eligible FROM $c WHERE student_id=%d
 UNION ALL SELECT tutor_id,0,GREATEST(created_at,COALESCE(completed_at,created_at),CASE WHEN booking_status='cancelled' THEN COALESCE(resolved_at,updated_at,created_at) ELSE created_at END),booking_status IN ('scheduled','disputed') FROM $b WHERE student_id=%d
 UNION ALL SELECT tutor_id,0,created_at,(status='open' AND remaining_units>0) FROM $p WHERE student_id=%d",$user,$user,$user);
        } else {
            // Preserve the tutor's existing address book and access to historical students.
            $sources=$wpdb->prepare("SELECT $other AS peer,last_message_id AS last_id,NULL AS activity FROM $c WHERE $column=%d
 UNION ALL SELECT $other,0,created_at FROM $b WHERE $column=%d
 UNION ALL SELECT $other,0,created_at FROM $p WHERE $column=%d",$user,$user,$user);
        }
        $profileJoin=$student?"LEFT JOIN {$wpdb->posts} profile ON profile.ID=(SELECT MIN(pp.ID) FROM {$wpdb->posts} pp WHERE pp.post_author=x.peer AND pp.post_type='tutor_profile' AND pp.post_status='publish')":'';
        $name=$student?"COALESCE(NULLIF(profile.post_title,''),NULLIF(account.display_name,''),'Аккаунт удалён')":"COALESCE(NULLIF(account.display_name,''),'Аккаунт удалён')";
        $filter='';$search=mb_substr(trim($search),0,100);
        if ($search!=='') {
            $like='%'.$wpdb->esc_like($search).'%';
            $filter=$wpdb->prepare(" AND ($name LIKE %s",$like);
            if ($student) $filter.=$wpdb->prepare(" OR EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=tt.term_id WHERE tr.object_id=profile.ID AND tt.taxonomy='tutor_subject' AND t.name LIKE %s)",$like);
            $filter.=')';
        }
        $uid=(int)$user;$offset=max(0,$offset);$limit=self::PAGE+1;
        $eligible=$student?' HAVING MAX(eligible)=1':'';
        $eventAt=$student?'COALESCE(GREATEST(m.created_at,x.activity),m.created_at,x.activity)':'IF(x.last_id>0,m.created_at,x.activity)';
        $order=$student?'event_at DESC,x.peer ASC':'(unread>0) DESC,(x.last_id>0) DESC,(x.activity IS NOT NULL) DESC,event_at DESC,sort_name ASC,x.peer ASC';
        $rows=self::rows("SELECT x.peer,x.last_id,x.activity,m.body,m.sender_id,m.created_at,$eventAt AS event_at,
 $name AS sort_name, (SELECT COUNT(*) FROM $m u JOIN $c uc ON uc.id=u.conversation_id WHERE uc.$column=$uid AND uc.$other=x.peer AND u.recipient_id=$uid AND u.read_at IS NULL) AS unread
 FROM (SELECT peer,MAX(last_id) AS last_id,MAX(activity) AS activity FROM ($sources) seeds GROUP BY peer$eligible) x
 LEFT JOIN {$wpdb->users} account ON account.ID=x.peer $profileJoin LEFT JOIN $m m ON m.id=x.last_id
 WHERE x.peer<>$uid $filter
 ORDER BY $order LIMIT $limit OFFSET $offset");
        $more=count($rows)>self::PAGE;$items=[];
        foreach (array_slice($rows,0,self::PAGE) as $row) {
            $person=self::person((int)$row->peer,$student?'tutor':'student');
            $group=(int)$row->unread>0?'unread':((int)$row->last_id>0?'dialog':($row->activity?'contact':'catalog'));
            $at=$student?$row->event_at:($row->created_at?:$row->activity);
            $laterEvent=$student && $row->activity && (!$row->created_at || strcmp($row->activity,$row->created_at)>0);
            $preview=$laterEvent?($row->last_id?'Обновление занятия или абонемента':'Есть запись или абонемент'):($row->last_id?mb_substr((string)$row->body,0,120):($row->activity?'Есть запись или абонемент':''));
            $items[]=$person+['group'=>$group,'last_id'=>(int)$row->last_id,'preview'=>$preview,
                'mine'=>!$laterEvent&&$row->last_id&&(int)$row->sender_id===$user,'created_at'=>$at?str_replace(' ','T',$at).'Z':'','unread'=>(int)$row->unread];
        }
        return ['contacts'=>$items,'next'=>$more?$offset+self::PAGE:0,'unread'=>self::unread($user)];
    }

    /** Unified chronological timeline: system events are projected from committed
     * booking/package records; they cannot be forged via the message API. */
    public static function timeline(int $user,int $peer,array $before=[]): array {
        global $wpdb;
        [$student,$tutor,$c,$active]=self::access($user,$peer);
        $m=self::table('messages');$b=Database::table('bookings');$p=Database::table('packages');
        $where=$wpdb->prepare('student_id=%d AND tutor_id=%d',$student,$tutor);
        $cid=$c?(int)$c->id:0;
        $union="SELECT id,4 AS kind,created_at AS event_at,body,sender_id,read_at,NULL AS start_at,NULL AS end_at,NULL AS price,NULL AS quantity FROM $m WHERE conversation_id=$cid
 UNION ALL SELECT id,0,created_at,topic,0,NULL,start_at,end_at,price_cents,NULL FROM $b WHERE $where
 UNION ALL SELECT id,1,created_at,'',0,NULL,NULL,NULL,unit_cents*quantity,quantity FROM $p WHERE $where
 UNION ALL SELECT id,2,completed_at,'',0,NULL,start_at,end_at,NULL,NULL FROM $b WHERE $where AND completed_at IS NOT NULL
 UNION ALL SELECT id,3,COALESCE(resolved_at,updated_at),'',0,NULL,start_at,end_at,NULL,NULL FROM $b WHERE $where AND booking_status='cancelled'";
        $cursor='';
        if ($before) {
            $at=$before['at']??'';$kind=$before['kind']??null;$id=$before['id']??null;
            if (!is_string($at)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$at)||!is_int($kind)||$kind<0||$kind>4||!is_int($id)||$id<1) throw new \DomainException('Некорректная страница истории.');
            $cursor=$wpdb->prepare(' WHERE (event_at<%s OR (event_at=%s AND (kind<%d OR (kind=%d AND id<%d))))',$at,$at,$kind,$kind,$id);
        }
        $rows=self::rows("SELECT * FROM ($union) timeline $cursor ORDER BY event_at DESC,kind DESC,id DESC LIMIT ".(self::PAGE+1));
        $more=count($rows)>self::PAGE;$rows=array_slice($rows,0,self::PAGE);$next=null;$entries=[];
        if ($more) {$tail=end($rows);$next=['at'=>$tail->event_at,'kind'=>(int)$tail->kind,'id'=>(int)$tail->id];}
        $iso=static fn($v)=>$v?str_replace(' ','T',$v).'Z':'';
        foreach (array_reverse($rows) as $row) {
            $kind=(int)$row->kind;$id=(int)$row->id;
            if ($kind===4) {
                $row->created_at=$row->event_at;$entries[]=self::message($row,$user)+['key'=>'4:'.$id,'kind'=>4];
            } else {
                $entries[]=['key'=>$kind.':'.$id,'id'=>$id,'kind'=>$kind,'event'=>true,'created_at'=>$iso($row->event_at),
                    'title'=>['Забронировано занятие','Куплен абонемент','Занятие завершено','Занятие отменено'][$kind],
                    'body'=>(string)$row->body,'start_at'=>$iso($row->start_at),'end_at'=>$iso($row->end_at),
                    'price'=>$row->price!==null?Wallet::money((int)$row->price).' BYN':'','quantity'=>(int)$row->quantity];
            }
        }
        $read=$cid?self::row($wpdb->prepare("SELECT COALESCE(MAX(id),0) AS n FROM $m WHERE conversation_id=%d AND sender_id=%d AND read_at IS NOT NULL",$cid,$user)):null;
        return ['person'=>self::person($peer,$user===$student?'tutor':'student'),'can_send'=>$active,'entries'=>$entries,'next'=>$next,'read_through'=>(int)($read->n??0)];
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
                'contacts'=>self::contacts($user,$value('search'),$id('offset')),
                'timeline'=>self::timeline($user,$peer,is_array($params['cursor']??null)?$params['cursor']:[]),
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
        return '<div class="mv-messenger" data-mv-messenger data-peer="'.$peer.'" data-role="'.self::role($user).'">
            <aside class="mv-msg-sidebar" aria-label="Диалоги"><div class="mv-msg-list-head"><h2>Контакты</h2><label class="mv-msg-sr" for="mv-contact-search">Поиск контактов</label><input id="mv-contact-search" type="search" data-msg-search placeholder="'.(self::role($user)==='student'?'Имя или язык преподавания':'Имя ученика').'" maxlength="100"><p data-list-status role="status"></p></div>
            <div class="mv-msg-list" data-msg-list></div><button type="button" class="mv-msg-more" data-msg-more hidden>Ещё контакты</button></aside>
            <div class="mv-msg-thread" data-msg-thread><header class="mv-msg-header"><button type="button" class="mv-msg-back" data-msg-back aria-label="К диалогам">←</button><div class="mv-msg-person" data-msg-person>Выберите диалог</div></header>
            <div class="mv-msg-history" data-msg-history role="log" aria-label="История сообщений" aria-live="polite">
            <button type="button" class="mv-msg-older" data-msg-older hidden>Загрузить предыдущие</button><div data-msg-items></div><p class="mv-msg-empty" data-msg-empty>Здесь появится переписка.</p></div>
            <div class="mv-msg-notice" data-msg-status role="status"></div><form class="mv-msg-form" data-msg-form hidden><label class="mv-msg-sr" for="mv-message-text">Сообщение</label><textarea id="mv-message-text" rows="2" maxlength="4000" placeholder="Написать сообщение…" required></textarea><button type="submit">Отправить</button></form></div>
            <noscript>Для переписки включите JavaScript.</noscript></div>';
    }
}

<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** One-time, owner-only coursework fixtures on the existing tagged demo accounts. */
final class DefenseData {
    public const OPTION='mv_defense_demo_v1';
    public const TAG='tm-defense-v1';
    private const ERROR='mv_defense_demo_error_v1';

    public static function hooks(): void {
        add_action('init', [self::class,'install'],80);
    }
    public static function install(): void {
        if (PHP_SAPI==='cli' || !current_user_can('manage_options') || wp_doing_ajax() || wp_doing_cron() || !get_option(DemoData::OPTION) || get_option(self::OPTION)) return;
        $last=(int)get_option('mv_defense_demo_attempt_v1');
        if ($last && time()-$last<60) return;
        update_option('mv_defense_demo_attempt_v1',time(),false);
        try {self::seed();} catch (\Throwable $e) {
            update_option(self::ERROR,$e->getMessage(),false);
        }
    }
    private static function pair(): array {
        $manifest=get_option(DemoData::OPTION);
        $ids=array_map('intval',$manifest['users']??[]);
        $pair=[];
        foreach (['student','tutor'] as $role) {
            $user=get_user_by('login','tm_demo_'.$role.'_01');
            if (!$user || !in_array((int)$user->ID,$ids,true) || get_user_meta($user->ID,'_tcs_demo_batch',true)!==DemoData::TAG ||
                Messenger::role((int)$user->ID)!==$role || get_user_meta($user->ID,'_tcs_suspended',true)) {
                throw new \RuntimeException('Учебные аккаунты не найдены или изменены. Дополнительный импорт остановлен.');
            }
            $pair[]=(int)$user->ID;
        }
        $profile=Profiles::profileId($pair[1]);
        if (!in_array($profile,array_map('intval',$manifest['profiles']??[]),true) || get_post_meta($profile,'_tcs_demo_batch',true)!==DemoData::TAG) {
            throw new \RuntimeException('Учебная анкета не найдена.');
        }
        return $pair;
    }
    public static function plan(): array {
        $plan=[];
        foreach ([
            'completed'=>range(-35,-26), 'cancelled'=>range(-25,-23),
            'resolved_complete'=>[-22], 'resolved_refund'=>[-21],
            'disputed'=>[-5,-4], 'waiting'=>[-3,-2,-1], 'upcoming'=>[3,5,7,10,14],
        ] as $state=>$days) foreach ($days as $day) $plan[]=['state'=>$state,'day'=>$day];
        return $plan;
    }
    private static function date(int $timestamp): string {return gmdate('Y-m-d H:i:s',$timestamp);}
    private static function timeSlot(int $student,int $tutor,int $day,int $now): array {
        global $wpdb;
        $s=Database::table('slots');$b=Database::table('bookings');
        $base=strtotime(gmdate('Y-m-d',$now).' 00:00:00 UTC')+$day*86400;
        for ($i=0;$i<120;$i++) {
            $start=$base+($day<0?-1:1)*intdiv($i,12)*86400+(6+($i%12))*3600;
            $end=$start+3600;
            if (($day<0 && $end+3600>$now) || ($day>0 && $start<=$now)) continue;
            $a=self::date($start);$z=self::date($end);
            $n=$wpdb->get_var($wpdb->prepare("SELECT (SELECT COUNT(*) FROM $s WHERE tutor_id=%d AND start_at<%s AND end_at>%s)+(SELECT COUNT(*) FROM $b WHERE (student_id=%d OR tutor_id=%d) AND start_at<%s AND end_at>%s)",$tutor,$z,$a,$student,$tutor,$z,$a));
            if ($n===null || $wpdb->last_error) throw new \RuntimeException('Не удалось проверить расписание.');
            if ((int)$n===0) return [$start,$end];
        }
        throw new \RuntimeException('Не найдено свободное учебное время.');
    }
    private static function lock(string $name,array &$locks): void {
        global $wpdb;
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$name))!==1) throw new \RuntimeException('Демоданные заняты. Повторите позже.');
        $locks[]=$name;
    }
    public static function seed(): array {
        global $wpdb;
        if (!current_user_can('manage_options')) throw new \RuntimeException('Доступно только владельцу.');
        if (is_multisite()) throw new \RuntimeException('Требуется обычная установка WordPress.');
        $locks=[];$newUser=0;$newPost=0;
        try {
            self::lock('tcs_demo_'.md5($wpdb->prefix),$locks);
            wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            $old=get_option(self::OPTION);
            if (is_array($old)) return ['message'=>'Сценарий уже создан. Дубликатов нет.','summary'=>$old];
            [$student,$tutor]=self::pair();
            Messenger::migrate();
            $tables=array_merge(array_map([Database::class,'table'],Database::TABLES),[Messenger::table('conversations'),Messenger::table('messages'),$wpdb->users,$wpdb->usermeta,$wpdb->posts,$wpdb->postmeta,$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships]);
            foreach ($tables as $table) {
                if (strtoupper((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)))!=='INNODB') throw new \RuntimeException('Для импорта необходимы таблицы InnoDB.');
            }
            $users=[$student,$tutor];sort($users,SORT_NUMERIC);
            foreach ($users as $user) self::lock('mv_msg_sender_'.md5($wpdb->prefix.'|'.$user),$locks);
            $result=Finance::request($student,$tutor,'defense_seed','v1',[$student,$tutor],static function($prefix) use ($student,$tutor,&$newUser,&$newPost) {
                return self::populate($student,$tutor,$prefix,$newUser,$newPost);
            });
            // The request row is committed atomically with the fixtures; even if this option
            // fails to save, retry returns the original manifest without adding records.
            update_option(self::OPTION,$result,false);
            if (get_option(self::OPTION)!==$result) throw new \RuntimeException('Сценарий создан; повторите для сохранения сводки.');
            delete_option(self::ERROR);
            return ['message'=>'Сценарий защиты готов: 25 занятий, 3 абонемента, переписка, финансы и анкета на модерации.','summary'=>$result];
        } finally {
            if ($newUser) clean_user_cache($newUser);
            if ($newPost) clean_post_cache($newPost);
            foreach (array_reverse($locks) as $lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
    private static function populate(int $student,int $tutor,string $prefix,int &$newUser,int &$newPost): array {
        global $wpdb;
        if (!Finance::reconcile()['ok']) throw new \RuntimeException('Существующая финансовая сверка не сошлась. Импорт остановлен.');
        $rate=Finance::rate($tutor);
        if ($rate<100 || $rate>30000) throw new \RuntimeException('Проверьте учебную ставку преподавателя.');
        $now=time();$at=self::date($now);$q=Finance::quote($rate,5);
        $b=Database::table('bookings');$s=Database::table('slots');$p=Database::table('packages');
        $reason='Учебный сценарий защиты (без реального платежа)';
        $summary=['student'=>$student,'tutor'=>$tutor,'created_at'=>$at,'bookings'=>[],'slots'=>[],'packages'=>[],'messages'=>[]];
        Finance::move('external:training','wallet:'.$student,30*$rate,$prefix.':topup','topup',$student,0,0,$reason);
        $packs=[];
        foreach (['active','used','closed'] as $name) {
            $id=Finance::insert($p,['student_id'=>$student,'tutor_id'=>$tutor,'rate_cents'=>$rate,'unit_cents'=>$q['unit'],'quantity'=>5,'discount_percent'=>$q['discount'],'remaining_units'=>5,'status'=>'open','created_at'=>$name==='closed'?$at:self::date($now-50*86400),'updated_at'=>$at]);
            $packs[$name]=$id;
            Finance::move('wallet:'.$student,'package:'.$id,$q['total'],$prefix.':buy:'.$name,'package_buy',$student,0,$id,$reason);
            if ($name==='closed') {
                Finance::move('package:'.$id,'wallet:'.$student,$q['total'],$prefix.':packrefund','package_refund',$student,0,$id,$reason);
                Database::query($wpdb->prepare("UPDATE $p SET remaining_units=0,status='closed' WHERE id=%d",$id));
            }
        }
        $summary['packages']=$packs;
        $topics=['Разговорный английский','Практика аудирования','Английский для путешествий','Грамматика: времена','Подготовка к собеседованию'];
        foreach (self::plan() as $i=>$row) {
            $state=$row['state'];[$start,$end]=self::timeSlot($student,$tutor,$row['day'],$now);
            $done=in_array($state,['completed','resolved_complete'],true);
            $cancel=in_array($state,['cancelled','resolved_refund'],true);
            $resolved=str_starts_with($state,'resolved_');
            $pack=$i<5?$packs['used']:($i===5||$i===20?$packs['active']:0);
            $price=$pack?$q['unit']:$rate;
            $created=$row['day']>0?$at:self::date($start-2*86400);
            $confirmed=self::date($end+1800);
            $updated=$cancel&&!$resolved?self::date($start-43200):($resolved?self::date($end+2*86400):($row['day']>0?$at:$confirmed));
            $key=self::TAG.':'.$i;
            $id=Finance::insert($b,['student_id'=>$student,'tutor_id'=>$tutor,'start_at'=>self::date($start),'end_at'=>self::date($end),'duration_minutes'=>60,'rate_cents'=>$rate,'price_cents'=>$price,'package_id'=>$pack?:null,
                'booking_status'=>$done?'completed':($cancel?'cancelled':($state==='disputed'?'disputed':'scheduled')),'payment_status'=>$done?'released':($cancel?'refunded':'held'),
                'topic'=>'[Демо защиты] '.$topics[$i%count($topics)],'tutor_confirmed_at'=>$done&&!$resolved?$confirmed:null,'student_confirmed_at'=>($done&&!$resolved)||($state==='waiting'&&$row['day']===-3)?$confirmed:null,
                'completed_at'=>$done?$updated:null,'tutor_rating'=>$done&&$i<8?5:null,'student_rating'=>$done&&$i<8?5:null,'review_text'=>$done&&$i<8?'Понятные объяснения, полезная практика.':'',
                'cancel_reason'=>match($state){'resolved_complete'=>'Учебный спор: администратор подтвердил проведение занятия.','resolved_refund'=>'Учебный спор: администратор подтвердил возврат.','disputed'=>'Учебный спор: требуется проверить проведение занятия.','cancelled'=>'Учебная отмена по просьбе ученика.',default=>''},
                'request_id'=>$key,'request_hash'=>hash('sha256',$key),'created_at'=>$created,'updated_at'=>$updated,'resolved_by'=>$resolved?get_current_user_id():null,'resolved_at'=>$resolved?$updated:null]);
            $summary['bookings'][$key]=$id;
            $summary['slots'][]=Finance::insert($s,['tutor_id'=>$tutor,'start_at'=>self::date($start),'end_at'=>self::date($end),'status'=>$cancel?'elapsed':'booked','booking_id'=>$cancel?null:$id,'created_at'=>$created]);
            if ($pack && Database::query($wpdb->prepare("UPDATE $p SET remaining_units=remaining_units-1 WHERE id=%d AND remaining_units>0",$pack))!==1) throw new \RuntimeException('Недостаточно учебных уроков в абонементе.');
            Finance::move($pack?'package:'.$pack:'wallet:'.$student,'reserve:'.$id,$price,$prefix.':hold:'.$i,'hold',$student,$id,$pack,$reason);
            if ($done||$cancel) Finance::move('reserve:'.$id,'wallet:'.($cancel?$student:$tutor),$price,$prefix.':settle:'.$i,$cancel?'refund':'release',$student,$id,$pack,$reason);
            if ($resolved) AdminHistory::record($state,'booking',$id,$reason,['student'=>$student,'tutor'=>$tutor,'price_cents'=>$price]);
        }
        foreach ([2,4,6] as $day) {
            [$start,$end]=self::timeSlot($student,$tutor,$day,$now);
            $summary['slots'][]=Finance::insert($s,['tutor_id'=>$tutor,'start_at'=>self::date($start),'end_at'=>self::date($end),'status'=>'free','created_at'=>$at]);
        }
        Finance::move('wallet:'.$tutor,'external:withdrawal',min(1000,$rate),$prefix.':withdrawal','withdrawal',$tutor,0,0,$reason);
        $summary['messages']=self::messages($student,$tutor,$at);
        $summary['moderation']=self::moderation($tutor,$rate,$newUser,$newPost);
        if (!Finance::reconcile()['ok']) throw new \RuntimeException('Финансовая сверка не сошлась. Импорт отменён.');
        return $summary;
    }
    private static function messages(int $student,int $tutor,string $at): array {
        global $wpdb;$c=Messenger::table('conversations');$m=Messenger::table('messages');
        Database::query($wpdb->prepare("INSERT INTO $c (student_id,tutor_id,created_at) VALUES (%d,%d,%s) ON DUPLICATE KEY UPDATE id=id",$student,$tutor,$at));
        $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $c WHERE student_id=%d AND tutor_id=%d FOR UPDATE",$student,$tutor));
        if (!$id) throw new \RuntimeException('Не удалось создать учебный диалог.');
        $texts=['Елена, здравствуйте! Хочу улучшить разговорный английский.','Здравствуйте, Александр! Начнём с повседневных ситуаций.','Отлично, я записался на занятие.','Подготовлю вопросы и упражнения для практики.','Можно на следующем уроке разобрать собеседование?','Конечно! Пришлю задания в этот чат.'];
        $ids=[];
        foreach ($texts as $i=>$body) {
            $sender=$i%2?$tutor:$student;$recipient=$i%2?$student:$tutor;
            $ids[]=Finance::insert($m,['conversation_id'=>$id,'sender_id'=>$sender,'recipient_id'=>$recipient,'client_key'=>self::TAG.'-msg-'.$i,'body'=>$body,'created_at'=>$at,'read_at'=>$i<4?$at:null]);
        }
        Database::query($wpdb->prepare("UPDATE $c SET last_message_id=%d WHERE id=%d",end($ids),$id));
        return $ids;
    }
    private static function moderation(int $tutor,int $rate,int &$newUser,int &$newPost): int {
        $login='tm_demo_defense_tutor';
        if (username_exists($login)||email_exists($login.'@example.invalid')) throw new \RuntimeException('Совпадение с логином учебной анкеты. Импорт отменён.');
        $id=wp_insert_user(['user_login'=>$login,'user_pass'=>wp_generate_password(24),'user_email'=>$login.'@example.invalid','display_name'=>'Марина Орлова (учебная анкета)','role'=>'tcs_tutor']);
        if (is_wp_error($id)||!$id) throw new \RuntimeException('Не удалось создать учебную анкету.');
        $newUser=(int)$id;
        update_user_meta($id,'_tcs_demo_batch',self::TAG);
        if (get_user_meta($id,'_tcs_demo_batch',true)!==self::TAG) throw new \RuntimeException('Не удалось отметить учебную анкету.');
        $source=Profiles::profileId($tutor);
        $terms=wp_get_object_terms($source,'tutor_subject',['fields'=>'ids']);
        if (is_wp_error($terms)||!$terms) throw new \RuntimeException('Нет учебного предмета.');
        $post=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'pending','post_author'=>$id,'post_title'=>'Марина Орлова (учебная анкета)','post_content'=>'Преподаватель английского языка. Разговорная практика, грамматика и подготовка к путешествиям. Демонстрационная анкета для проверки модерации.'],true);
        if (is_wp_error($post)||!$post) throw new \RuntimeException('Не удалось создать анкету на модерации.');
        $newPost=(int)$post;
        $meta=['_mv_rate_cents'=>(string)$rate,'_tcs_education'=>'Высшее лингвистическое образование','_tcs_experience'=>'5','_tcs_demo_batch'=>self::TAG,'_mv_adapted'=>'1'];
        foreach (LanguageProfiles::FIELDS as $key) $meta['_mv_'.$key]=get_post_meta($source,'_mv_'.$key,true);
        $settings=get_post_meta($source,'_mv_language_settings',true);
        if (is_array($settings)) $meta['_mv_language_settings']=$settings;
        foreach ($meta as $key=>$value) {
            update_post_meta($post,$key,$value);
            if (get_post_meta($post,$key,true)!==$value) throw new \RuntimeException('Не удалось заполнить анкету на модерации.');
        }
        if (is_wp_error(wp_set_object_terms($post,array_map('intval',$terms),'tutor_subject'))) throw new \RuntimeException('Не удалось назначить учебный предмет.');
        $values=LanguageProfiles::values($post);
        if (!LanguageProfiles::complete($values) || !$values['goals']) throw new \RuntimeException('Не заполнены языковые параметры учебной анкеты.');
        return $post;
    }
    public static function panel(): string {
        $status=get_option(self::OPTION);$error=get_option(self::ERROR);
        return '<section class="tm-card"><h2>Сценарий защиты</h2><p>Ковалёв и Соколова: занятия, подтверждения, споры, абонементы, переписка и финансы. Все суммы учебные.</p>'.
            ($status?'<p>Сценарий создан. Повторный запуск не добавляет записи.</p>':($error?'<p>'.esc_html($error).'</p>':'<p>Ещё не подготовлен.</p>')).
            '<form class="tcs-demo-form" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_demo_data"><input type="hidden" name="operation" value="defense">'.wp_nonce_field('tcs_demo_data','nonce',false,false).'<button>Подготовить / проверить сценарий</button><p role="status" aria-live="polite"></p></form></section>';
    }
}

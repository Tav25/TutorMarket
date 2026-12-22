<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** One-time text-only demo history for Kovalёв / Sokolova; no other participants. */
final class DefenseConversation {
    public const OPTION='mv_defense_conversation_v1';
    public const KEY='tm-defense-chat-v1-';
    private const ERROR='mv_defense_conversation_error_v1';

    public static function hooks(): void {
        add_action('init',[self::class,'install'],90);
    }
    public static function install(): void {
        if (PHP_SAPI==='cli' || !current_user_can('manage_options') || wp_doing_ajax() || wp_doing_cron() || !get_option(DemoData::OPTION) || get_option(self::OPTION)) return;
        $last=(int)get_option('mv_defense_conversation_attempt_v1');
        if ($last && time()-$last<60) return;
        update_option('mv_defense_conversation_attempt_v1',time(),false);
        try {self::seed();} catch (\Throwable $e) {update_option(self::ERROR,$e->getMessage(),false);}
    }
    private static function participants(): array {
        $manifest=get_option(DemoData::OPTION);
        $ids=array_map('intval',$manifest['users']??[]);
        $pair=[];
        foreach (['student','tutor'] as $role) {
            $user=get_user_by('login','tm_demo_'.$role.'_01');
            if (!$user || !in_array((int)$user->ID,$ids,true) || get_user_meta($user->ID,'_tcs_demo_batch',true)!==DemoData::TAG ||
                Messenger::role((int)$user->ID)!==$role || get_user_meta($user->ID,'_tcs_suspended',true)) {
                throw new \RuntimeException('Учебная пара Ковалёв — Соколова не найдена или недоступна.');
            }
            $pair[]=(int)$user->ID;
        }
        $profile=Profiles::profileId($pair[1]);
        if (!in_array($profile,array_map('intval',$manifest['profiles']??[]),true) ||
            get_post_meta($profile,'_tcs_demo_batch',true)!==DemoData::TAG || get_post_status($profile)!=='publish') {
            throw new \RuntimeException('Учебная анкета Соколовой недоступна.');
        }
        return $pair;
    }

    /** Relative, UTC historical dates. Each session is a coherent short exchange.
     * Text contains practice tasks, not fabricated payments or booking confirmations. */
    public static function plan(int $now): array {
        $sessions=[
            [-34,9,[
                'Елена, добрый день! Хочу говорить по-английски свободнее. Читаю нормально, но когда надо ответить устно, долго подбираю слова.',
                'Здравствуйте, Александр! Это частая ситуация. Давайте начнём с коротких диалогов на знакомые темы и постепенно увеличим время разговора.',
                'Мне особенно нужен английский для работы и поездок. Можно уделять больше времени именно разговору?',
                'Да, будем сочетать разговорную практику с небольшими грамматическими упражнениями. На занятие подготовьте рассказ о себе на одну минуту.',
            ]],
            [-28,15,[
                'Не совсем понимаю, когда говорить I work, а когда I am working. В упражнениях постоянно путаюсь.',
                'I work — когда речь о привычке или регулярном действии. I am working — о том, что происходит сейчас. Сравните: I work every day / I am working now.',
                'Тогда I usually go to work by bus, but today I am walking. Правильно?',
                'Отлично, оба времени использованы верно. Попробуйте составить ещё три похожих примера о своём дне.',
            ]],
            [-21,16,[
                'Можно дать что-нибудь на аудирование? Когда говорят быстро, я понимаю только отдельные слова.',
                'Возьмите короткий ролик на английском с субтитрами. Первый раз послушайте без текста, второй — с текстом. Выпишите три выражения и повторите их вслух.',
                'Попробую сегодня вечером. Мне лучше записывать все незнакомые слова или только самые полезные?',
                'Начните с пяти полезных выражений. Важнее понять их в контексте и использовать в своей речи, чем запоминать длинный список.',
            ]],
            [-13,10,[
                'Елена, хотелось бы разобрать ситуацию в аэропорту. Скоро может понадобиться английский в поездке.',
                'Хорошая тема. Подготовьте вопросы о регистрации, багаже и выходе на посадку. Например: Where is the check-in desk?',
                'А если хочу узнать, когда начинается посадка: What time does boarding start?',
                'Совершенно верно. Ещё полезно: Is my flight on time? На следующей практике разыграем несколько ситуаций.',
            ]],
            [-5,17,[
                'С домашним заданием почти справился. Осталась фраза про собеседование: I have experience in working with clients. Так можно?',
                'Да, смысл понятен. Более естественный вариант: I have experience working with clients. Добавьте конкретный пример задачи, которую вы успешно решали.',
                'Понял, спасибо. Подготовлю небольшой рассказ о работе и попробую не читать с листа.',
                'Отличный план. Не переживайте из-за пауз: сначала важнее выразить мысль, затем будем улучшать беглость речи.',
            ]],
        ];
        $rows=[];$base=strtotime(gmdate('Y-m-d',$now).' 00:00:00 UTC');
        foreach ($sessions as [$day,$hour,$texts]) {
            foreach ($texts as $i=>$text) {
                $time=$base+$day*86400+$hour*3600+$i*137;
                $rows[]=['sender'=>$i%2?'tutor':'student','body'=>$text,'created_at'=>gmdate('Y-m-d H:i:s',$time),'read_at'=>gmdate('Y-m-d H:i:s',$time+90)];
            }
        }
        // Recent exchange leaves a new reply for the student, unless a newer real
        // message already exists (checked while the conversation is locked).
        $rows[]=['sender'=>'student','body'=>'Елена, на следующем занятии можем ещё немного потренироваться отвечать на вопросы собеседования?','created_at'=>gmdate('Y-m-d H:i:s',$now-420),'read_at'=>gmdate('Y-m-d H:i:s',$now-240)];
        $rows[]=['sender'=>'tutor','body'=>'Конечно, Александр. Подготовьте ответы на Tell me about yourself и What are your strengths? Разберём их вместе и исправим ошибки.','created_at'=>gmdate('Y-m-d H:i:s',$now-120),'read_at'=>null];
        return $rows;
    }
    private static function lock(string $name,array &$locks): void {
        global $wpdb;
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,3)',$name))!==1) throw new \RuntimeException('Переписка занята, повторите позже.');
        $locks[]=$name;
    }
    public static function seed(): array {
        global $wpdb;
        if (!current_user_can('manage_options') || is_multisite()) throw new \RuntimeException('Доступно только владельцу обычной установки WordPress.');
        $locks=[];
        try {
            self::lock('tcs_demo_'.md5($wpdb->prefix),$locks);
            wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            $old=get_option(self::OPTION);
            if (is_array($old)) return ['message'=>'История Ковалёва и Соколовой уже заполнена.','summary'=>$old];
            [$student,$tutor]=self::participants();
            Messenger::migrate();
            $c=Messenger::table('conversations');$m=Messenger::table('messages');
            foreach ([$c,$m] as $table) {
                if (strtoupper((string)$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table)))!=='INNODB') throw new \RuntimeException('Требуются таблицы мессенджера InnoDB.');
            }
            $users=[$student,$tutor];sort($users,SORT_NUMERIC);
            foreach ($users as $user) self::lock('mv_msg_sender_'.md5($wpdb->prefix.'|'.$user),$locks);
            $result=Database::transaction(static function() use ($wpdb,$student,$tutor,$c,$m) {
                $plan=self::plan(time());
                Database::query($wpdb->prepare("INSERT INTO $c (student_id,tutor_id,created_at) VALUES (%d,%d,%s) ON DUPLICATE KEY UPDATE id=id",$student,$tutor,$plan[0]['created_at']));
                $id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $c WHERE student_id=%d AND tutor_id=%d FOR UPDATE",$student,$tutor));
                if (!$id || $wpdb->last_error) throw new \RuntimeException('Не удалось получить учебный диалог.');
                $latest=$wpdb->get_row($wpdb->prepare("SELECT id,created_at FROM $m WHERE conversation_id=%d ORDER BY created_at DESC,id DESC LIMIT 1",$id));
                if ($wpdb->last_error) throw new \RuntimeException('Не удалось проверить существующую переписку.');
                $saved=$wpdb->get_results($wpdb->prepare("SELECT id,conversation_id,sender_id,recipient_id,client_key FROM $m WHERE conversation_id=%d AND client_key LIKE %s",$id,$wpdb->esc_like(self::KEY).'%'));
                if (!is_array($saved)||$wpdb->last_error) throw new \RuntimeException('Не удалось проверить повторный импорт.');
                if ($saved) {
                    // The whole batch was committed, but its option might not have saved.
                    // Never reset read receipts, timestamps, or the latest-message pointer.
                    $expected=[];foreach ($plan as $i=>$row) $expected[self::KEY.$i]=$row['sender']==='student'?$student:$tutor;
                    foreach ($saved as $row) {
                        $sender=$expected[$row->client_key]??0;
                        if (!$sender || (int)$row->sender_id!==$sender || (int)$row->recipient_id!==($sender===$student?$tutor:$student)) throw new \RuntimeException('Найдены несовместимые ключи учебной истории.');
                        unset($expected[$row->client_key]);
                    }
                    if ($expected) throw new \RuntimeException('Найдена неполная учебная история. Требуется проверка владельцем.');
                    return ['student'=>$student,'tutor'=>$tutor,'conversation'=>$id,'messages'=>count($saved)];
                }
                foreach ($plan as $i=>$row) {
                    $sender=$row['sender']==='student'?$student:$tutor;
                    $read=$row['read_at'];
                    if ($read===null && $latest && strcmp($latest->created_at,$row['created_at'])>=0) $read=Database::now();
                    if ($wpdb->insert($m,['conversation_id'=>$id,'sender_id'=>$sender,'recipient_id'=>$sender===$student?$tutor:$student,'client_key'=>self::KEY.$i,'body'=>$row['body'],'created_at'=>$row['created_at'],'read_at'=>$read])===false) throw new \RuntimeException('Не удалось заполнить переписку. Импорт отменён.');
                }
                // Imported history is older than some existing messages. The preview
                // must still point at the chronologically latest text, not the highest ID.
                $last=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $m WHERE conversation_id=%d ORDER BY created_at DESC,id DESC LIMIT 1",$id));
                if (!$last || $wpdb->last_error) throw new \RuntimeException('Не удалось определить последнее сообщение.');
                Database::query($wpdb->prepare("UPDATE $c SET last_message_id=%d WHERE id=%d",$last,$id));
                return ['student'=>$student,'tutor'=>$tutor,'conversation'=>$id,'messages'=>count($plan)];
            });
            update_option(self::OPTION,$result,false);
            if (get_option(self::OPTION)!==$result) throw new \RuntimeException('Переписка сохранена; повторите для записи сводки.');
            delete_option(self::ERROR);
            return ['message'=>'Добавлено 22 сообщения только между Ковалёвым и Соколовой.','summary'=>$result];
        } finally {
            foreach (array_reverse($locks) as $lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
    public static function panel(): string {
        $status=get_option(self::OPTION);$error=get_option(self::ERROR);
        return '<section class="tm-card"><h2>Учебная переписка Ковалёва и Соколовой</h2><p>22 дополнительных сообщения за несколько дат. Другие диалоги и финансы не затрагиваются.</p>'.
            ($status?'<p>История подготовлена.</p>':($error?'<p>'.esc_html($error).'</p>':'<p>История ещё не подготовлена.</p>')).
            '<form class="tcs-demo-form" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_demo_data"><input type="hidden" name="operation" value="defense_chat">'.wp_nonce_field('tcs_demo_data','nonce',false,false).'<button>Подготовить / проверить переписку</button><p role="status" aria-live="polite"></p></form></section>';
    }
}

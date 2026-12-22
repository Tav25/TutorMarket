<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** One-time coursework dataset installation; maintenance tools remain owner-only. */
final class DemoData {
    public const OPTION='tcs_demo_dataset_v1';
    public const TAG='tm-demo-v1';
    public const HOURLY_RATES=[30,45,54,48,36,60,42,66,51,57,54,66];
    public const RATE_MIGRATION_OPTION = 'marlevox_demo_rates_version';
    public static function hooks(): void {
        add_action('wp_ajax_tcs_demo_data',[self::class,'handle']);
        add_action('init',[self::class,'installCoursework'],50);
        add_action('init', static function() {
            if (wp_doing_cron() || AdminPanel::allowed()) {
                self::updateCourseworkRates();
            }
        }, 70);
    }
    /** Upgrade existing demo profiles as well as fresh datasets; keep financial snapshots intact. */
    public static function updateCourseworkRates(): void {
        $migrationVersion = hash('sha256', implode(',', self::HOURLY_RATES));
        if (get_option(self::RATE_MIGRATION_OPTION) === $migrationVersion) return;

        global $wpdb;
        $complete = true;
        foreach (self::HOURLY_RATES as $index=>$rubles) {
            $user=get_user_by('login',sprintf('tm_demo_tutor_%02d',$index+1));
            if (!$user || get_user_meta($user->ID,'_tcs_demo_batch',true)!==self::TAG || !Auth::role((int)$user->ID,'tutor')) continue;
            $profile=Profiles::profileId((int)$user->ID);$cents=$rubles*100;$version='affordable-byn-v2:'.$cents;
            if (!$profile || get_post_meta($profile,'_tcs_demo_batch',true)!==self::TAG || get_post_meta($profile,'_mv_demo_rate_version',true)===$version) continue;
            $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$user->ID);
            if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1) {
                $complete = false;
                continue;
            }
            try {
                clean_post_cache($profile);clean_user_cache((int)$user->ID);
                if (get_post_meta($profile,'_mv_demo_rate_version',true)===$version) continue;
                Database::transaction(static function() use ($profile,$user,$cents,$version) {
                    update_post_meta($profile,'_mv_rate_cents',$cents);
                    if ((int)get_post_meta($profile,'_mv_rate_cents',true)!==$cents) throw new \RuntimeException('Не удалось сохранить учебную ставку.');
                    $draft=get_user_meta($user->ID,'_tcs_profile_draft',true);
                    if (is_array($draft) && isset($draft['values'])) {
                        $draft['values']['rate']=Wallet::money($cents);$draft['version']=wp_generate_uuid4();
                        update_user_meta($user->ID,'_tcs_profile_draft',$draft);
                        if (get_user_meta($user->ID,'_tcs_profile_draft',true)!==$draft) throw new \RuntimeException('Не удалось обновить ставку черновика.');
                    }
                    update_post_meta($profile,'_mv_demo_rate_version',$version);
                    if (get_post_meta($profile,'_mv_demo_rate_version',true)!==$version) throw new \RuntimeException('Не удалось сохранить отметку обновления ставок.');
                });
            } catch (\Throwable $e) {
                $complete = false;
                clean_post_cache($profile);clean_user_cache((int)$user->ID);
                error_log('MarleVox: обновление учебных ставок будет повторено. '.$e->getMessage());
            } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        }
        if ($complete) update_option(self::RATE_MIGRATION_OPTION, $migrationVersion);
    }
    /** One-time installation for the coursework, on the next administrator visit. */
    public static function installCoursework(): void {
        if (!AdminPanel::allowed()) return;
        if (get_option('tcs_coursework_installed_v1')) {
            try {self::setCourseworkPasswords();delete_option('tcs_coursework_error_v1');}
            catch (\Throwable $e) {update_option('tcs_coursework_error_v1','Не удалось обновить пароли учебных аккаунтов. Обновите страницу для повторной попытки.',false);}
            return;
        }
        $last=(int)get_option('tcs_coursework_attempt_v1');
        if ($last && time()-$last<60) return;
        update_option('tcs_coursework_attempt_v1',time(),false);
        try {
            self::seed(get_current_user_id(),'123456');
            $batch=get_option(self::OPTION);
            foreach (($batch['profiles']??[]) as $id) {
                if (get_post_meta($id,'_tcs_demo_batch',true)!==self::TAG) continue;
                $post=get_post($id);
                $suffix="\n\nДемонстрационная анкета: данные вымышлены.";
                if ($post && str_ends_with($post->post_content,$suffix)) {
                    $result=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>substr($post->post_content,0,-strlen($suffix))]),true);
                    if (is_wp_error($result)) throw new \RuntimeException('Не удалось обновить текст анкеты.');
                }
            }
            self::setCourseworkPasswords();
            update_option('tcs_coursework_installed_v1',1,false);
            delete_option('tcs_coursework_error_v1');
        } catch (\Throwable $e) {
            update_option('tcs_coursework_error_v1',$e instanceof \RuntimeException?$e->getMessage():'Не удалось заполнить сайт. Обновите страницу через минуту.',false);
        }
    }
    private static function setCourseworkPasswords(): void {
        $batch=get_option(self::OPTION);
        if (!is_array($batch) || empty($batch['users'])) return;
        $version=hash('sha256',wp_json_encode([$batch['users'],$batch['created_at']]));
        if (get_option('tcs_coursework_passwords_v1')===$version) return;
        if (function_exists('set_time_limit')) @set_time_limit(180);
        foreach ($batch['users'] as $id) {
            $id=(int)$id;
            $user=get_userdata($id);
            if (!$user || get_user_meta($id,'_tcs_demo_batch',true)!==self::TAG) continue;
            if (user_can($user,'manage_options') || user_can($user,'tcs_manage')) continue;
            if (!wp_check_password('123456',$user->user_pass,$id)) wp_set_password('123456',$id);
            clean_user_cache($id);
            $fresh=get_userdata($id);
            if (!$fresh || !wp_check_password('123456',$fresh->user_pass,$id)) throw new \RuntimeException('Не удалось сохранить пароль учебного аккаунта.');
        }
        update_option('tcs_coursework_passwords_v1',$version,false);
        if (get_option('tcs_coursework_passwords_v1')!==$version) throw new \RuntimeException('Не удалось сохранить состояние обновления паролей.');
    }
    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !current_user_can('manage_options') || !check_ajax_referer('tcs_demo_data','nonce',false)) wp_send_json_error(['message'=>'Доступно только владельцу сайта. Обновите страницу.'],403);
        try {
            $action=Auth::value('operation');
            if ($action==='create') $result=self::create();
            elseif ($action==='defense') $result=DefenseData::seed();
            elseif ($action==='defense_chat') $result=DefenseConversation::seed();
            elseif ($action==='remove' && Auth::value('confirmation')==='DELETE DEMO') $result=self::remove();
            else throw new \RuntimeException('Неизвестное действие или не введено DELETE DEMO.');
        } catch (\Throwable $e) {wp_send_json_error(['message'=>$e instanceof \RuntimeException?$e->getMessage():'Операция не выполнена. Данные не изменены.'],422);}
        wp_send_json_success($result);
    }
    private static function date(int $timestamp): string {return gmdate('Y-m-d H:i:s',$timestamp);}
    public static function plan(string $now): array {
        $clock=new \DateTimeImmutable($now,new \DateTimeZone('UTC'));
        $day=$clock->setTime(7,0)->getTimestamp(); // 10:00 Minsk.
        $first=['Александр','Мария','Илья','Анна','Максим','Софья','Даниил','Полина','Артём','Виктория'];
        $last=['Ковалёв','Мельников','Савицкий','Романов','Зайцев'];
        $female=['Ковалёва','Мельникова','Савицкая','Романова','Зайцева'];
        $students=[];
        for($i=0;$i<50;$i++) $students[]=['name'=>$first[$i%10].' '.($i%2?$female[intdiv($i,10)]:$last[intdiv($i,10)]),'login'=>sprintf('tm_demo_student_%02d',$i+1)];
        $names=['Елена Соколова','Андрей Левицкий','Наталья Морозова','Павел Козлов','Ольга Бельская','Сергей Новик','Татьяна Волкова','Дмитрий Орлов','Ирина Климович','Михаил Гриневич','Алина Карпова','Виктор Руденко'];
        $rates=self::HOURLY_RATES;$tutors=[];
        foreach ($names as $i=>$name) {
            $language=LanguageProfiles::demo($i);
            $tutors[]=['name'=>$name,'subject'=>$language['language'],'education'=>$language['education'],'experience'=>(int)$language['experience'],'rate'=>$rates[$i].'.00','description'=>$language['description'],'login'=>sprintf('tm_demo_tutor_%02d',$i+1)];
        }
        $bookings=[];$busy=[];
        $add=static function(int $student,int $tutor,int $offset,string $kind) use (&$bookings,&$busy,$day,$tutors,$clock): void {
            $start=$day+$offset*86400;
            while(isset($busy['t'.$tutor][$start]) || isset($busy['s'.$student][$start])) { $start+=3600;if((int)gmdate('G',$start)>=17) $start=strtotime(gmdate('Y-m-d',$start).' 07:00:00 UTC')+86400; }
            $busy['t'.$tutor][$start]=true;$busy['s'.$student][$start]=true;
            $index=count($bookings);$end=$start+3600;
            $status=match($kind){'completed','resolved_complete'=>'completed','cancelled','resolved_refund'=>'cancelled','disputed'=>'disputed',default=>'scheduled'};
            $payment=match($status){'completed'=>'released','cancelled'=>'refunded',default=>'held'};
            $resolved=str_starts_with($kind,'resolved_');
            $bookings[]=['student'=>$student,'tutor'=>$tutor,'kind'=>$kind,'start_at'=>self::date($start),'end_at'=>self::date($end),'price'=>$tutors[$tutor]['rate'],
                'created_at'=>self::date(min($start-2*86400,$clock->getTimestamp()-3600-($index%24)*3600)),
                'updated_at'=>self::date($resolved?$end+2*86400:($status==='completed'?$end+7200:($status==='cancelled'?$start-43200:($kind==='disputed'?$end+3600:($kind==='waiting'?$end+7200:min($start-2*86400,$clock->getTimestamp()-3600-($index%24)*3600)))))),
                'booking_status'=>$status,'payment_status'=>$payment,
                'tutor_confirmed_at'=>$status==='completed'&&!$resolved?self::date($end+3600):null,
                'student_confirmed_at'=>(($status==='completed'&&!$resolved)||$kind==='waiting')?self::date($end+7200):null,
                'tutor_rating'=>$status==='completed'&&$index%7!==0?3+($index%3):null,
                'student_rating'=>$status==='completed'&&$index%5!==0?4+($index%2):null,
                'cancel_reason'=>match($kind){'cancelled'=>'Ученик перенёс планы. Полный возврат до начала занятия.','disputed'=>'Спор: ученик сообщает, что занятие не состоялось.','resolved_refund'=>"Спор: преподаватель не смог подключиться.\nРешение администратора: проверено, выполнен полный возврат.",'resolved_complete'=>"Спор: технический обрыв в конце встречи.\nРешение администратора: занятие проведено, обе стороны согласовали начисление.",default=>null},'resolved'=>$resolved];
        };
        for($s=0;$s<50;$s++) {
            for($k=0;$k<3+$s%6;$k++) $add($s,$s%12,-90+$k*9+intdiv($s,12),'completed');
            if($s%2===0) $add($s,($s+3)%12,-12+intdiv($s,12),'cancelled');
            $add($s,$s%12,2+intdiv($s,12),'future');
            if($s%5===0) $add($s,($s+1)%12,14,'future');
        }
        for($i=0;$i<4;$i++) $add($i,$i%12,-5,'disputed');
        for($i=4;$i<8;$i++) $add($i,$i%12,-8,$i%2?'resolved_refund':'resolved_complete');
        for($i=8;$i<10;$i++) $add($i,$i%12,-2,'waiting');
        $slots=[];
        for($t=0;$t<12;$t++) for($d=1;$d<=21;$d+=2) {
            $start=$day+$d*86400+7*3600;
            while(isset($busy['t'.$t][$start])) $start+=3600;
            $slots[]=['tutor'=>$t,'start_at'=>self::date($start),'end_at'=>self::date($start+3600)];
        }
        return ['now'=>$now,'registered_at'=>self::date($day-120*86400),'students'=>$students,'tutors'=>$tutors,'bookings'=>$bookings,'slots'=>$slots];
    }
    private static function lock(): string {
        global $wpdb;
        $lock='tcs_demo_'.md5($wpdb->prefix);
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)',$lock))!==1) throw new \RuntimeException('Демоданные сейчас обрабатываются. Повторите позже.');
        return $lock;
    }
    private static function preflight(): void {
        global $wpdb;
        if(is_multisite()) throw new \RuntimeException('Генератор рассчитан на обычную локальную установку WordPress, не Multisite.');
        foreach(array_merge([$wpdb->users,$wpdb->usermeta,$wpdb->posts,$wpdb->postmeta,$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships,$wpdb->options],array_map([Database::class,'table'],Database::TABLES)) as $table) {
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
            if(strtoupper((string)$engine)!=='INNODB') throw new \RuntimeException('Для безопасного импорта все таблицы должны использовать InnoDB.');
        }
    }
    private static function insert(string $table,array $values): int {
        global $wpdb;
        if($wpdb->insert($table,$values)===false) throw new \RuntimeException('Не удалось записать демоданные. Импорт отменён.');
        return (int)$wpdb->insert_id;
    }
    public static function create(): array {
        if(!current_user_can('manage_options')) throw new \RuntimeException('Только владелец сайта может создать демоданные.');
        return self::seed(get_current_user_id());
    }
    private static function seed(int $actor,?string $password=null): array {
        $lock=self::lock();$users=[];$posts=[];$terms=[];$userObjects=[];
        if(function_exists('set_time_limit')) @set_time_limit(180);
        try {
            wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            $existing=get_option(self::OPTION);
            if(is_array($existing)) return ['message'=>'Демонабор уже создан. Повторных пользователей и операций не добавлено.','summary'=>$existing['summary']];
            self::preflight();$plan=self::plan(Database::now());
            foreach(array_merge($plan['students'],$plan['tutors']) as $row) if(username_exists($row['login']) || email_exists($row['login'].'@example.invalid')) throw new \RuntimeException('Есть совпадение с существующим демологином. Ничего не изменено.');
            $password??='123456';
            $manifest=Database::transaction(static function() use ($plan,$password,$actor,&$users,&$posts,&$terms,&$userObjects) {
                global $wpdb;
                $ids=['students'=>[],'tutors'=>[]];$manifest=['users'=>[],'profiles'=>[],'bookings'=>[],'slots'=>[],'journal'=>[],'created_at'=>$plan['now']];
                foreach(['students'=>'tcs_student','tutors'=>'tcs_tutor'] as $group=>$role) foreach($plan[$group] as $row) {
                    $id=wp_insert_user(['user_login'=>$row['login'],'user_email'=>$row['login'].'@example.invalid','user_pass'=>$password,'display_name'=>$row['name'],'role'=>$role,'user_registered'=>$plan['registered_at'],'description'=>'Вымышленный участник учебного демонабора MarleVox.']);
                    if(is_wp_error($id)) throw new \RuntimeException('Не удалось создать демопользователя. Импорт отменён.');
                    $users[]=$id;$userObjects[]=get_userdata($id);$ids[$group][]=$id;$manifest['users'][]=$id;
                    update_user_meta($id,'_tcs_demo_batch',self::TAG);
                    if(get_user_meta($id,'_tcs_demo_batch',true)!==self::TAG) throw new \RuntimeException('Не удалось отметить демопользователя.');
                    self::insert(Database::table('wallets'),['user_id'=>$id,'balance_cents'=>0,'created_at'=>$plan['registered_at'],'updated_at'=>$plan['registered_at']]);
                }
                foreach($plan['tutors'] as $i=>$row) {
                    $term=term_exists($row['subject'],'tutor_subject');
                    if(!$term) $term=wp_insert_term($row['subject'],'tutor_subject');
                    if(is_wp_error($term)) throw new \RuntimeException('Не удалось подготовить предметы.');
                    $terms[]=(int)$term['term_id'];
                    $id=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$ids['tutors'][$i],'post_title'=>$row['name'],'post_content'=>$row['description'],'post_date_gmt'=>$plan['registered_at'],'post_date'=>get_date_from_gmt($plan['registered_at'])],true);
                    if(is_wp_error($id)) throw new \RuntimeException('Не удалось создать анкету.');
                    $posts[]=$id;$manifest['profiles'][]=$id;
                    foreach(['_mv_rate_cents'=>(string)Wallet::cents($row['rate']),'_tcs_education'=>$row['education'],'_tcs_experience'=>(string)$row['experience'],'_tcs_demo_batch'=>self::TAG] as $key=>$value) {update_post_meta($id,$key,$value);if((string)get_post_meta($id,$key,true)!==$value) throw new \RuntimeException('Не удалось заполнить анкету.');}
                    $language=LanguageProfiles::demo($i);
                    foreach (LanguageProfiles::FIELDS as $key) {
                        update_post_meta($id,'_mv_'.$key,$language[$key]);
                        if (get_post_meta($id,'_mv_'.$key,true)!==$language[$key]) throw new \RuntimeException('Не удалось заполнить языковые параметры.');
                    }
                    update_post_meta($id,'_mv_adapted','1');
                    update_post_meta($id, '_mv_demo_rate_version', 'affordable-byn-v2:' . Wallet::cents($row['rate']));
                    if(is_wp_error(wp_set_object_terms($id,[(int)$term['term_id']],'tutor_subject'))) throw new \RuntimeException('Не удалось назначить предмет.');
                }
                $events=[];
                foreach($ids['students'] as $id) foreach([0,1] as $n) $events[]=['user'=>$id,'delta'=>180000,'type'=>'topup','booking'=>0,'at'=>self::date(strtotime($plan['registered_at'].' UTC')+(2+$n*65)*86400),'key'=>'demo:'.self::TAG.':'.$id.':'.$n];
                foreach($plan['bookings'] as $i=>$row) {
                    $student=$ids['students'][$row['student']];$tutor=$ids['tutors'][$row['tutor']];
                    $request=self::TAG.':'.$i;
                    $b=self::insert(Database::table('bookings'),['student_id'=>$student,'tutor_id'=>$tutor,'start_at'=>$row['start_at'],'end_at'=>$row['end_at'],'duration_minutes'=>60,'rate_cents'=>Wallet::cents($row['price']),'price_cents'=>Wallet::cents($row['price']),'completed_at'=>$row['booking_status']==='completed'?$row['updated_at']:null,'topic'=>'Разговорная практика: язык для повседневного общения','review_text'=>$row['tutor_rating']!==null?'Понятные объяснения и полезная разговорная практика.':'','booking_status'=>$row['booking_status'],'payment_status'=>$row['payment_status'],'tutor_confirmed_at'=>$row['tutor_confirmed_at'],'student_confirmed_at'=>$row['student_confirmed_at'],'tutor_rating'=>$row['tutor_rating'],'student_rating'=>$row['student_rating'],'cancel_reason'=>$row['cancel_reason'],'request_id'=>$request,'request_hash'=>hash('sha256','demo|'.$request),'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at'],'resolved_by'=>$row['resolved']?$actor:null,'resolved_at'=>$row['resolved']?$row['updated_at']:null]);
                    $manifest['bookings'][]=$b;
                    $manifest['slots'][]=self::insert(Database::table('slots'),['tutor_id'=>$tutor,'start_at'=>$row['start_at'],'end_at'=>$row['end_at'],'status'=>$row['booking_status']==='cancelled'?'free':'booked','booking_id'=>$row['booking_status']==='cancelled'?null:$b,'created_at'=>$row['created_at']]);
                    $price=Wallet::cents($row['price']);
                    $events[]=['user'=>$student,'delta'=>-$price,'type'=>'hold','booking'=>$b,'at'=>$row['created_at'],'key'=>'hold:'.$b];
                    if($row['payment_status']!=='held') {$refund=$row['payment_status']==='refunded';$type=$refund?'refund':'release';$events[]=['user'=>$refund?$student:$tutor,'delta'=>$price,'type'=>$type,'booking'=>$b,'at'=>$row['updated_at'],'key'=>$type.':'.$b];}
                }
                foreach($plan['slots'] as $row) $manifest['slots'][]=self::insert(Database::table('slots'),['tutor_id'=>$ids['tutors'][$row['tutor']],'start_at'=>$row['start_at'],'end_at'=>$row['end_at'],'status'=>'free','created_at'=>$plan['now']]);
                usort($events,static fn($a,$b)=>strcmp($a['at'],$b['at'])?:strcmp($a['key'],$b['key']));$balances=array_fill_keys($users,0);
                foreach($events as $event) {
                    $id=$event['user'];$balances[$id]+=$event['delta'];
                    if($balances[$id]<0) throw new \RuntimeException('Ошибка финансовой последовательности. Импорт отменён.');
                    $amount=Wallet::money(abs($event['delta']));
                    $manifest['journal'][]=self::insert(Database::table('wallet_transactions'),['operation_key'=>$event['key'],'entry_type'=>$event['type'],'user_id'=>$id,'booking_id'=>$event['booking']?:null,'from_account'=>$event['type']==='topup'?'external:demo':($event['type']==='hold'?'wallet:'.$id:'reserve:'.$event['booking']),'to_account'=>$event['type']==='hold'?'reserve:'.$event['booking']:'wallet:'.$id,'amount_cents'=>abs($event['delta']),'delta_cents'=>$event['delta'],'balance_after_cents'=>$balances[$id],'actor_id'=>$event['type']==='topup'||$event['type']==='hold'?$id:$actor,'request_hash'=>hash('sha256',$event['type'].'|'.$event['booking'].'|'.$amount),'reason'=>'Учебный демонабор: '.['topup'=>'пополнение','hold'=>'резервирование за занятие','refund'=>'возврат','release'=>'начисление за занятие'][$event['type']],'created_at'=>$event['at']]);
                }
                foreach($balances as $id=>$balance) if($wpdb->update(Database::table('wallets'),['balance_cents'=>$balance,'updated_at'=>$plan['now']],['user_id'=>$id])===false) throw new \RuntimeException('Не удалось сохранить демобаланс.');
                $counts=array_count_values(array_column($plan['bookings'],'booking_status'));
                $held=array_sum(array_map(static fn($r)=>$r['payment_status']==='held'?Wallet::cents($r['price']):0,$plan['bookings']));
                if(array_sum($balances)+$held!==50*360000) throw new \RuntimeException('Финансовая сверка не сошлась.');
                $manifest['summary']=['students'=>50,'tutors'=>12,'bookings'=>count($plan['bookings']),'completed'=>$counts['completed']??0,'cancelled'=>$counts['cancelled']??0,'scheduled'=>$counts['scheduled']??0,'disputed'=>$counts['disputed']??0,'free_slots'=>count($plan['slots']),'journal'=>count($events),'topups_byn'=>'180000.00','held_byn'=>Wallet::money($held),'balances_byn'=>Wallet::money(array_sum($balances))];
                update_option(self::OPTION,$manifest,false);
                if(get_option(self::OPTION)!==$manifest) throw new \RuntimeException('Не удалось сохранить отметку импорта.');
                return $manifest;
            });
            return ['message'=>'Учебные данные созданы. Пароль всех созданных учеников и репетиторов: 123456.','summary'=>$manifest['summary']];
        } finally {
            foreach($userObjects as $user) if($user) clean_user_cache($user);foreach($posts as $id) clean_post_cache($id);
            foreach($terms as $id) clean_term_cache($id,'tutor_subject');
            wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            global $wpdb;$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
    private static function countRows(string $sql): int {
        global $wpdb;$result=$wpdb->get_var($sql);
        if($result===null || $wpdb->last_error) throw new \RuntimeException('Не удалось проверить сохранность данных. Удаление отменено.');
        return (int)$result;
    }
    public static function remove(): array {
        if(!current_user_can('manage_options')) throw new \RuntimeException('Только владелец может удалить демонабор.');
        $lock=self::lock();$users=[];$profiles=[];$locks=[];
        try {
            self::preflight();wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');$batch=get_option(self::OPTION);
            if(!is_array($batch)) return ['message'=>'Демонабора нет.'];
            global $wpdb;
            $users=array_map('intval',$batch['users']);$profiles=array_map('intval',$batch['profiles']);
            $uid=implode(',',$users);$pid=implode(',',$profiles);
            // Preserve any conversation with a demo participant, including a partially saved import.
            if ((int)get_option('marlevox_messenger_schema',0)>0 && self::countRows('SELECT COUNT(*) FROM '.Messenger::table('conversations')." WHERE student_id IN ($uid) OR tutor_id IN ($uid)")) throw new \RuntimeException('У демопользователей есть переписка. Автоматическое удаление остановлено, чтобы её сохранить.');
            foreach($users as $id) { $user=get_userdata($id);if(!$user||get_user_meta($id,'_tcs_demo_batch',true)!==self::TAG||user_can($user,'manage_options')||user_can($user,'tcs_manage')) throw new \RuntimeException('Состав демопользователей изменился. Автоматическое удаление остановлено.'); }
            foreach($profiles as $id) if(get_post_meta($id,'_tcs_demo_batch',true)!==self::TAG) throw new \RuntimeException('Принадлежность анкеты демонабору не подтверждена. Удаление остановлено.');
            foreach($users as $id) if(get_user_meta($id,'session_tokens',true)) throw new \RuntimeException('Выйдите из всех демоаккаунтов перед удалением набора.');
            foreach($users as $id) foreach(['tcs_profile_'.md5($wpdb->prefix.'|'.$id),'tcs_schedule_'.md5($wpdb->prefix.'|tutor:'.$id),'tcs_schedule_'.md5($wpdb->prefix.'|student:'.$id)] as $key) {
                if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,1)',$key))!==1) throw new \RuntimeException('Демопользователь сейчас выполняет действие. Повторите позже.');
                $locks[]=$key;
            }
            Database::transaction(static function() use ($wpdb,$batch,$uid,$pid) {
                Database::query('SELECT user_id FROM '.Database::table('wallets')." WHERE user_id IN ($uid) FOR UPDATE");
            // Fail closed after any activity beyond the imported set. Never cascade into live users.
            foreach(['bookings'=>"student_id IN ($uid) OR tutor_id IN ($uid)",'slots'=>"tutor_id IN ($uid)",'wallet_transactions'=>"user_id IN ($uid) OR booking_id IN (".implode(',',array_map('intval',$batch['bookings'])).")"] as $suffix=>$where) {
                $allowed=implode(',',array_map('intval',$batch[$suffix==='wallet_transactions'?'journal':$suffix]));
                if(self::countRows('SELECT COUNT(*) FROM '.Database::table($suffix)." WHERE ($where) AND id NOT IN ($allowed)")) throw new \RuntimeException('У демопользователей появилась новая активность. Автоматическое удаление остановлено, чтобы её сохранить.');
            }
            if(self::countRows("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author IN ($uid) AND ID NOT IN ($pid)") || self::countRows("SELECT COUNT(*) FROM {$wpdb->comments} WHERE user_id IN ($uid)") || self::countRows('SELECT COUNT(*) FROM '.Database::table('packages')." WHERE student_id IN ($uid) OR tutor_id IN ($uid)")) throw new \RuntimeException('Есть новые материалы, комментарии или пакеты. Автоматическое удаление остановлено.');

                foreach(['wallet_transactions'=>'journal','slots'=>'slots','bookings'=>'bookings'] as $table=>$key) Database::query('DELETE FROM '.Database::table($table).' WHERE id IN ('.implode(',',array_map('intval',$batch[$key])).')');
                Database::query('DELETE FROM '.Database::table('wallets')." WHERE user_id IN ($uid)");
                // No WordPress cascade hooks: delete only exact manifest IDs, keeping unrelated records.
                Database::query("DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ($pid)");
                Database::query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($pid)");
                Database::query("DELETE FROM {$wpdb->posts} WHERE ID IN ($pid)");
                Database::query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN ($uid)");
                Database::query("DELETE FROM {$wpdb->users} WHERE ID IN ($uid)");
                delete_option(self::OPTION);
                if(get_option(self::OPTION)!==false) throw new \RuntimeException('Не удалось завершить удаление.');
            });
            $termIds=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false,'fields'=>'ids']);
            if(!is_wp_error($termIds)) wp_update_term_count_now($termIds,'tutor_subject');
            return ['message'=>'Импортированный демонабор удалён. Существовавшие до него пользователи и данные сохранены.'];
        } finally {
            foreach($users as $id) clean_user_cache($id);foreach($profiles as $id) clean_post_cache($id);
            wp_cache_delete(self::OPTION,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
            global $wpdb;foreach($locks as $key) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key));$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }
    public static function page(): string {
        if(!current_user_can('manage_options')) return '<p>Нет доступа.</p>';
        $batch=get_option(self::OPTION);$exists=is_array($batch);
        $out='<style>.tcs-demo-form label{display:grid;gap:8px;max-width:360px}.tcs-demo-form input{width:100%;min-width:0}.tcs-demo-form button{max-width:100%;white-space:normal;margin-top:12px}.tcs-demo-form [role=status]{overflow-wrap:anywhere}</style><section class="tm-card"><h2>История активного сайта</h2><p>50 вымышленных учеников и 12 опубликованных анкет репетиторов с растровыми демонстрационными портретами. Загруженные фотографии имеют приоритет. Занятия в прошлом и будущем, отмены, оценки, споры и согласованный журнал демоденег. Реальные письма не отправляются, адреса — example.invalid.</p><p>Даты отсчитываются от момента создания. Существующие аккаунты не меняются. Импорт выполняется только по этой кнопке.</p>';
        if($exists) { $out.='<p>Текущая сверка BYN: '.(Finance::reconcile()['ok']?'сошлась':'есть расхождение').'.</p><h3>Демонабор создан</h3><p>Сводка на момент импорта; текущие занятия и балансы доступны в разделах кабинета.</p><dl>';foreach($batch['summary'] as $key=>$value) $out.='<dt>'.esc_html(['students'=>'Ученики','tutors'=>'Репетиторы','bookings'=>'Всего занятий','completed'=>'Проведено','cancelled'=>'Отменено / возвраты','scheduled'=>'Запланировано / ждёт подтверждения','disputed'=>'Открытые споры','free_slots'=>'Свободные часы','journal'=>'Операции','topups_byn'=>'Пополнения, BYN','held_byn'=>'В резерве, BYN','balances_byn'=>'Баланс участников, BYN'][$key]??$key).'</dt><dd>'.esc_html((string)$value).'</dd>';$out.='</dl><p>Логины: tm_demo_student_01 … tm_demo_student_50; tm_demo_tutor_01 … tm_demo_tutor_12. Это обычные участники без прав администратора. Пароль всех созданных учеников и репетиторов: 123456. Существующие аккаунты владельца и администраторов не изменяются.</p>'; }
        $out.='<form class="tcs-demo-form" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_demo_data"><input type="hidden" name="operation" value="create">'.wp_nonce_field('tcs_demo_data','nonce',false,false).'<button>'.($exists?'Проверить: не создавать дубликаты':'Создать демоданные').'</button><p role="status" aria-live="polite" style="white-space:pre-wrap"></p></form></section>';
        if($exists) $out.='<section class="tm-card"><h2>Удаление демонабора</h2><p>Удалятся только записи этого импорта. Если появилась новая активность или аккаунту выданы права администратора, автоматическое удаление будет остановлено.</p><form class="tcs-demo-form" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_demo_data"><input type="hidden" name="operation" value="remove">'.wp_nonce_field('tcs_demo_data','nonce',false,false).'<label>Введите DELETE DEMO <input name="confirmation" required pattern="DELETE DEMO" autocomplete="off"></label><button class="tm-secondary">Удалить демонабор</button><p role="status" aria-live="polite"></p></form></section>';
        if (class_exists(DefenseData::class)) $out.=DefenseData::panel();
        if (class_exists(DefenseConversation::class)) $out.=DefenseConversation::panel();
        return $out.<<<'HTML'
<script>document.querySelectorAll('.tcs-demo-form').forEach(form=>form.addEventListener('submit',async e=>{e.preventDefault();const button=form.querySelector('button'),status=form.querySelector('[role=status]');if(button.disabled)return;button.disabled=true;status.textContent='Обрабатываем демонабор…';try{const r=await fetch(form.action,{method:'POST',credentials:'same-origin',body:new FormData(form),headers:{Accept:'application/json'}});const data=await r.json();status.textContent=data.data.message;if(data.success){const link=document.createElement('a');link.href=location.href;link.textContent=' Обновить сводку';status.append(link);}}catch{status.textContent='Ответ не получен. Обновите страницу и проверьте сводку: повторный запуск не создаёт дубликаты.';}finally{button.disabled=false;}}));</script>
HTML;
    }
}

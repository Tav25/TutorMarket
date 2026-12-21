<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Calendar transport. Financial bookings still go through Finance::book. */
final class Planner {
    public static function hooks(): void {
        add_action('wp_ajax_mv_calendar',[self::class,'handle']);
        add_action('wp_ajax_nopriv_mv_calendar',[self::class,'handle']);
    }

    public static function widget(string $mode,int $tutor=0): string {
        if ($mode==='admin' ? !AdminPanel::allowed() : ($mode!=='public' && (!in_array($mode,['student','tutor'],true) || !Auth::role(get_current_user_id(),$mode)))) return '';
        $config=['mode'=>$mode,'tutor'=>$tutor,'endpoint'=>wp_make_link_relative(admin_url('admin-ajax.php')),
            'nonce'=>wp_create_nonce('mv_calendar_byn'),'bookingNonce'=>wp_create_nonce('tcs_schedule_byn'),
            'canBook'=>Auth::role(get_current_user_id(),'student'),'login'=>home_url('/login/'),
            'lessons'=>$mode==='admin'?AdminPanel::url('lessons'):Dashboard::link($mode==='tutor'?'tutor':'student','lessons'),'lessonParam'=>$mode==='admin'?'id':'lesson_id','lessonHash'=>$mode==='admin'?'aw-lesson-':'mv-lesson-'];
        return '<div class="mv-planner" data-planner="'.esc_attr(wp_json_encode($config)).'">'
            .'<p class="mv-planner-loading" role="status">Загружаем календарь…</p><noscript>Для календаря включите JavaScript. Время в списке занятий ниже указано в UTC.</noscript></div>'
            .'<link rel="stylesheet" href="'.esc_url(plugins_url('assets/planner.css',dirname(__DIR__).'/tutor-core-system.php')).'?v='.VERSION.'">'
            .'<script src="'.esc_url(plugins_url('assets/planner.js',dirname(__DIR__).'/tutor-core-system.php')).'?v='.VERSION.'" defer></script>';
    }

    private static function utc(string $value): string {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$value) throw new \RuntimeException('Некорректный диапазон календаря.');
        return $date->format('Y-m-d H:i:s');
    }

    public static function feed(string $mode,int $tutor,string $from,string $until): array {
        global $wpdb;
        if (!in_array($mode,['public','student','tutor','admin'],true)) throw new \RuntimeException('Неизвестный календарь.');
        $user=get_current_user_id();
        if($mode==='admin'){if(!AdminPanel::allowed())throw new \RuntimeException('Нет доступа к расписанию преподавателя.');$target=get_userdata($tutor);if(!$target||!in_array('tcs_tutor',(array)$target->roles,true))throw new \RuntimeException('Преподаватель не найден.');}
        if ($mode!=='public' && $mode!=='admin' && !Auth::role($user,$mode)) throw new \RuntimeException('Этот календарь вам недоступен.');
        $from=self::utc($from);$until=self::utc($until);
        $span=strtotime($until.' UTC')-strtotime($from.' UTC');
        if ($span<=0 || $span>49*86400) throw new \RuntimeException('Выберите период до семи недель.');
        $slots=Database::table('slots');$bookings=Database::table('bookings');$events=[];$sources=[];
        $range=$wpdb->prepare('start_at<%s AND end_at>%s',$until,$from);
        if ($mode==='public') {
            $rate=Finance::rate($tutor); // Published language profile, never another user's private calendar.
            $taken=$wpdb->get_results($wpdb->prepare("SELECT * FROM $bookings WHERE tutor_id=%d AND booking_status IN ('scheduled','disputed') AND $range AND end_at>%s ORDER BY start_at",$tutor,Database::now()));
            $student=Auth::role($user,'student');$conflicts=[];
            if ($student) $conflicts=$wpdb->get_results($wpdb->prepare("SELECT start_at,end_at FROM $bookings WHERE student_id=%d AND tutor_id<>%d AND booking_status IN ('scheduled','disputed') AND $range",$user,$tutor));
            // A two-hour booking is one event, rather than one event per occupied slot.
            foreach ($taken as $row) {
                $mine=$student && (int)$row->student_id===$user;
                $events[]=self::event($row,$mine?'mine':'busy',$mine?'Ваш урок':'Занято',0);
            }
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $slots WHERE tutor_id=%d AND status IN ('free','booked') AND $range AND end_at>%s ORDER BY start_at",$tutor,Database::now()));
            foreach ($rows as $row) {
                // Never offer availability overlapping an active booking, including inconsistent old slots.
                if (array_filter($taken,static fn($booking)=>$booking->start_at<$row->end_at && $booking->end_at>$row->start_at)) continue;
                $free=$row->status==='free' && $row->start_at>Database::now();
                $event=self::event($row,$free?'free':'busy',$free?'Свободно':'Занято',$free?(int)$row->id:0);
                // Personal conflicts disable booking without appearing as this teacher's appointments.
                if ($free && array_filter($conflicts,static fn($booking)=>$booking->start_at<$row->end_at && $booking->end_at>$row->start_at)) $event['conflict']=true;
                $events[]=$event;
            }
            if ($student) {
                $sources[]=['id'=>0,'unit'=>$rate,'label'=>'Свободный кошелёк · '.Wallet::money($rate).' BYN / час','remaining'=>null];
                $packages=Database::table('packages');
                foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $packages WHERE student_id=%d AND tutor_id=%d AND status='open' AND remaining_units>0 ORDER BY id",$user,$tutor)) as $pack) {
                    $sources[]=['id'=>(int)$pack->id,'unit'=>(int)$pack->unit_cents,'remaining'=>(int)$pack->remaining_units,'label'=>'Абонемент №'.(int)$pack->id.' · осталось '.(int)$pack->remaining_units.' · '.Wallet::money((int)$pack->unit_cents).' BYN / час'];
                }
            }
        } else {
            $owner=$mode==='admin'?$tutor:$user;
            if ($mode==='tutor'||$mode==='admin') foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $slots WHERE tutor_id=%d AND status='free' AND $range AND start_at>%s ORDER BY start_at",$owner,Database::now())) as $row) $events[]=self::event($row,'free','Свободно',(int)$row->id);
            $field=$mode==='student'?'student_id':'tutor_id';
            foreach ($wpdb->get_results($wpdb->prepare("SELECT * FROM $bookings WHERE $field=%d AND $range ORDER BY start_at",$owner)) as $row) {
                $person=get_userdata((int)($mode!=='student'?$row->student_id:$row->tutor_id));
                $title=$person?$person->display_name:($mode!=='student'?'Ученик':'Преподаватель');
                $event=self::event($row,$row->booking_status,$title,0);
                $event['booking']=(int)$row->id;$event['topic']=(string)$row->topic;
                $event['price']=Wallet::money((int)$row->price_cents).' BYN';$events[]=$event;
            }
        }
        return ['events'=>$events,'sources'=>$sources,'now'=>gmdate('Y-m-d\TH:i:s\Z')];
    }

    private static function event(object $row,string $status,string $title,int $slot): array {
        return ['start'=>str_replace(' ','T',$row->start_at).'Z','end'=>str_replace(' ','T',$row->end_at).'Z','status'=>$status,'title'=>$title,'slot'=>$slot];
    }

    /** Atomic range editing; the tutor wallet lock also serializes edits with Finance::book. */
    public static function edit(string $op,int $user,array $values,string $key): array {
        if ($user!==get_current_user_id() || !Auth::role($user,'tutor')) throw new \RuntimeException('Редактировать расписание может только преподаватель.');
        if (!in_array($op,['add','remove'],true) || !$values || count($values)>168) throw new \RuntimeException('Выберите от 1 до 168 часов.');
        $values=array_values(array_unique($values));
        if ($op==='add') {
            $values=array_map(static fn($value)=>Calendar::parseStart((string)$value),$values);sort($values);
            for ($i=1;$i<count($values);$i++) if (strtotime($values[$i].' UTC')-strtotime($values[$i-1].' UTC')<3600) throw new \RuntimeException('Выбранные часы пересекаются.');
        } else {
            foreach ($values as $value) if (!ctype_digit((string)$value) || (int)$value<1) throw new \RuntimeException('Выберите свободные слоты.');
            $values=array_map('intval',$values);sort($values,SORT_NUMERIC);
        }
        return Finance::request($user,0,'calendar_'.$op,$key,[$values],static function() use ($op,$user,$values) {
            global $wpdb;$table=Database::table('slots');$count=0;
            foreach ($values as $value) {
                if ($op==='add') {
                    $end=gmdate('Y-m-d H:i:s',strtotime($value.' UTC')+3600);
                    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE tutor_id=%d AND start_at<%s AND end_at>%s LIMIT 1 FOR UPDATE",$user,$end,$value))) throw new \RuntimeException('Часть времени уже занята. Обновите календарь и выделите свободные часы.');
                    Finance::insert($table,['tutor_id'=>$user,'start_at'=>$value,'end_at'=>$end,'status'=>'free','created_at'=>Database::now()]);
                } else {
                    $slot=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d FOR UPDATE",$value));
                    if (!$slot || (int)$slot->tutor_id!==$user || $slot->status!=='free' || $slot->start_at<=Database::now()) throw new \RuntimeException('Время уже изменилось. Удалять можно только свои будущие свободные часы.');
                    Database::query($wpdb->prepare("DELETE FROM $table WHERE id=%d",$value));
                }
                $count++;
            }
            return ['count'=>$count];
        });
    }

    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !check_ajax_referer('mv_calendar_byn','nonce',false)) wp_send_json_error(['message'=>'Обновите календарь и повторите действие.'],403);
        try {
            $op=Auth::value('op');
            if ($op==='feed') $result=self::feed(Auth::value('mode'),absint(Auth::value('tutor')),Auth::value('from'),Auth::value('until'));
            else {
                $values=json_decode(Auth::value('values'),true,512,JSON_THROW_ON_ERROR);
                if (!is_array($values) || array_filter($values,static fn($value)=>!is_scalar($value))) throw new \RuntimeException('Некорректное выделение времени.');
                $result=self::edit($op,get_current_user_id(),$values,Auth::value('request'));
            }
        } catch (\Throwable $error) {wp_send_json_error(['message'=>$error instanceof \RuntimeException&&$error->getMessage()!=='Database operation failed'?$error->getMessage():'Не удалось обновить календарь. Повторите попытку.'],422);}
        wp_send_json_success($result);
    }
}

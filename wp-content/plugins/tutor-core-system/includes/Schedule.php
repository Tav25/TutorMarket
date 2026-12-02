<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Schedule {
    private static function zone(): \DateTimeZone { return new \DateTimeZone('Europe/Minsk'); }

    public static function hooks(): void {
        add_action('wp_ajax_tcs_schedule',[self::class,'handle']);
        add_action('wp_ajax_nopriv_tcs_schedule',static function() {
            wp_send_json_error(['message'=>'Войдите в аккаунт ученика или репетитора.'],401);
        });
        add_filter('the_content',static function($content) {
            if (!is_singular('tutor_profile') || !in_the_loop() || !is_main_query()) return $content;
            $post=get_post();
            return $content.self::available((int)$post->post_author).self::script();
        });
    }

    public static function parseStart(string $value): string {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,self::zone());
        if (!$date || $date->format('Y-m-d\TH:i')!==$value) throw new \RuntimeException('Укажите корректные дату и время.');
        if ($date->getTimestamp()<=time()) throw new \RuntimeException('Выберите время в будущем.');
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function label(string $date): string {
        return (new \DateTimeImmutable($date,new \DateTimeZone('UTC')))->setTimezone(self::zone())->format('d.m.Y H:i');
    }

    private static function profile(int $tutor): ?\WP_Post {
        if (!Auth::role($tutor,'tutor')) return null;
        $ids=get_posts(['post_type'=>'tutor_profile','post_status'=>'publish','author'=>$tutor,'numberposts'=>1,'orderby'=>'ID','order'=>'ASC']);
        return $ids[0]??null;
    }

    private static function form(string $op,string $body): string {
        return '<form class="tcs-schedule" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_schedule"><input type="hidden" name="op" value="'.esc_attr($op).'">'
            .wp_nonce_field('tcs_schedule','nonce',false,false).$body.'<p role="status" aria-live="polite"></p></form>';
    }

    public static function dashboard(int $user): string {
        global $wpdb;
        $out='<section><h2>Расписание и занятия</h2><p>Время: Минск (UTC+3). Продолжительность занятия — 60 минут.</p>';
        $slots=Database::table('slots');
        $tutor=Auth::role($user,'tutor');
        if ($tutor) {
            $out.=self::form('add','<label>Дата и время <input type="datetime-local" name="start" required min="'.esc_attr((new \DateTimeImmutable('now',self::zone()))->format('Y-m-d\TH:i')).'"></label> <button>Добавить свободный час</button>');
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $slots WHERE tutor_id=%d AND status='free' AND start_at>%s ORDER BY start_at",$user,Database::now()));
            $out.='<h3>Свободное время</h3>';
            if (!$rows) $out.='<p>Свободных часов пока нет.</p>';
            foreach ($rows as $slot) $out.='<div><p>'.esc_html(self::label($slot->start_at)).' — '.esc_html(self::label($slot->end_at)).'</p>'
                .self::form('delete','<input type="hidden" name="slot" value="'.(int)$slot->id.'"><button>Удалить свободный час</button>').'</div>';
        } else {
            $out.='<p>Выберите репетитора в <a href="'.esc_url(home_url('/tutors/')).'">каталоге</a>, откройте его анкету и выберите свободное время.</p>';
        }
        $bookings=Database::table('bookings');
        $column=$tutor?'tutor_id':'student_id';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $bookings WHERE $column=%d ORDER BY start_at DESC",$user));
        $out.='<h3>Мои занятия</h3>';
        if (!$rows) $out.='<p>Записей на занятия пока нет.</p>';
        foreach ($rows as $row) {
            $other=get_userdata((int)($tutor?$row->student_id:$row->tutor_id));
            $out.='<article><p>'.esc_html(self::label($row->start_at)).' — '.esc_html(self::label($row->end_at)).'</p><p>'
                .esc_html(($tutor?'Ученик: ':'Репетитор: ').($other?$other->display_name:'Аккаунт удалён')).'</p><p>'
                .esc_html($row->total_price_byn).' BYN · '.esc_html($row->booking_status==='scheduled'?'Запланировано':$row->booking_status)
                .' · Без списания средств (демо)</p>';
            if (!$tutor && $row->booking_status==='scheduled') {
                $links=get_user_meta((int)$row->tutor_id,'_tcs_meetings',true);
                foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$name) {
                    $link=is_array($links)?(string)($links[$key]??''):'';
                    if ($link!=='' && Profiles::validMeeting($key,$link)) $out.='<p><a href="'.esc_url($link).'" target="_blank" rel="noopener noreferrer">'.esc_html($name).'</a></p>';
                }
            }
            $out.='</article>';
        }
        return $out.'</section>'.self::script();
    }

    public static function available(int $tutor): string {
        global $wpdb;
        if (!self::profile($tutor)) return '';
        $out='<section><h2>Запись на занятие</h2><p>Минск (UTC+3). Занятие — 60 минут. Запись без списания средств (демо).</p>';
        if (!Auth::role(get_current_user_id(),'student')) return $out.'<p>Для записи войдите под аккаунтом ученика.</p></section>';
        $table=Database::table('slots');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE tutor_id=%d AND status='free' AND start_at>%s ORDER BY start_at",$tutor,Database::now()));
        if (!$rows) return $out.'<p>Свободного времени пока нет.</p></section>';
        $profile=self::profile($tutor);
        $price=get_post_meta($profile->ID,'_tcs_rate',true);
        foreach ($rows as $slot) $out.=self::form('book','<input type="hidden" name="slot" value="'.(int)$slot->id.'"><p>'
            .esc_html(self::label($slot->start_at)).' — '.esc_html(self::label($slot->end_at)).' · '.esc_html($price)
            .' BYN</p><button>Записаться</button>');
        return $out.'</section>';
    }

    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму записи.'],405);
        if (!check_ajax_referer('tcs_schedule','nonce',false)) wp_send_json_error(['message'=>'Форма устарела. Обновите страницу.'],403);
        global $wpdb;
        $user=get_current_user_id(); $op=Auth::value('op');
        $s=Database::table('slots'); $b=Database::table('bookings');
        $locks=[];
        try {
            if (!in_array($op,['add','delete','book'],true)) throw new \RuntimeException('Неизвестное действие.');
            if ($op==='book') {
                if (!Auth::role($user,'student')) throw new \RuntimeException('Запись доступна ученикам.');
                $slot=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE id=%d",absint(Auth::value('slot'))));
                if (!$slot) throw new \RuntimeException('Свободное время не найдено.');
                $tutor=(int)$slot->tutor_id;
            } else {
                if (!Auth::role($user,'tutor')) throw new \RuntimeException('Расписание доступно репетиторам.');
                $tutor=$user;
            }
            // Serialize all schedule changes for a tutor, and competing bookings by a student.
            $keys=['tutor:'.$tutor];
            if ($op==='book') $keys[]='student:'.$user;
            foreach ($keys as $key) {
                $lock='tcs_schedule_'.md5($wpdb->prefix.'|'.$key);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) throw new \RuntimeException('Расписание сейчас обновляется. Повторите попытку.');
                $locks[]=$lock;
            }
            Database::transaction(static function() use ($wpdb,$op,$user,$tutor,$s,$b) {
                $now=Database::now();
                if ($op==='add') {
                    $start=self::parseStart(Auth::value('start'));
                    $end=(new \DateTimeImmutable($start,new \DateTimeZone('UTC')))->modify('+60 minutes')->format('Y-m-d H:i:s');
                    $overlap=$wpdb->get_var($wpdb->prepare("SELECT id FROM $s WHERE tutor_id=%d AND start_at<%s AND end_at>%s LIMIT 1",$tutor,$end,$start));
                    if ($overlap) throw new \RuntimeException('Это время пересекается с уже добавленным занятием.');
                    Database::query($wpdb->prepare("INSERT INTO $s (tutor_id,start_at,end_at,status,created_at) VALUES (%d,%s,%s,'free',%s)",$tutor,$start,$end,$now));
                    return;
                }
                $slot=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE id=%d FOR UPDATE",absint(Auth::value('slot'))));
                if (!$slot) throw new \RuntimeException('Это время больше недоступно.');
                if ($op==='delete') {
                    if ((int)$slot->tutor_id!==$user || $slot->status!=='free') throw new \RuntimeException('Можно удалить только свой свободный час.');
                    Database::query($wpdb->prepare("DELETE FROM $s WHERE id=%d AND tutor_id=%d AND status='free'",$slot->id,$user));
                    return;
                }
                // Retry of an already committed request returns success, without a second booking.
                $request='slot:'.$slot->id;
                $existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND request_id=%s",$user,$request));
                if ($existing) return;
                if ($slot->status!=='free' || $slot->start_at<=$now) throw new \RuntimeException('Этот час уже занят или прошёл. Выберите другое время.');
                $profile=self::profile($tutor);
                if (!$profile) throw new \RuntimeException('Анкета репетитора больше недоступна.');
                $rate=get_post_meta($profile->ID,'_tcs_rate',true);
                if (!is_numeric($rate) || (float)$rate<=0) throw new \RuntimeException('У репетитора не указана цена занятия.');
                $overlap=$wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND booking_status='scheduled' AND start_at<%s AND end_at>%s LIMIT 1",$user,$slot->end_at,$slot->start_at));
                if ($overlap) throw new \RuntimeException('На это время у вас уже есть занятие.');
                Database::query($wpdb->prepare("INSERT INTO $b (student_id,tutor_id,start_at,end_at,duration_minutes,hourly_rate_byn,total_price_byn,booking_status,payment_status,request_id,request_hash,created_at,updated_at) VALUES (%d,%d,%s,%s,60,%s,%s,'scheduled','unpaid',%s,%s,%s,%s)",$user,$tutor,$slot->start_at,$slot->end_at,$rate,$rate,$request,hash('sha256',$user.'|'.$slot->id),$now,$now));
                $id=(int)$wpdb->insert_id;
                if (Database::query($wpdb->prepare("UPDATE $s SET status='booked',booking_id=%d WHERE id=%d AND status='free'",$id,$slot->id))!==1) throw new \RuntimeException('Этот час уже занят.');
            });
            $message=match($op) {'add'=>'Свободный час добавлен.','delete'=>'Свободный час удалён.',default=>'Вы записаны на занятие. Оно появилось в вашем кабинете.'};
        } catch (\Throwable $e) {
            // Return business errors to the form; keep database internals out of the UI.
            $message=$e instanceof \RuntimeException && $e->getMessage()!=='Database operation failed'
                ? $e->getMessage() : 'Не удалось сохранить изменения. Повторите попытку.';
            $failed=true;
        } finally {
            foreach (array_reverse($locks) as $lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
        if (!empty($failed)) wp_send_json_error(['message'=>$message],422);
        wp_send_json_success(['message'=>$message]);
    }

    private static function script(): string {
        return <<<'HTML'
<script>
(() => {
    document.querySelectorAll('form.tcs-schedule').forEach(form=>{
        if(form.dataset.bound) return;
        form.dataset.bound='1';
        form.addEventListener('submit',async event=>{
            event.preventDefault();
            const status=form.querySelector('[role="status"]'),button=form.querySelector('button');
            if(button.disabled) return;
            button.disabled=true; status.textContent='Сохраняем…';
            try {
                const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
                let result;
                try {result=await response.json();} catch {throw new Error('Сервер вернул неожиданный ответ (HTTP '+response.status+').');}
                if(!result || typeof result.success!=='boolean') throw new Error('Сервер вернул некорректный ответ.');
                status.textContent=result.data.message;
                if(!result.success) {button.disabled=false;return;}
                if(form.elements.namedItem('op').value==='book') {
                    button.textContent='Вы записаны';
                    const link=document.createElement('a');
                    link.href='/dashboard/';link.textContent='Открыть мои занятия';
                    status.append(document.createTextNode(' '),link);
                } else window.location.reload();
            } catch(error) {
                status.textContent=error.message||'Нет соединения с сервером. Повторите попытку.';
                button.disabled=false;
            }
        });
    });
})();
</script>
HTML;
    }
}

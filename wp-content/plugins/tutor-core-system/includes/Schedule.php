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
            $ratings=Ratings::summaries([(int)$post->post_author]);
            return $content.Ratings::summary($ratings[(int)$post->post_author]??null).self::available((int)$post->post_author).self::script();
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

    public static function dashboard(int $user,string $view='all'): string {
        if ($user!==get_current_user_id() || (!Auth::role($user,'student') && !Auth::role($user,'tutor'))) return '<p>Нет доступа к занятиям.</p>';
        global $wpdb;
        $out='<section><h2>'.($view==='slots'?'Расписание':($view==='lessons'?'Мои занятия':'Расписание и занятия')).'</h2><p>Время: Минск (UTC+3). Продолжительность занятия — 60 минут.</p>';
        $slots=Database::table('slots');
        $tutor=Auth::role($user,'tutor');
        if ($tutor && $view!=='lessons') {
            $out.=self::form('add','<label>Дата и время <input type="datetime-local" name="start" required min="'.esc_attr((new \DateTimeImmutable('now',self::zone()))->format('Y-m-d\TH:i')).'"></label> <button>Добавить свободный час</button>');
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $slots WHERE tutor_id=%d AND status='free' AND start_at>%s ORDER BY start_at",$user,Database::now()));
            $out.='<h3>Свободное время</h3>';
            if (!$rows) $out.='<p>Свободных часов пока нет.</p>';
            foreach ($rows as $slot) $out.='<div><p>'.esc_html(self::label($slot->start_at)).' — '.esc_html(self::label($slot->end_at)).'</p>'
                .self::form('delete','<input type="hidden" name="slot" value="'.(int)$slot->id.'"><button>Удалить свободный час</button>').'</div>';
        } elseif (!$tutor) {
            $out.='<p>Выберите репетитора в <a href="'.esc_url(home_url('/tutors/')).'">каталоге</a>, откройте его анкету и выберите свободное время.</p>';
        }
        if ($view==='slots') return $out.'</section>'.self::script();
        $bookings=Database::table('bookings');
        $column=$tutor?'tutor_id':'student_id';
        $filters=['all'=>'Все','upcoming'=>'Ближайшие','waiting'=>'Ждут подтверждения','completed'=>'Проведённые','cancelled'=>'Отменённые','disputed'=>'Спорные'];
        $filter=isset($_GET['lesson_filter'])&&is_string($_GET['lesson_filter'])?sanitize_key($_GET['lesson_filter']):'all';
        if (!isset($filters[$filter])) $filter='all';
        $page=isset($_GET['lesson_page'])&&is_scalar($_GET['lesson_page'])?max(1,min(100000,absint($_GET['lesson_page']))):1;
        $now=Database::now();$role=$tutor?'tutor':'student';$mine=$tutor?'tutor_confirmed_at':'student_confirmed_at';
        $where=$wpdb->prepare("$column=%d",$user);
        $where.=match($filter){
            'upcoming'=>$wpdb->prepare(" AND booking_status='scheduled' AND end_at>%s",$now),
            'waiting'=>$wpdb->prepare(" AND booking_status='scheduled' AND end_at<=%s AND $mine IS NULL",$now),
            'completed'=>" AND booking_status='completed'",'cancelled'=>" AND booking_status='cancelled'",'disputed'=>" AND booking_status='disputed'",default=>''};
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $bookings WHERE $where");
        $order=$filter==='upcoming'?'ASC':'DESC';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $bookings WHERE $where ORDER BY start_at $order,id $order LIMIT 20 OFFSET %d",($page-1)*20));
        $out.='<nav class="mv-lesson-filters" aria-label="Фильтр занятий">';
        foreach ($filters as $key=>$label) $out.='<a href="'.esc_url(Dashboard::link($role,'lessons',['lesson_filter'=>$key])).'" '.($filter===$key?'aria-current="page"':'').'>'.esc_html($label).'</a>';
        $out.='</nav><p class="tcs-help">Занятий найдено: '.$total.'</p>';
        if ($view!=='lessons') $out.='<h3>Мои занятия</h3>';
        if (!$rows) $out.='<p>Записей на занятия пока нет.</p>';
        foreach ($rows as $row) {
            if ((int)($tutor?$row->tutor_id:$row->student_id)!==$user) continue;
            $other=get_userdata((int)($tutor?$row->student_id:$row->tutor_id));
            $out.='<article><p>'.esc_html(self::label($row->start_at)).' — '.esc_html(self::label($row->end_at)).'</p><p>'
                .esc_html(($tutor?'Ученик: ':'Репетитор: ').($other?$other->display_name:'Аккаунт удалён')).'</p><p>'
                .esc_html($row->total_price_byn).' BYN · '.esc_html(['scheduled'=>'Запланировано','cancelled'=>'Отменено','completed'=>'Проведено','disputed'=>'Спор'][$row->booking_status]??$row->booking_status)
                .' · '.esc_html(['held'=>'Оплата зарезервирована','released'=>'Начислено репетитору','refunded'=>'Возвращено ученику','unpaid'=>'Без оплаты (ранняя демозапись)'][$row->payment_status]??$row->payment_status).'</p>';
            if (!$tutor && $row->booking_status==='scheduled') {
                $links=get_user_meta((int)$row->tutor_id,'_tcs_meetings',true);
                foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$name) {
                    $link=is_array($links)?(string)($links[$key]??''):'';
                    if ($link!=='' && Profiles::validMeeting($key,$link)) $out.='<p><a href="'.esc_url($link).'" target="_blank" rel="noopener noreferrer">'.esc_html($name).'</a></p>';
                }
            }
            if ($row->booking_status==='disputed') {
                $out.='<p><strong>Спор рассматривается администратором. Выплата заблокирована.</strong></p><p>Причина: '.esc_html((string)$row->cancel_reason).'</p>';
            }
            if ($row->resolved_by && $row->booking_status==='completed') {
                $out.='<p>Решение администратора: '.esc_html((string)$row->cancel_reason).'</p>';
            }
            if ($row->booking_status==='cancelled') {
                $out.='<p>Причина отмены: '.esc_html((string)$row->cancel_reason).'</p>';
            }
            if ($row->booking_status==='scheduled') {
                $now=Database::now();
                $body='<input type="hidden" name="booking" value="'.(int)$row->id.'">';
                if ($tutor || $row->start_at>$now) {
                    $out.=self::form('cancel',$body.'<label>Причина отмены <textarea name="reason" required maxlength="500"></textarea></label> <button>Отменить занятие</button>');
                } else {
                    $out.='<p>После начала ученик не может отменить занятие самостоятельно.</p>';
                    $out.=self::form('dispute',$body.'<label>Почему занятие не состоялось? <textarea name="reason" required maxlength="500"></textarea></label> <button>Сообщить о непроведении занятия</button>');
                }
                if ($row->end_at<=$now) {
                    $mine=$tutor?$row->tutor_confirmed_at:$row->student_confirmed_at;
                    $otherConfirmed=$tutor?$row->student_confirmed_at:$row->tutor_confirmed_at;
                    if (!$mine) $out.=self::form('confirm',$body.'<button>Подтвердить проведение занятия</button>');
                    else $out.='<p>Вы подтвердили проведение. Ожидается подтверждение второй стороны.</p>';
                    if ($otherConfirmed && !$mine) $out.='<p>Вторая сторона уже подтвердила проведение.</p>';
                } else {
                    $out.='<p>Подтверждение проведения станет доступно после '.esc_html(self::label($row->end_at)).'.</p>';
                }
            }
            if ($row->booking_status==='completed') $out.=Ratings::form($row,$tutor);
            $out.='</article>';
        }
        if ($total>20) $out.='<nav class="mv-dashboard-pagination" aria-label="Страницы занятий">'.(string)paginate_links(['base'=>str_replace('999999999','%#%',Dashboard::link($role,'lessons',['lesson_filter'=>$filter,'lesson_page'=>999999999])),'format'=>'','current'=>$page,'total'=>(int)ceil($total/20)]).'</nav>';
        return $out.'</section>'.self::script();
    }

    public static function available(int $tutor): string {
        global $wpdb;
        if (!self::profile($tutor)) return '';
        $out='<section><h2>Запись на занятие</h2><p>Минск (UTC+3). Занятие — 60 минут. При записи стоимость резервируется с демобаланса. Реальные деньги не используются.</p>';
        $canBook=Auth::role(get_current_user_id(),'student');
        if (!$canBook) $out.='<p>Для записи <a href="'.esc_url(home_url('/login/')).'">войдите под аккаунтом ученика</a>.</p>';
        if ($canBook) $out.='<p><a href="'.esc_url(home_url('/dashboard/')).'">Пополнить демобаланс в кабинете</a></p>';
        $table=Database::table('slots');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE tutor_id=%d AND status='free' AND start_at>%s ORDER BY start_at",$tutor,Database::now()));
        if (!$rows) return $out.'<p>Свободного времени пока нет.</p></section>';
        $profile=self::profile($tutor);
        $price=get_post_meta($profile->ID,'_tcs_rate',true);
        foreach ($rows as $slot) {
            if (!$canBook) { $out.='<p>'.esc_html(self::label($slot->start_at)).' — '.esc_html(self::label($slot->end_at)).'</p>';continue; }
            $out.=self::form('book','<input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'"><input type="hidden" name="slot" value="'.(int)$slot->id.'"><p>'
            .esc_html(self::label($slot->start_at)).' — '.esc_html(self::label($slot->end_at)).' · '.esc_html($price)
            .' BYN</p><button>Записаться</button>');
        }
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
            if (!in_array($op,['add','delete','book','cancel','confirm','rate','dispute'],true)) throw new \RuntimeException('Неизвестное действие.');
            $student=$user;
            if (in_array($op,['cancel','confirm','rate','dispute'],true)) {
                $booking=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE id=%d",absint(Auth::value('booking'))));
                if (!$booking || ((int)$booking->tutor_id!==$user && (int)$booking->student_id!==$user)) throw new \RuntimeException('Это занятие вам недоступно.');
                if (!Auth::role($user,(int)$booking->tutor_id===$user?'tutor':'student')) throw new \RuntimeException('Нет доступа к занятию.');
                $tutor=(int)$booking->tutor_id;
                $student=(int)$booking->student_id;
            } elseif ($op==='book') {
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
            if (in_array($op,['book','cancel','confirm','rate','dispute'],true)) $keys[]='student:'.$student;
            foreach ($keys as $key) {
                $lock='tcs_schedule_'.md5($wpdb->prefix.'|'.$key);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) throw new \RuntimeException('Расписание сейчас обновляется. Повторите попытку.');
                $locks[]=$lock;
            }
            Database::transaction(static function() use ($wpdb,$op,$user,$tutor,$s,$b) {
                $now=Database::now();
                if (in_array($op,['cancel','confirm','rate','dispute'],true)) {
                    self::changeBooking($op,$user,$now);
                    return;
                }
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
                $request=Auth::value('request');
                if ($request==='') $request='slot:'.$slot->id; // Compatibility with already open forms.
                if (!preg_match('/^[A-Za-z0-9:-]{1,64}$/D',$request)) throw new \RuntimeException('Обновите форму записи.');
                $hash=hash('sha256',$user.'|'.$slot->id);
                $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE student_id=%d AND request_id=%s",$user,$request));
                if ($existing) {
                    if (!hash_equals($existing->request_hash,$hash)) throw new \RuntimeException('Запрос уже использован для другого времени. Обновите страницу.');
                    if ($existing->booking_status==='cancelled') throw new \RuntimeException('Эта запись отменена. Обновите страницу для новой записи.');
                    return;
                }
                if ($slot->status!=='free' || $slot->start_at<=$now) throw new \RuntimeException('Этот час уже занят или прошёл. Выберите другое время.');
                $profile=self::profile($tutor);
                if (!$profile) throw new \RuntimeException('Анкета репетитора больше недоступна.');
                $rate=get_post_meta($profile->ID,'_tcs_rate',true);
                if (!is_numeric($rate) || (float)$rate<=0) throw new \RuntimeException('У репетитора не указана цена занятия.');
                $overlap=$wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND booking_status IN ('scheduled','disputed') AND start_at<%s AND end_at>%s LIMIT 1",$user,$slot->end_at,$slot->start_at));
                if ($overlap) throw new \RuntimeException('На это время у вас уже есть занятие.');
                Database::query($wpdb->prepare("INSERT INTO $b (student_id,tutor_id,start_at,end_at,duration_minutes,hourly_rate_byn,total_price_byn,booking_status,payment_status,request_id,request_hash,created_at,updated_at) VALUES (%d,%d,%s,%s,60,%s,%s,'scheduled','held',%s,%s,%s,%s)",$user,$tutor,$slot->start_at,$slot->end_at,$rate,$rate,$request,$hash,$now,$now));
                $id=(int)$wpdb->insert_id;
                Wallet::hold($user,$id,(string)$rate);
                if (Database::query($wpdb->prepare("UPDATE $s SET status='booked',booking_id=%d WHERE id=%d AND status='free'",$id,$slot->id))!==1) throw new \RuntimeException('Этот час уже занят.');
            });
            $message=match($op) {'add'=>'Свободный час добавлен.','delete'=>'Свободный час удалён.','cancel'=>'Занятие отменено.','confirm'=>'Подтверждение проведения сохранено.','rate'=>'Оценка сохранена.','dispute'=>'Спор передан администратору. Выплата заблокирована.',default=>'Вы записаны на занятие. Оно появилось в вашем кабинете.'};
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


    private static function changeBooking(string $op,int $user,string $now): void {
        global $wpdb;
        $b=Database::table('bookings'); $s=Database::table('slots');
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE id=%d FOR UPDATE",absint(Auth::value('booking'))));
        if (!$row || ((int)$row->student_id!==$user && (int)$row->tutor_id!==$user)) throw new \RuntimeException('Это занятие вам недоступно.');
        if ($op==='rate') {Ratings::save($row,$user);return;}
        if ($op==='dispute') {
            if ((int)$row->student_id!==$user || !Auth::role($user,'student')) throw new \RuntimeException('О непроведении занятия сообщает ученик.');
            if ($row->booking_status==='disputed') return;
            if ($row->booking_status!=='scheduled' || $row->start_at>$now) throw new \RuntimeException('Сообщить о непроведении можно после начала незавершённого занятия.');
            if (!in_array($row->payment_status,['held','unpaid'],true) || $row->package_id) throw new \RuntimeException('Статус оплаты занятия не позволяет открыть спор.');
            $reason=sanitize_textarea_field(Auth::value('reason'));
            if ($reason==='' || preg_match_all('/./us',$reason)>500) throw new \RuntimeException('Укажите причину спора (до 500 символов).');
            Database::query($wpdb->prepare("UPDATE $b SET booking_status='disputed',cancel_reason=%s,updated_at=%s WHERE id=%d",$reason,$now,$row->id));
            return;
        }
        $tutor=(int)$row->tutor_id===$user;
        // Repeated clicks are safe, but a terminal state cannot be changed to another one.
        if (($op==='cancel' && $row->booking_status==='cancelled') || ($op==='confirm' && $row->booking_status==='completed')) return;
        if ($row->booking_status!=='scheduled') throw new \RuntimeException('Статус этого занятия уже изменён. Обновите страницу.');
        if (!in_array($row->payment_status,['unpaid','held'],true) || $row->package_id) throw new \RuntimeException('Статус оплаты занятия не позволяет выполнить действие.');
        if ($op==='cancel') {
            if (!$tutor && $row->start_at<=$now) throw new \RuntimeException('Ученик может отменить занятие только до его начала.');
            $reason=sanitize_textarea_field(Auth::value('reason'));
            if ($reason==='' || preg_match_all('/./us',$reason)>500) throw new \RuntimeException('Укажите причину отмены (до 500 символов).');
            Wallet::settle($row,true);
            $payment=$row->payment_status==='held'?'refunded':'unpaid';
            Database::query($wpdb->prepare("UPDATE $b SET booking_status='cancelled',payment_status=%s,cancel_reason=%s,updated_at=%s WHERE id=%d",$payment,$reason,$now,$row->id));
            Database::query($wpdb->prepare("UPDATE $s SET status='free',booking_id=NULL WHERE booking_id=%d",$row->id));
            return;
        }
        if ($row->end_at>$now) throw new \RuntimeException('Подтвердить проведение можно только после окончания занятия.');
        $column=$tutor?'tutor_confirmed_at':'student_confirmed_at';
        if ($row->$column) return;
        $other=$tutor?$row->student_confirmed_at:$row->tutor_confirmed_at;
        $state=$other?'completed':'scheduled';
        if ($other) Wallet::settle($row,false);
        $payment=$other && $row->payment_status==='held'?'released':$row->payment_status;
        Database::query($wpdb->prepare("UPDATE $b SET $column=%s,booking_status=%s,payment_status=%s,updated_at=%s WHERE id=%d",$now,$state,$payment,$now,$row->id));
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

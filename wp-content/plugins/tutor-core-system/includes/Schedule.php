<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Schedule {
    public static function hooks(): void {
        add_action('wp_ajax_tcs_schedule',[self::class,'handle']);
        add_action('wp_ajax_nopriv_tcs_schedule',static function() {
            wp_send_json_error(['message'=>'Войдите в аккаунт ученика или репетитора.'],401);
        });
        add_filter('the_content',static function($content) {
            if (!is_singular('tutor_profile') || !in_the_loop() || !is_main_query()) return $content;
            $post=get_post();
            $ratings=Ratings::summaries([(int)$post->post_author]);
            return $content.Ratings::summary($ratings[(int)$post->post_author]??null).self::available((int)$post->post_author).Ratings::reviews((int)$post->post_author).self::script();
        });
    }

    public static function parseStart(string $value): string {return Calendar::parseStart($value);}
    private static function label(string $date): string {return Calendar::time($date);}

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
        $out='<section><h2>'.($view==='slots'?'Расписание':($view==='lessons'?'Мои занятия':'Расписание и занятия')).'</h2><p><span data-local-zone>Время UTC</span>. Продолжительность слота — 60 минут.</p>';
        $slots=Database::table('slots');
        $tutor=Auth::role($user,'tutor');
        if ($tutor && $view!=='lessons') {
            $out.=self::form('add','<label>Дата и время в вашем часовом поясе <input type="datetime-local" name="start" data-slot-start required></label><input type="hidden" name="start_utc"><button>Добавить свободный час</button>');
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $slots WHERE tutor_id=%d AND status='free' AND start_at>%s ORDER BY start_at",$user,Database::now()));
            $out.='<h3>Свободное время</h3>';
            if (!$rows) $out.='<p>Свободных часов пока нет.</p>';
            foreach ($rows as $slot) $out.='<div><p>'.self::label($slot->start_at).' — '.self::label($slot->end_at).'</p>'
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
            $out.='<article><p>'.self::label($row->start_at).' — '.self::label($row->end_at).'</p><p>'
                .esc_html(($tutor?'Ученик: ':'Репетитор: ').($other?$other->display_name:'Аккаунт удалён')).'</p><p>'
                .esc_html(Wallet::money((int)$row->price_cents)).' USD · '.esc_html(['scheduled'=>'Запланировано','cancelled'=>'Отменено','completed'=>'Проведено','disputed'=>'Спор'][$row->booking_status]??$row->booking_status)
                .' · '.esc_html(['held'=>'Оплата зарезервирована','released'=>'Начислено репетитору','refunded'=>'Возвращено ученику','unpaid'=>'Без оплаты (ранняя демозапись)'][$row->payment_status]??$row->payment_status).'</p>';
            $out.='<p>Тема: '.esc_html((string)$row->topic).'</p>';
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
                if ($row->start_at>$now) {
                    $out.=self::form('cancel',$body.'<label>Причина отмены <textarea name="reason" required maxlength="500"></textarea></label> <button>Отменить занятие</button>');
                } elseif (!$tutor) {
                    $out.='<p>После начала ученик не может отменить занятие самостоятельно.</p>';
                    $out.=self::form('dispute',$body.'<label>Почему занятие не состоялось? <textarea name="reason" required maxlength="500"></textarea></label> <button>Сообщить о непроведении занятия</button>');
                }
                if ($tutor && $row->start_at<=$now) $out.='<p>После начала отмена возможна через администратора. Ученик может открыть спор.</p>';
                if ($row->end_at<=$now) {
                    $mine=$tutor?$row->tutor_confirmed_at:$row->student_confirmed_at;
                    $otherConfirmed=$tutor?$row->student_confirmed_at:$row->tutor_confirmed_at;
                    if (!$mine) $out.=self::form('confirm',$body.'<button>Подтвердить проведение занятия</button>');
                    else $out.='<p>Вы подтвердили проведение. Ожидается подтверждение второй стороны.</p>';
                    if ($otherConfirmed && !$mine) $out.='<p>Вторая сторона уже подтвердила проведение.</p>';
                } else {
                    $out.='<p>Подтверждение проведения станет доступно после '.self::label($row->end_at).'.</p>';
                }
            }
            if ($row->booking_status==='completed') $out.=Ratings::form($row,$tutor);
            $out.='</article>';
        }
        if ($total>20) $out.='<nav class="mv-dashboard-pagination" aria-label="Страницы занятий">'.(string)paginate_links(['base'=>str_replace('999999999','%#%',Dashboard::link($role,'lessons',['lesson_filter'=>$filter,'lesson_page'=>999999999])),'format'=>'','current'=>$page,'total'=>(int)ceil($total/20)]).'</nav>';
        return $out.'</section>'.self::script();
    }

    public static function available(int $tutor): string {
        global $wpdb;if (!self::profile($tutor)) return '';
        $out=Packages::offer($tutor).'<section><h2>Запись на занятие</h2><p><span data-local-zone>Время UTC</span>. Свободные часы на ближайшие семь дней. При записи оплата переносится в резерв.</p>';
        $user=get_current_user_id();$canBook=Auth::role($user,'student');
        if (!$canBook) $out.='<p>Для записи <a href="'.esc_url(home_url('/login/')).'">войдите под аккаунтом ученика</a>.</p>';
        $table=Database::table('slots');$p=Database::table('packages');$now=Database::now();$until=gmdate('Y-m-d H:i:s',time()+7*86400);
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE tutor_id=%d AND status='free' AND start_at>%s AND start_at<%s ORDER BY start_at",$tutor,$now,$until));
        $packs=$canBook?$wpdb->get_results($wpdb->prepare("SELECT * FROM $p WHERE student_id=%d AND tutor_id=%d AND status='open' AND remaining_units>0 ORDER BY id",$user,$tutor)):[];
        if (!$rows) return $out.'<p>Свободных часов на ближайшие семь дней пока нет.</p></section>';
        $rate=Finance::rate($tutor);$sources='<option value="0" data-unit="'.$rate.'">Свободный кошелёк · '.esc_html(Wallet::money($rate)).' USD / час</option>';
        foreach ($packs as $pack) $sources.='<option value="'.(int)$pack->id.'" data-unit="'.(int)$pack->unit_cents.'">Абонемент №'.(int)$pack->id.' · осталось '.(int)$pack->remaining_units.' · '.esc_html(Wallet::money((int)$pack->unit_cents)).' USD / час</option>';
        foreach ($rows as $slot) {
            $time=self::label($slot->start_at).' — '.self::label($slot->end_at);
            if (!$canBook) {$out.='<p>'.$time.'</p>';continue;}
            $out.=self::form('book','<input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'"><input type="hidden" name="slot" value="'.(int)$slot->id.'"><p>'.$time.'</p><label>Продолжительность<select name="hours"><option value="1">1 час</option><option value="2">2 последовательных часа</option></select></label><input type="hidden" name="quote_unit" value="'.$rate.'"><label>Оплата<select name="package">'.$sources.'</select></label><label>Тема урока<textarea name="topic" required maxlength="500" placeholder="Например: разговорная практика для путешествий"></textarea></label><button>Записаться</button>');
        }
        return $out.'</section>';
    }
    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !check_ajax_referer('tcs_schedule','nonce',false)) wp_send_json_error(['message'=>'Войдите и обновите форму.'],403);
        global $wpdb;$user=get_current_user_id();$op=Auth::value('op');$lock=null;
        try {
            if ($op==='book') $result=Finance::book($user,absint(Auth::value('slot')),absint(Auth::value('hours')),absint(Auth::value('package')),Auth::value('topic'),Auth::value('request'),Auth::value('quote_unit')===''?null:(int)Auth::value('quote_unit'));
            elseif (in_array($op,['cancel','confirm','dispute'],true)) $result=Finance::change(absint(Auth::value('booking')),$op,$user,Auth::value('reason'));
            elseif ($op==='rate') {
                $id=absint(Auth::value('booking'));$row=Finance::booking($id);
                $result=Finance::request((int)$row->student_id,(int)$row->tutor_id,'rate','rate:'.$id.':'.$user,[Auth::value('rating'),Auth::value('review')],static function() use ($id,$user) {Ratings::save(Finance::booking($id,true),$user);return ['rated'=>true];});
            } elseif (in_array($op,['add','delete'],true)) {
                if (!Auth::role($user,'tutor')) throw new \RuntimeException('Расписание доступно репетитору.');
                $name='tcs_schedule_'.md5($wpdb->prefix.'|tutor:'.$user);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name))!==1) throw new \RuntimeException('Расписание обновляется. Повторите попытку.');
                $lock=$name;$s=Database::table('slots');
                $result=Database::transaction(static function() use ($wpdb,$op,$user,$s) {
                    if ($op==='add') {
                        $start=self::parseStart(Auth::value('start_utc'));$end=gmdate('Y-m-d H:i:s',strtotime($start.' UTC')+3600);
                        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $s WHERE tutor_id=%d AND start_at<%s AND end_at>%s LIMIT 1",$user,$end,$start))) throw new \RuntimeException('Время пересекается с существующим слотом.');
                        $id=Finance::insert($s,['tutor_id'=>$user,'start_at'=>$start,'end_at'=>$end,'status'=>'free','created_at'=>Database::now()]);return ['slot'=>$id];
                    }
                    $slot=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE id=%d FOR UPDATE",absint(Auth::value('slot'))));
                    if (!$slot || (int)$slot->tutor_id!==$user || $slot->status!=='free') throw new \RuntimeException('Можно удалить только свой свободный слот.');
                    Database::query($wpdb->prepare("DELETE FROM $s WHERE id=%d",$slot->id));return ['deleted'=>true];
                });
            } else throw new \RuntimeException('Неизвестное действие.');
        } catch (\Throwable $e) { $failed=true;$message=$e instanceof \RuntimeException&&$e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось сохранить изменения. Повторите попытку.'; }
        finally {if ($lock!==null) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        if (!empty($failed)) wp_send_json_error(['message'=>$message],422);
        wp_send_json_success(['message'=>match($op){'book'=>'Занятие забронировано.','add'=>'Свободный час добавлен.','delete'=>'Свободный час удалён.','cancel'=>'Занятие отменено, оплата возвращена в источник.','dispute'=>'Спор передан администратору.','rate'=>'Отзыв сохранён.',default=>'Подтверждение сохранено.'},'result'=>$result]);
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

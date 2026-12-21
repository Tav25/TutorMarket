<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Tutor's day-by-day agenda; all actions use the existing Schedule/Finance handlers. */
final class TutorLessons {
    public static function render(int $user): string {
        if (!Dashboard::allowed($user,'tutor')) return '<p>Нет доступа к занятиям.</p>';
        global $wpdb;$table=Database::table('bookings');$now=Database::now();
        $filters=['upcoming'=>'Ближайшие','waiting'=>'Ждут подтверждения','history'=>'История','disputed'=>'Споры'];
        $filter=isset($_GET['lesson_filter'])&&is_string($_GET['lesson_filter'])?sanitize_key($_GET['lesson_filter']):'upcoming';
        if (!in_array($filter,[...array_keys($filters),'all','completed','cancelled'],true)) $filter='upcoming';
        $selected=isset($_GET['lesson_id'])&&is_scalar($_GET['lesson_id'])?absint($_GET['lesson_id']):0;
        $page=isset($_GET['lesson_page'])&&is_scalar($_GET['lesson_page'])?max(1,min(100000,absint($_GET['lesson_page']))):1;
        if ($selected) {$filter='all';$page=1;}
        $where=$wpdb->prepare('tutor_id=%d',$user);
        if ($selected) $where.=$wpdb->prepare(' AND id=%d',$selected);
        $where.=match($filter){
            'upcoming'=>$wpdb->prepare(" AND booking_status='scheduled' AND end_at>%s",$now),
            'waiting'=>$wpdb->prepare(" AND booking_status='scheduled' AND end_at<=%s",$now),
            'history'=>" AND booking_status IN ('completed','cancelled')",
            'disputed'=>" AND booking_status='disputed'",'completed'=>" AND booking_status='completed'",'cancelled'=>" AND booking_status='cancelled'",default=>''};
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");$order=in_array($filter,['upcoming','waiting'],true)?'ASC':'DESC';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY start_at $order,id $order LIMIT 20 OFFSET %d",($page-1)*20));
        $out='<section class="mv-tutor-agenda"><div class="mv-agenda-heading"><div><p class="tcs-kicker">Ваш учебный день</p><h2>Мои занятия</h2><p>Встречи с учениками, подтверждения и история.</p></div><a class="mv-agenda-calendar-link" href="'.esc_url(Dashboard::link('tutor','schedule')).'">Открыть расписание</a></div>';
        $out.='<nav class="mv-agenda-filters" aria-label="Фильтр занятий">';
        foreach ($filters as $key=>$label) {
            $active=$filter===$key || ($key==='history'&&in_array($filter,['completed','cancelled'],true));
            $out.='<a href="'.esc_url(Dashboard::link('tutor','lessons',['lesson_filter'=>$key])).'" '.($active?'aria-current="page"':'').'>'.esc_html($label).'</a>';
        }
        $out.='</nav><div class="mv-agenda-meta"><span>Занятий найдено: '.$total.'</span><span data-local-zone>Время UTC</span><a href="'.esc_url(Dashboard::link('tutor','lessons',['lesson_filter'=>'all'])).'" '.($filter==='all'&&!$selected?'aria-current="page"':'').'>Все занятия</a></div>';
        if ($selected) $out.='<p class="mv-agenda-selected">Открыто выбранное занятие. <a href="'.esc_url(Dashboard::link('tutor','lessons')).'">Вернуться к ближайшим</a></p>';
        if (!$rows) {
            $hint=match($filter){'waiting'=>'Сейчас нет прошедших занятий, ожидающих подтверждения.','history','completed','cancelled'=>'Здесь появятся проведённые и отменённые занятия.','disputed'=>'Открытых споров нет.',default=>'Добавьте свободные часы в расписании — ученики смогут выбрать подходящее время.'};
            $out.='<div class="mv-agenda-empty"><h3>Здесь пока нет занятий</h3><p>'.esc_html($hint).'</p></div>';
        }
        $out.='<div data-tutor-agenda>'; $day='';
        foreach ($rows as $row) {
            if ((int)$row->tutor_id!==$user) continue;
            $date=substr($row->start_at,0,10);
            if ($date!==$day) {
                if ($day!=='') $out.='</div></section>';
                $out.='<section class="mv-agenda-day"><h3 class="mv-agenda-day-title">'.esc_html(gmdate('d.m.Y',strtotime($date.' UTC'))).' · UTC</h3><div class="mv-agenda-cards">';$day=$date;
            }
            $out.=self::card($row,$user,$now);
        }
        if ($day!=='') $out.='</div></section>';
        $out.='</div>';
        if ($total>20) $out.='<nav class="mv-dashboard-pagination" aria-label="Страницы занятий">'.(string)paginate_links(['base'=>str_replace('999999999','%#%',Dashboard::link('tutor','lessons',['lesson_filter'=>$filter,'lesson_page'=>999999999])),'format'=>'','current'=>$page,'total'=>(int)ceil($total/20)]).'</nav>';
        return $out.'</section><script src="'.esc_url(plugins_url('assets/tutor-lessons.js',dirname(__DIR__).'/tutor-core-system.php')).'?v='.VERSION.'" defer></script>'.Schedule::script();
    }

    private static function clock(string $date): string {
        return '<time data-lesson-clock datetime="'.esc_attr(str_replace(' ','T',$date).'Z').'">'.esc_html(substr($date,11,5)).'</time>';
    }

    private static function meetings(int $user): array {
        $links=get_user_meta($user,'_tcs_meetings',true);$valid=[];
        foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
            $url=is_array($links)?(string)($links[$key]??''):'';
            if ($url!==''&&Profiles::validMeeting($key,$url)) $valid[]=['label'=>$label,'url'=>$url];
        }
        return $valid;
    }

    private static function card(object $row,int $user,string $now): string {
        $id=(int)$row->id;$student=get_userdata((int)$row->student_id);$name=$student?$student->display_name:'Аккаунт удалён';
        $scheduled=$row->booking_status==='scheduled';$past=$row->end_at<=$now;$future=$row->start_at>$now;$confirmed=!empty($row->tutor_confirmed_at);
        $state=$scheduled?($past?($confirmed?'awaiting':'waiting'):($future?'scheduled':'live')):$row->booking_status;
        $label=['scheduled'=>'Запланировано','live'=>'Идёт занятие','waiting'=>'Ждёт подтверждения','awaiting'=>'Ждём ученика','completed'=>'Проведено','cancelled'=>'Отменено','disputed'=>'Спор'][$state]??'Занятие';
        $duration=(int)($row->duration_minutes??60);$durationLabel=match($duration){60=>'1 час',120=>'2 часа',default=>$duration.' мин'};
        $topic=trim((string)($row->topic??''))?:'Тема не указана';$meetings=$scheduled?self::meetings($user):[];
        $out='<article class="mv-lesson-card" id="mv-lesson-'.$id.'" data-lesson-start="'.esc_attr(str_replace(' ','T',$row->start_at).'Z').'" data-lesson-end="'.esc_attr(str_replace(' ','T',$row->end_at).'Z').'">';
        $out.='<div class="mv-lesson-main"><div class="mv-lesson-time"><div>'.self::clock($row->start_at).'<span aria-hidden="true">–</span>'.self::clock($row->end_at).'</div><small>'.esc_html($durationLabel).'</small><small data-lesson-end-day hidden></small></div>';
        $out.='<div class="mv-lesson-person"><p class="mv-lesson-caption">Ученик</p><h4>'.esc_html($name).'</h4><p class="mv-lesson-topic" title="'.esc_attr($topic).'">'.esc_html($topic).'</p>'.(class_exists(Messenger::class)&&$student?'<a class="mv-lesson-message" href="'.esc_url(Messenger::link('tutor',(int)$student->ID)).'">Написать ученику</a>':'').'</div>';
        $out.='<div class="mv-lesson-side"><span class="mv-lesson-status mv-status-'.esc_attr($state).'">'.esc_html($label).'</span>';
        if ($scheduled&&$past&&!$confirmed) $out.=Schedule::form('confirm','<input type="hidden" name="booking" value="'.$id.'"><button>Подтвердить проведение</button>');
        elseif ($scheduled&&!$past) {
            if ($meetings) $out.='<a class="mv-lesson-primary" href="'.esc_url($meetings[0]['url']).'" target="_blank" rel="noopener noreferrer" title="'.esc_attr($meetings[0]['label']).'">Открыть встречу</a>';
            else $out.='<a class="mv-lesson-setup" href="'.esc_url(Dashboard::link('tutor','profile')).'">Добавить ссылку на встречу</a>';
        }
        elseif ($state==='awaiting') $out.='<small class="mv-lesson-note">Проведение подтверждено вами</small>';
        elseif ($state==='disputed') $out.='<small class="mv-lesson-note">Рассматривает администратор</small>';
        $out.='</div></div><details class="mv-lesson-details"><summary>Подробнее <span>Занятие №'.$id.'</span></summary><div class="mv-lesson-details-body">';
        $payment=['held'=>'В резерве','released'=>'Начислено вам','refunded'=>'Возвращено ученику','unpaid'=>'Без оплаты: ранняя демозапись'][$row->payment_status]??$row->payment_status;
        $source=$row->payment_status==='unpaid'?'Ранняя демозапись':(!empty($row->package_id)?'Абонемент №'.(int)$row->package_id:'Свободный кошелёк ученика');
        $out.='<dl class="mv-lesson-finance"><div><dt>Стоимость</dt><dd>'.esc_html(Wallet::money((int)($row->price_cents??0))).' BYN</dd></div><div><dt>Оплата</dt><dd>'.esc_html($payment).'</dd></div><div><dt>Источник</dt><dd>'.esc_html($source).'</dd></div></dl><p class="mv-lesson-full-topic"><strong>Тема:</strong> '.esc_html($topic).'</p>';
        if ($scheduled) {
            if (!$past) {
                if ($meetings) {$out.='<div class="mv-lesson-meetings">';foreach ($meetings as $link) $out.='<a href="'.esc_url($link['url']).'" target="_blank" rel="noopener noreferrer">'.esc_html($link['label']).'</a>';$out.='</div>';}
                $out.='<p class="mv-lesson-note">Подтвердить проведение можно после окончания: '.Calendar::time($row->end_at).'.</p>';
            } elseif ($confirmed) $out.='<p class="mv-lesson-note">Ожидается подтверждение ученика. Если спора нет, начисление выполняется при входе в кабинет через 24 часа от окончания урока или вашего подтверждения — что позже.</p>';
            else $out.='<p class="mv-lesson-note">Занятие закончилось. Подтвердите проведение кнопкой в карточке. Оплата пока остаётся в резерве.</p>';
            if ($future) $out.='<details class="mv-lesson-cancel"><summary>Отменить занятие</summary>'.Schedule::form('cancel','<input type="hidden" name="booking" value="'.$id.'"><label>Причина отмены<textarea name="reason" required maxlength="500" rows="3"></textarea></label><button>Подтвердить отмену</button>').'</details>';
            else $out.='<p class="mv-lesson-note">После начала отмена рассматривается администратором. Ученик может открыть спор.</p>';
        }
        if ($row->booking_status==='disputed') $out.='<p class="mv-lesson-alert">Выплата заморожена до решения администратора.</p>';
        if (!empty($row->cancel_reason)) $out.='<p><strong>'.($row->booking_status==='disputed'?'Причина спора':(!empty($row->resolved_by)?'Решение администратора':'Причина отмены')).':</strong> '.nl2br(esc_html($row->cancel_reason)).'</p>';
        if ($row->booking_status==='completed') $out.=Ratings::form($row,true);
        return $out.'</div></details></article>';
    }
}

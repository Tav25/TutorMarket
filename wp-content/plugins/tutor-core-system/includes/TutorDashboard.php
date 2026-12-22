<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class TutorDashboard {
    public static function render(int $user): string {
        if (!Dashboard::allowed($user,'tutor')) return '<p>Нет доступа к кабинету репетитора.</p>';
        $tabs=['overview'=>'Обзор','schedule'=>'Расписание','lessons'=>'Занятия','messages'=>'Сообщения','finance'=>'Финансы','profile'=>'Моя анкета'];
        $tab=isset($_GET['tutor_tab'])&&is_string($_GET['tutor_tab'])?sanitize_key($_GET['tutor_tab']):'overview';
        if (!isset($tabs[$tab])) $tab='overview';
        $body=match($tab){'messages'=>class_exists(Messenger::class)?Messenger::render($user):'<p>Сообщения недоступны.</p>','profile'=>self::profile(),'schedule'=>Schedule::dashboard($user,'slots'),'lessons'=>Schedule::dashboard($user,'lessons'),'finance'=>Wallet::dashboard($user),default=>self::overview($user)};
        return Dashboard::frame($user,'tutor',$tabs,$tab,$body);
    }
    private static function profile(): string {
        return Profiles::editForm().'<section class="tcs-editor-card" aria-labelledby="tcs-account-security"><h3 id="tcs-account-security">Безопасность аккаунта</h3><a class="tcs-inline-button" href="'.esc_url(wp_lostpassword_url()).'">Изменить пароль →</a></section>';
    }
    private static function date(string $value): string {
        return Calendar::time($value);
    }
    private static function link(string $tab): string {return esc_url(add_query_arg('tutor_tab',$tab,home_url('/dashboard/')));}
    private static function overview(int $user): string {
        global $wpdb;
        $b=Database::table('bookings');$s=Database::table('slots');$now=Database::now();
        $waiting=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE tutor_id=%d AND booking_status='scheduled' AND end_at<=%s AND tutor_confirmed_at IS NULL",$user,$now));
        $completed=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE tutor_id=%d AND booking_status='completed'",$user));
        $summary=Dashboard::summary($user,'tutor');
        $held=$summary['held'];$income=$summary['available'];
        $free=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $s WHERE tutor_id=%d AND status='free' AND start_at>%s",$user,$now));
        $balance=$summary['available'];
        $next=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE tutor_id=%d AND booking_status='scheduled' AND end_at>%s ORDER BY start_at LIMIT 1",$user,$now));
        $ratings=Ratings::summaries([$user]);$rating=$ratings[$user]??null;
        $data=Profiles::values($user);
        $out='<div class="tcs-overview-heading"><p class="tcs-kicker">Ваш учебный день</p><h2>Всё важное — под рукой</h2><p>Ближайшая встреча, состояние анкеты и результаты занятий.</p></div><div class="tcs-stats">';
        foreach ([
            ['Проведено занятий',(string)$completed,'За всё время'],
            ['Доступно к выводу, BYN',(string)($income??'0.00'),'Свободные начисления после возвратов и выводов'],
            ['Ожидает за занятия, BYN',(string)($held??'0.00'),'Из них спорные: '.$summary['disputed'].' BYN'],
            ['Ваш рейтинг',$rating?number_format($rating['average'],1,',','').' / 5':'—',$rating?'Оценок: '.$rating['votes']:'Пока нет оценок']
        ] as [$label,$value,$hint]) $out.='<article class="tcs-stat"><p>'.esc_html($label).'</p><strong>'.esc_html($value).'</strong><small>'.esc_html($hint).'</small></article>';
        $out.='</div>';
        if ($waiting) $out.='<div class="tcs-notice"><strong>Ожидают вашего подтверждения: '.$waiting.'</strong><p>После окончания занятия подтвердите его проведение. После вашего подтверждения и согласия ученика, либо через 24 часа без спора, резерв переводится в заработок.</p><a href="'.esc_url(Dashboard::link('tutor','lessons',['lesson_filter'=>'waiting'])).'">Открыть занятия →</a></div>';
        $out.='<div class="tcs-overview-grid"><section class="tcs-editor-card"><div class="tcs-card-heading"><h3>Ближайшее занятие</h3><span class="tcs-status" data-local-zone>Время UTC</span></div>';
        if ($next && (int)$next->tutor_id===$user && $next->booking_status==='scheduled') {
            $student=get_userdata((int)$next->student_id);
            $out.='<p class="tcs-next-date">'.self::date($next->start_at).' — '.self::date($next->end_at).'</p><p>Ученик: '.esc_html($student?$student->display_name:'Аккаунт удалён').'</p><p>'.esc_html(Wallet::money((int)$next->price_cents)).' BYN · '.($next->start_at<=$now?'Занятие уже началось':'Запланировано').'</p>';
            foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
                $link=(string)(Profiles::values($user,false)['links'][$key]??'');
                if ($link!=='' && Profiles::validMeeting($key,$link)) $out.='<p><a href="'.esc_url($link).'" target="_blank" rel="noopener noreferrer">Открыть '.esc_html($label).' →</a></p>';
            }
            $out.='<a class="tcs-inline-button" href="'.self::link('lessons').'">Все занятия →</a>';
        } else $out.='<p>Записей на предстоящие занятия пока нет.</p><p class="tcs-help">Свободных часов в расписании: '.$free.'. После одобрения анкеты ученики смогут выбрать доступное время.</p><a class="tcs-inline-button" href="'.self::link('schedule').'">Открыть расписание →</a>';
        $out.='</section><section class="tcs-editor-card"><div class="tcs-card-heading"><h3>Моя анкета</h3></div><p><span class="tcs-status">'.esc_html(Profiles::state($user)).'</span></p>';
        $checks=['Имя для анкеты'=>$data['title']!=='','Формат занятий'=>$data['description']!=='','Языки и стоимость'=>(bool)$data['subjects']&&$data['rate']!=='','Уровни для каждого языка'=>LanguageProfiles::complete($data),'Цели обучения'=>(bool)$data['goals']];
        $out.='<ul class="tcs-profile-checklist">';
        foreach($checks as $label=>$done) $out.='<li><span aria-hidden="true">'.($done?'✓':'○').'</span>'.esc_html($label).'</li>';
        $out.='</ul><a class="tcs-inline-button" href="'.self::link('profile').'">Редактировать анкету →</a></section></div><section class="tcs-editor-card tcs-overview-finance"><div><h3>Доступный заработок</h3><p>Начисления за проведённые занятия и история операций.</p></div><strong>'.esc_html($balance??'0.00').' BYN</strong><a href="'.self::link('finance').'">Перейти к финансам →</a></section>';
        return $out;
    }
}

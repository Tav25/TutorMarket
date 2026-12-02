<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class TutorDashboard {
    public static function render(int $user): string {
        if ($user!==get_current_user_id() || !Auth::role($user,'tutor')) return '<p>Нет доступа к кабинету репетитора.</p>';
        $tabs=['overview'=>'Обзор','schedule'=>'Расписание','lessons'=>'Занятия','finance'=>'Финансы','profile'=>'Моя анкета'];
        $tab=isset($_GET['tutor_tab']) && is_string($_GET['tutor_tab'])?sanitize_key($_GET['tutor_tab']):'overview';
        if (!isset($tabs[$tab])) $tab='overview';
        $data=Profiles::values($user);$photo=$data['photo_id']?wp_get_attachment_image($data['photo_id'],'thumbnail',false,['alt'=>'','class'=>'tcs-cabinet-avatar']):'';
        $name=$data['title']?:wp_get_current_user()->display_name;
        $initial=preg_match('/[\\p{L}\\p{N}]/u',$name,$letter)?mb_strtoupper($letter[0],'UTF-8'):'Р';
        $out='<style>'.file_get_contents(dirname(__DIR__).'/assets/tutor-dashboard.css').'</style><div class="tcs-tutor-shell"><aside class="tcs-tutor-sidebar">'
            .'<a class="tcs-workspace-brand" href="'.esc_url(home_url('/dashboard/')).'">'.self::icon('brand').'<span>TutorMarket</span></a>'
            .'<div class="tcs-tutor-identity">'.($photo?:'<span class="tcs-cabinet-initial" aria-hidden="true">'.esc_html($initial).'</span>').'<div><strong>'.esc_html($name).'</strong><small>Кабинет репетитора</small></div></div><nav aria-label="Разделы кабинета репетитора">';
        foreach($tabs as $key=>$label) $out.='<a href="'.esc_url(add_query_arg('tutor_tab',$key,home_url('/dashboard/'))).'" '.($key===$tab?'aria-current="page"':'').'>'.self::icon($key).'<span>'.esc_html($label).'</span></a>';
        $out.='</nav><div class="tcs-sidebar-bottom"><a href="'.esc_url(home_url('/')).'">'.self::icon('site').'<span>На сайт</span></a><a href="'.esc_url(home_url('/tutors/')).'">'.self::icon('catalog').'<span>Каталог репетиторов</span></a><a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">'.self::icon('logout').'<span>Выйти</span></a><small>TutorMarket '.esc_html(VERSION).'</small></div></aside><div class="tcs-tutor-content" id="tcs-workspace-content"><header class="tcs-workspace-top"><h1>'.esc_html($tabs[$tab]).'</h1><span>Минск · UTC+3</span></header>';
        $out.=match($tab) {'profile'=>Profiles::editForm(),'schedule'=>Schedule::dashboard($user,'slots'),'lessons'=>Schedule::dashboard($user,'lessons'),'finance'=>Wallet::dashboard($user),default=>self::overview($user)};
        return $out.'</div></div>';
    }
    private static function icon(string $name): string {
        $paths=[
            'brand'=>'<path d="M3 5c4-1.5 7-.8 9 1.2C14 4.2 17 3.5 21 5v14c-4-1.5-7-.8-9 1-2-1.8-5-2.5-9-1zM12 6v14"/>',
            'overview'=>'<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
            'schedule'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h2m4 0h2m-8 3h2"/>',
            'lessons'=>'<path d="M4 19V5a2 2 0 0 1 2-2h14v18H6a2 2 0 1 1 0-4h14M8 7h8m-8 4h6"/>',
            'finance'=>'<path d="M20 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h13a2 2 0 0 0 2-2v-3M3 7h17a1 1 0 0 1 1 1v8h-6a4 4 0 0 1 0-8zM15 12h1"/>',
            'profile'=>'<rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="9" r="2.5"/><path d="M7 17a5 5 0 0 1 10 0"/>',
            'site'=>'<path d="M13 5h6v6M19 5l-9 9M19 13v6H5V5h6"/>',
            'catalog'=>'<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/>',
            'logout'=>'<path d="M10 17l5-5-5-5M15 12H3M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/>',
        ];
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.($paths[$name]??'').'</svg>';
    }
    private static function date(string $value): string {
        return esc_html((new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Minsk'))->format('d.m.Y H:i'));
    }
    private static function link(string $tab): string {return esc_url(add_query_arg('tutor_tab',$tab,home_url('/dashboard/')));}
    private static function overview(int $user): string {
        global $wpdb;
        $b=Database::table('bookings');$j=Database::table('wallet_transactions');$w=Database::table('wallets');$s=Database::table('slots');$now=Database::now();
        $waiting=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE tutor_id=%d AND booking_status='scheduled' AND end_at<=%s AND tutor_confirmed_at IS NULL",$user,$now));
        $completed=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE tutor_id=%d AND booking_status='completed'",$user));
        $held=$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(total_price_byn),0) FROM $b WHERE tutor_id=%d AND payment_status='held'",$user));
        $income=$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(delta_byn),0) FROM $j WHERE user_id=%d AND entry_type='release'",$user));
        $free=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $s WHERE tutor_id=%d AND status='free' AND start_at>%s",$user,$now));
        $balance=$wpdb->get_var($wpdb->prepare("SELECT balance_byn FROM $w WHERE user_id=%d",$user));
        $next=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE tutor_id=%d AND booking_status='scheduled' AND end_at>%s ORDER BY start_at LIMIT 1",$user,$now));
        $ratings=Ratings::summaries([$user]);$rating=$ratings[$user]??null;
        $data=Profiles::values($user);
        $out='<div class="tcs-overview-heading"><p class="tcs-kicker">Ваш учебный день</p><h2>Всё важное — под рукой</h2><p>Ближайшая встреча, состояние анкеты и результаты занятий.</p></div><div class="tcs-stats">';
        foreach ([
            ['Проведено занятий',(string)$completed,'За всё время'],
            ['Начислено, BYN',(string)($income??'0.00'),'Демонстрационные средства'],
            ['Ожидает за занятия, BYN',(string)($held??'0.00'),'В том числе спорные занятия'],
            ['Ваш рейтинг',$rating?number_format($rating['average'],1,',','').' / 5':'—',$rating?'Оценок: '.$rating['votes']:'Пока нет оценок']
        ] as [$label,$value,$hint]) $out.='<article class="tcs-stat"><p>'.esc_html($label).'</p><strong>'.esc_html($value).'</strong><small>'.esc_html($hint).'</small></article>';
        $out.='</div>';
        if ($waiting) $out.='<div class="tcs-notice"><strong>Ожидают вашего подтверждения: '.$waiting.'</strong><p>После окончания занятия подтвердите его проведение. Начисление выполняется после подтверждений обеих сторон.</p><a href="'.self::link('lessons').'">Открыть занятия →</a></div>';
        $out.='<div class="tcs-overview-grid"><section class="tcs-editor-card"><div class="tcs-card-heading"><h3>Ближайшее занятие</h3><span class="tcs-status">Минск · UTC+3</span></div>';
        if ($next) {
            $student=get_userdata((int)$next->student_id);
            $out.='<p class="tcs-next-date">'.self::date($next->start_at).' — '.self::date($next->end_at).'</p><p>Ученик: '.esc_html($student?$student->display_name:'Аккаунт удалён').'</p><p>'.esc_html($next->total_price_byn).' BYN · '.($next->start_at<=$now?'Занятие уже началось':'Запланировано').'</p>';
            foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
                $link=(string)(Profiles::values($user,false)['links'][$key]??'');
                if ($link!=='' && Profiles::validMeeting($key,$link)) $out.='<p><a href="'.esc_url($link).'" target="_blank" rel="noopener noreferrer">Открыть '.esc_html($label).' ↗</a></p>';
            }
            $out.='<a class="tcs-inline-button" href="'.self::link('lessons').'">Все занятия →</a>';
        } else $out.='<p>Записей на предстоящие занятия пока нет.</p><p class="tcs-help">Свободных часов в расписании: '.$free.'. После одобрения анкеты ученики смогут выбрать доступное время.</p><a class="tcs-inline-button" href="'.self::link('schedule').'">Открыть расписание →</a>';
        $out.='</section><section class="tcs-editor-card"><div class="tcs-card-heading"><h3>Моя анкета</h3></div><p><span class="tcs-status">'.esc_html(Profiles::state($user)).'</span></p>';
        $checks=['Имя для анкеты'=>$data['title']!=='','Описание занятий'=>$data['description']!=='','Предметы и стоимость'=>(bool)$data['subjects']&&$data['rate']!=='','Фотография — необязательно'=>(bool)$data['photo_id']];
        $out.='<ul class="tcs-profile-checklist">';
        foreach($checks as $label=>$done) $out.='<li><span aria-hidden="true">'.($done?'✓':'○').'</span>'.esc_html($label).'</li>';
        $out.='</ul><a class="tcs-inline-button" href="'.self::link('profile').'">Редактировать анкету →</a></section></div><section class="tcs-editor-card tcs-overview-finance"><div><h3>Доступный демобаланс</h3><p>Начисления за проведённые занятия и история операций.</p></div><strong>'.esc_html($balance??'0.00').' BYN</strong><a href="'.self::link('finance').'">Перейти к финансам →</a></section>';
        return $out;
    }
}

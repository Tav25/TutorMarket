<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class StudentDashboard {
    public static function render(int $user): string {
        if (!Dashboard::allowed($user,'student')) return '<p>Нет доступа к кабинету ученика.</p>';
        $tabs=['overview'=>'Обзор','lessons'=>'Мои занятия','packages'=>'Абонементы','messages'=>'Сообщения','finance'=>'Кошелёк','profile'=>'Мой профиль'];
        $tab=isset($_GET['student_tab'])&&is_string($_GET['student_tab'])?sanitize_key($_GET['student_tab']):'overview';
        if (!isset($tabs[$tab])) $tab='overview';
        $body=match($tab){'messages'=>class_exists(Messenger::class)?Messenger::render($user):'<p>Сообщения недоступны.</p>','lessons'=>Schedule::dashboard($user,'lessons'),'packages'=>self::packages($user),'finance'=>Wallet::dashboard($user),'profile'=>self::profile($user),default=>self::overview($user)};
        return Dashboard::frame($user,'student',$tabs,$tab,$body);
    }
    private static function overview(int $user): string {
        global $wpdb;$b=Database::table('bookings');$now=Database::now();$summary=Dashboard::summary($user,'student');
        $completed=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE student_id=%d AND booking_status='completed'",$user));
        $waiting=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE student_id=%d AND booking_status='scheduled' AND end_at<=%s AND student_confirmed_at IS NULL",$user,$now));
        $next=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE student_id=%d AND booking_status='scheduled' AND end_at>%s ORDER BY start_at ASC LIMIT 1",$user,$now));
        $out='<div class="tcs-overview-heading"><p class="tcs-kicker">Ваше обучение</p><h2>Следующий шаг к свободной речи</h2><p>Ближайшее занятие, средства на обучение и ваши результаты.</p></div>';
        $out.=Dashboard::stats([
            ['Свободно, BYN',$summary['available'],'Доступно для записи на занятия'],
            ['В абонементах, BYN',$summary['packages'],'Неиспользованный оплаченный остаток'],
            ['В резерве, BYN',$summary['held'],'В том числе спорные: '.$summary['disputed'].' BYN'],
            ['Пройдено занятий',(string)$completed,'Подтверждённые завершённые уроки'],
        ]);
        if ($waiting) $out.='<div class="tcs-notice"><strong>Ждут вашего подтверждения: '.$waiting.'</strong><p>Проверьте прошедшие занятия, подтвердите проведение или сообщите о споре.</p><a href="'.esc_url(Dashboard::link('student','lessons',['lesson_filter'=>'waiting'])).'">Открыть занятия →</a></div>';
        $out.='<div class="tcs-overview-grid"><section class="tcs-editor-card"><h3>Ближайшее занятие</h3>';
        if ($next && (int)$next->student_id===$user && $next->booking_status==='scheduled') {
            $tutor=get_userdata((int)$next->tutor_id);
            $out.='<p class="tcs-next-date">'.Dashboard::date($next->start_at).' — '.Dashboard::date($next->end_at).'</p><p>Преподаватель: '.esc_html($tutor?$tutor->display_name:'Аккаунт удалён').'</p><p>'.esc_html(Wallet::money((int)$next->price_cents)).' BYN · '.($next->start_at<=$now?'Занятие началось':'Запланировано').'</p><div class="mv-meetings">'.Dashboard::contacts((int)$next->tutor_id).'</div><a class="tcs-inline-button" href="'.esc_url(Dashboard::link('student','lessons',['lesson_filter'=>'upcoming'])).'">Все ближайшие занятия →</a>';
        } else $out.='<p>Ближайших занятий пока нет.</p><p class="tcs-help">Выберите язык, преподавателя и свободное время.</p><a class="tcs-inline-button" href="'.esc_url(home_url('/tutors/')).'">Выбрать преподавателя →</a>';
        $out.='</section><section class="tcs-editor-card"><h3>Учитесь в своём темпе</h3><p>Разговорная практика, подготовка к экзамену или язык для путешествий — найдите подходящего преподавателя.</p><div class="mv-dashboard-actions"><a href="'.esc_url(home_url('/tutors/')).'">Каталог преподавателей →</a><a href="'.esc_url(Dashboard::link('student','finance')).'">Пополнить кошелёк →</a><a href="'.esc_url(Dashboard::link('student','packages')).'">Мои абонементы →</a></div></section></div>';
        return $out;
    }
    private static function packages(int $user): string {
        global $wpdb;$p=Database::table('packages');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $p WHERE student_id=%d ORDER BY created_at DESC,id DESC",$user));
        $out='<section><h2>Мои абонементы</h2><p>Оплаченные уроки привязаны к выбранному преподавателю. Их остаток учитывается отдельно от свободных средств и резерва занятий.</p>';
        if (!$rows) return $out.'<div class="mv-dashboard-empty"><h3>Абонементов пока нет</h3><p>Начните с выбора преподавателя и знакомства с его анкетой.</p><a class="tcs-inline-button" href="'.esc_url(home_url('/tutors/')).'">Найти преподавателя →</a></div></section>';
        foreach ($rows as $row) {
            if ((int)$row->student_id!==$user) continue;
            $tutor=get_userdata((int)$row->tutor_id);
            $out.='<article class="mv-package-card"><h3>'.esc_html($tutor?$tutor->display_name:'Аккаунт удалён').'</h3><p>Осталось уроков: <strong>'.(int)$row->remaining_units.' из '.(int)$row->quantity.'</strong></p><p>Оплаченный остаток: <strong>'.esc_html(Wallet::money((int)$row->remaining_units*(int)$row->unit_cents)).' BYN</strong></p><span class="tcs-status">'.((int)$row->remaining_units>0?'Есть неиспользованные уроки':'Нет неиспользованных уроков').'</span>'.($row->status==='open'?Packages::form('close','<input type="hidden" name="package" value="'.(int)$row->id.'"><button>Вернуть неиспользованный остаток в кошелёк</button>'):'<p>Абонемент закрыт.</p>').'</article>';
        }
        return $out.'</section>'.Packages::script();
    }
    private static function profile(int $user): string {
        $account=get_userdata($user);
        return '<section><h2>Мой профиль</h2><dl class="mv-account-details"><dt>Имя</dt><dd>'.esc_html($account->display_name).'</dd><dt>Email</dt><dd>'.esc_html($account->user_email).'</dd><dt>Роль</dt><dd>Ученик</dd></dl><p>Эти данные доступны только вам.</p><a class="tcs-inline-button" href="'.esc_url(wp_lostpassword_url()).'">Изменить пароль →</a></section>';
    }
}

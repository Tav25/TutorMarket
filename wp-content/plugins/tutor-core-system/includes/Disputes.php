<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Disputes {
    public static function hooks(): void {
        add_action('admin_menu',static function() {
            add_submenu_page('tcs-admin','Споры о занятиях','Споры о занятиях','manage_options','tcs-disputes',[self::class,'page']);
        });
        add_action('wp_ajax_tcs_resolve_dispute',[self::class,'handle']);
        add_action('wp_ajax_nopriv_tcs_resolve_dispute',static function() {wp_send_json_error(['message'=>'Требуется вход администратора.'],401);});
    }

    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму решения спора.'],405);
        if (!AdminPanel::allowed() || !check_ajax_referer('tcs_resolve_dispute','nonce',false)) wp_send_json_error(['message'=>'Нет доступа. Войдите администратором и обновите страницу.'],403);
        try {Finance::resolve(absint(Auth::value('booking')),Auth::value('decision'),Auth::value('comment'),Auth::value('reverse')==='1');}
        catch (\Throwable $e) {wp_send_json_error(['message'=>$e instanceof \RuntimeException&&$e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось сохранить решение.'],422);}
        wp_send_json_success(['message'=>'Решение сохранено.']);
    }

    public static function page(): void {
        if (!AdminPanel::allowed()) return;
        global $wpdb;
        $table=Database::table('bookings');
        $rows=$wpdb->get_results("SELECT * FROM $table WHERE booking_status='disputed' ORDER BY start_at");
        echo '<div class="wrap"><h1>Споры о занятиях</h1><p>До решения средства остаются в резерве. Каждое решение требует обоснования.</p>';
        if (!$rows) echo '<p>Открытых споров нет.</p>';
        foreach ($rows as $row) {
            $student=get_userdata((int)$row->student_id); $tutor=get_userdata((int)$row->tutor_id);
            $time=Calendar::time($row->start_at);
            echo '<section style="background:white;padding:16px;margin:16px 0"><h2>Занятие №'.(int)$row->id.'</h2><p>'.$time.'</p><p>Ученик: '.esc_html($student?$student->display_name:'Аккаунт удалён')
                .' · Репетитор: '.esc_html($tutor?$tutor->display_name:'Аккаунт удалён').'</p><p>Стоимость: '.esc_html(Wallet::money((int)$row->price_cents)).' BYN</p><p>Причина: '.esc_html($row->cancel_reason).'</p>'
                .'<form class="tcs-dispute" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
                .'<input type="hidden" name="action" value="tcs_resolve_dispute"><input type="hidden" name="booking" value="'.(int)$row->id.'">'
                .wp_nonce_field('tcs_resolve_dispute','nonce',false,false).'<p><label>Решение <select name="decision" required><option value="">Выберите решение</option><option value="refund">Вернуть ученику</option><option value="complete">Признать проведённым и начислить репетитору</option></select></label></p>'
                .'<p><label>Обоснование <textarea name="comment" required maxlength="1000" rows="3" cols="60"></textarea></label></p><button class="button button-primary">Сохранить решение</button><p role="status" aria-live="polite"></p></form></section>';
        }
        $recent=$wpdb->get_results("SELECT * FROM $table WHERE resolved_by IS NOT NULL ORDER BY resolved_at DESC LIMIT 20");
        echo '<h2>Последние решения</h2>';
        if (!$recent) echo '<p>Решений пока нет.</p>';
        foreach ($recent as $row) {
            $admin=get_userdata((int)$row->resolved_by);
            echo '<p><strong>№'.(int)$row->id.' — '.esc_html($row->booking_status==='cancelled'?'Возврат ученику':'Начисление репетитору').'</strong> · '.esc_html($admin?$admin->display_name:'Администратор').'</p><p>'.nl2br(esc_html((string)$row->cancel_reason)).'</p>';
        }
        echo self::corrections();
        echo '</div>'.Calendar::script();
        echo <<<'HTML'
<script>
document.querySelectorAll('form.tcs-dispute').forEach(form=>{
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        const button=form.querySelector('button'),status=form.querySelector('[role="status"]');
        if(button.disabled) return;
        button.disabled=true; status.textContent='Сохраняем решение…';
        try {
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
            const result=await response.json();
            if(!result||typeof result.success!=='boolean') throw new Error();
            status.textContent=result.data.message;
            if(result.success) window.location.reload();
        } catch {status.textContent='Не удалось получить ответ сервера. Повторите попытку: операция не задвоится.';}
        finally {button.disabled=false;}
    });
});
</script>
HTML;
    }
    public static function corrections(): string {
        if (!AdminPanel::allowed()) return '';
        global $wpdb;$b=Database::table('bookings');$rows=$wpdb->get_results("SELECT * FROM $b WHERE booking_status='completed' AND payment_status='released' ORDER BY completed_at DESC LIMIT 20");
        $out='<section><h2>Исправление ошибочного начисления</h2><p>Полный обратный перевод из заработка преподавателя. При недостатке средств операция не выполняется.</p>';
        foreach ($rows as $row) $out.='<form class="tcs-dispute" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_resolve_dispute"><input type="hidden" name="booking" value="'.(int)$row->id.'"><input type="hidden" name="decision" value="refund"><input type="hidden" name="reverse" value="1">'.wp_nonce_field('tcs_resolve_dispute','nonce',false,false).'<p>Занятие №'.(int)$row->id.' · '.esc_html(Wallet::money((int)$row->price_cents)).' BYN</p><label>Причина исправления<textarea name="comment" required maxlength="1000"></textarea></label><button>Вернуть начисление ученику</button><p role="status" aria-live="polite"></p></form>';
        $audit=Finance::reconcile();$out.='<p>Сверка средств: '.($audit['ok']?'сошлась':'обнаружено расхождение').'. Пополнения: '.Wallet::money($audit['topups']).' BYN. Выводы: '.Wallet::money($audit['withdrawals']??0).' BYN.</p>';
        $note=get_option('marlevox_byn_migration_note');if ($note) $out.='<p>'.esc_html($note).'</p>';
        return $out.'</section>';
    }

}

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
        if (!current_user_can('manage_options') || !check_ajax_referer('tcs_resolve_dispute','nonce',false)) wp_send_json_error(['message'=>'Нет доступа. Войдите администратором и обновите страницу.'],403);
        global $wpdb;
        $table=Database::table('bookings'); $slots=Database::table('slots');
        $locks=[];
        try {
            $id=absint(Auth::value('booking'));
            $decision=Auth::value('decision');
            $comment=sanitize_textarea_field(Auth::value('comment'));
            if (!in_array($decision,['refund','complete'],true)) throw new \RuntimeException('Выберите решение спора.');
            if ($comment==='' || preg_match_all('/./us',$comment)>1000) throw new \RuntimeException('Укажите обоснование решения (до 1000 символов).');
            $booking=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d",$id));
            if (!$booking) throw new \RuntimeException('Занятие не найдено.');
            foreach (['tutor:'.$booking->tutor_id,'student:'.$booking->student_id] as $key) {
                $lock='tcs_schedule_'.md5($wpdb->prefix.'|'.$key);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) throw new \RuntimeException('Занятие сейчас обновляется. Повторите попытку.');
                $locks[]=$lock;
            }
            Database::transaction(static function() use ($wpdb,$table,$slots,$id,$decision,$comment) {
                $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d FOR UPDATE",$id));
                if (!$row) throw new \RuntimeException('Занятие не найдено.');
                $target=$decision==='refund'?'cancelled':'completed';
                if ($row->resolved_by && $row->resolved_at && $row->booking_status===$target) return;
                if ($row->booking_status!=='disputed') throw new \RuntimeException('Спор уже решён или отсутствует. Обновите страницу.');
                if (!in_array($row->payment_status,['held','unpaid'],true) || $row->package_id) throw new \RuntimeException('Не удалось определить источник оплаты занятия.');
                if ($decision==='complete' && $row->end_at>Database::now()) throw new \RuntimeException('Признать занятие проведённым можно после его окончания.');
                Wallet::settle($row,$decision==='refund');
                $payment=$row->payment_status==='held'?($decision==='refund'?'refunded':'released'):'unpaid';
                $reason=(string)$row->cancel_reason."\nРешение администратора: ".$comment;
                $now=Database::now();
                Database::query($wpdb->prepare("UPDATE $table SET booking_status=%s,payment_status=%s,cancel_reason=%s,resolved_by=%d,resolved_at=%s,updated_at=%s WHERE id=%d",
                    $target,$payment,$reason,get_current_user_id(),$now,$now,$id));
                if ($decision==='refund') Database::query($wpdb->prepare("UPDATE $slots SET status='free',booking_id=NULL WHERE booking_id=%d",$id));
            });
        } catch (\Throwable $e) {
            $failed=true;
            $message=$e instanceof \RuntimeException && $e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось сохранить решение. Повторите попытку.';
        } finally {
            foreach (array_reverse($locks) as $lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
        if (!empty($failed)) wp_send_json_error(['message'=>$message],422);
        wp_send_json_success(['message'=>'Решение сохранено.']);
    }

    public static function page(): void {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        $table=Database::table('bookings');
        $rows=$wpdb->get_results("SELECT * FROM $table WHERE booking_status='disputed' ORDER BY start_at");
        echo '<div class="wrap"><h1>Споры о занятиях</h1><p>До решения средства остаются в резерве. Каждое решение требует обоснования.</p>';
        if (!$rows) echo '<p>Открытых споров нет.</p>';
        foreach ($rows as $row) {
            $student=get_userdata((int)$row->student_id); $tutor=get_userdata((int)$row->tutor_id);
            $time=(new \DateTimeImmutable($row->start_at,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Minsk'))->format('d.m.Y H:i');
            echo '<section style="background:white;padding:16px;margin:16px 0"><h2>Занятие №'.(int)$row->id.'</h2><p>'.esc_html($time).' (Минск)</p><p>Ученик: '.esc_html($student?$student->display_name:'Аккаунт удалён')
                .' · Репетитор: '.esc_html($tutor?$tutor->display_name:'Аккаунт удалён').'</p><p>Стоимость: '.esc_html($row->total_price_byn).' BYN</p><p>Причина: '.esc_html($row->cancel_reason).'</p>'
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
        echo '</div>';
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
}

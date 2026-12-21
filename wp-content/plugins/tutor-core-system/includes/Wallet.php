<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Wallet {
    public static function cents(string $amount): int {
        $amount=str_replace(',','.',trim($amount));
        if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$amount)) throw new \RuntimeException('Укажите сумму с точностью до двух знаков после запятой.');
        [$whole,$fraction]=array_pad(explode('.',$amount,2),2,'');
        return (int)$whole*100+(int)str_pad($fraction,2,'0');
    }

    public static function money(int $cents): string {
        return ($cents<0?'-':'').intdiv(abs($cents),100).'.'.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);
    }

    public static function hooks(): void {
        add_action('wp_ajax_tcs_wallet',[self::class,'topup']);
        add_action('wp_ajax_nopriv_tcs_wallet',static function() {wp_send_json_error(['message'=>'Войдите под аккаунтом ученика.'],401);});
    }

    public static function topup(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму пополнения.'],405);
        if (!check_ajax_referer('tcs_wallet_byn','nonce',false) || !Auth::role(get_current_user_id(),'student')) wp_send_json_error(['message'=>'Войдите под аккаунтом ученика и обновите страницу.'],403);
        try {
            $user=get_current_user_id();
            $amount=self::cents(Auth::value('amount'));
            if ($amount<1 || $amount>3000000) throw new \RuntimeException('Сумма пополнения — от 0,01 до 30 000 BYN.');
            $request=Auth::value('request');
            if (!preg_match('/^[a-f0-9-]{36}$/D',$request)) throw new \RuntimeException('Обновите форму пополнения.');
            Finance::topup($user,$amount,$request);
        } catch (\Throwable $e) {
            wp_send_json_error(['message'=>$e instanceof \RuntimeException && $e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось пополнить демобаланс. Повторите попытку.'],422);
        }
        wp_send_json_success(['message'=>'Демобаланс пополнен.']);
    }

    public static function dashboard(int $user): string {
        $student=Auth::role($user,'student');$role=$student?'student':'tutor';
        if (!Dashboard::allowed($user,$role)) return '<p>Нет доступа к кошельку.</p>';
        global $wpdb;$j=Database::table('wallet_transactions');$summary=Dashboard::summary($user,$role);
        $items=[[$student?'Свободно, BYN':'Заработано, BYN',$summary['available'],$student?'Доступно для новых записей':'Начислено за проведённые занятия']];
        if ($student) $items[]=['В абонементах, BYN',$summary['packages'],'Неиспользованный оплаченный остаток'];
        $items[]=['В резерве, BYN',$summary['held'],'В том числе спорные: '.$summary['disputed'].' BYN'];
        $out='<section><h2>'.($student?'Мой кошелёк':'Заработок и ожидаемые начисления').'</h2><p>Учебные средства. Реальные платежи не выполняются.</p>'.Dashboard::stats($items);
        if ($student) $out.='<form class="tcs-wallet" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_wallet"><input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'">'
            .wp_nonce_field('tcs_wallet_byn','nonce',false,false).'<label>Сумма, BYN <input name="amount" type="number" min="0.01" max="30000" step="0.01" value="300" required></label> <button>Пополнить демобаланс</button><p role="status" aria-live="polite"></p></form>';
        $type=isset($_GET['operation_type'])&&is_string($_GET['operation_type'])?sanitize_key($_GET['operation_type']):'';
        $types=[''=>'Все операции','topup'=>'Пополнения','hold'=>'Резервирование','refund'=>'Возвраты','release'=>'Начисления','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат абонемента','reversal'=>'Исправление начисления'];
        if (!isset($types[$type])) $type='';
        $page=isset($_GET['operation_page'])&&is_scalar($_GET['operation_page'])?max(1,min(100000,absint($_GET['operation_page']))):1;
        $bookings=Database::table('bookings');
        $where=$wpdb->prepare("(user_id=%d OR from_account=%s OR to_account=%s".($student?" OR booking_id IN (SELECT id FROM $bookings WHERE student_id=%d)":'').')',...($student?[$user,'wallet:'.$user,'wallet:'.$user,$user]:[$user,'wallet:'.$user,'wallet:'.$user]));
        if ($type!=='') $where.=$wpdb->prepare(' AND entry_type=%s',$type);
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $j WHERE $where");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $j WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",($page-1)*20));
        $out.='<h3>История операций</h3><form class="mv-operation-filter" method="get" action="'.esc_url(home_url('/dashboard/')).'"><input type="hidden" name="'.$role.'_tab" value="finance"><label>Операция<select name="operation_type">';
        foreach ($types as $value=>$label) $out.='<option value="'.esc_attr($value).'" '.selected($type,$value,false).'>'.esc_html($label).'</option>';
        $out.='</select></label><button>Показать</button></form>';
        if (!$rows) $out.='<p>Операций пока нет.</p>';
        else {
            $out.='<div class="mv-table-scroll" tabindex="0" role="region" aria-label="История операций"><table><thead><tr><th>Дата</th><th>Операция</th><th>Перевод, BYN</th><th>Свободный остаток, BYN</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $date=Calendar::time($row->created_at);
                $label=['topup'=>'Демопополнение','hold'=>'Резерв за занятие','refund'=>'Возврат за занятие','release'=>'Начисление за занятие','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат абонемента','reversal'=>'Обратный перевод'][$row->entry_type]??'Операция';
                if ($row->booking_id) $label.=' №'.(int)$row->booking_id;
                $out.='<tr><td>'.$date.'</td><td>'.esc_html($label).'</td><td>'.esc_html(Wallet::money((int)$row->amount_cents)).'</td><td>'.esc_html($row->balance_after_cents!==null&&((int)$row->user_id===$user)?Wallet::money((int)$row->balance_after_cents):'—').'</td></tr>';
            }
            $out.='</tbody></table></div>';
            $out.='<p class="tcs-help">История показывает переводы между кошельком, абонементом, резервом и заработком. Остаток указан для вашего кошелька, когда операция его изменяла.</p>';
        }
        if ($total>20) $out.='<nav class="mv-dashboard-pagination" aria-label="Страницы операций">'.(string)paginate_links(['base'=>str_replace('999999999','%#%',Dashboard::link($role,'finance',['operation_type'=>$type,'operation_page'=>999999999])),'format'=>'','current'=>$page,'total'=>(int)ceil($total/20)]).'</nav>';
        return $out.'</section>'.self::script();
    }

    private static function script(): string {
        return <<<'HTML'
<script>
document.querySelectorAll('form.tcs-wallet').forEach(form=>{
    if(form.dataset.bound) return;
    form.dataset.bound='1';
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        const button=form.querySelector('button'),status=form.querySelector('[role="status"]');
        if(button.disabled) return;
        button.disabled=true; status.textContent='Пополняем демобаланс…';
        try {
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
            const result=await response.json();
            if(!result||typeof result.success!=='boolean') throw new Error();
            status.textContent=result.data.message;
            if(result.success) window.location.reload();
        } catch {
            status.textContent='Не удалось получить ответ сервера. Повторите попытку: пополнение не задвоится.';
        } finally {button.disabled=false;}
    });
});
</script>
HTML;
    }
}

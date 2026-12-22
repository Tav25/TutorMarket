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
        add_action('wp_ajax_tcs_wallet_withdraw',[self::class,'withdraw']);
        add_action('wp_ajax_nopriv_tcs_wallet_withdraw',static function() {wp_send_json_error(['message'=>'Войдите под аккаунтом преподавателя.'],401);});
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

    public static function withdraw(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму вывода.'],405);
        if (!check_ajax_referer('tcs_wallet_withdraw_byn','nonce',false) || !Auth::role(get_current_user_id(),'tutor')) wp_send_json_error(['message'=>'Войдите под аккаунтом преподавателя и обновите страницу.'],403);
        try {
            $amount=self::cents(Auth::value('amount'));$request=Auth::value('request');
            if (!preg_match('/^[a-f0-9-]{36}$/D',$request)) throw new \RuntimeException('Обновите форму вывода.');
            Finance::withdraw(get_current_user_id(),$amount,$request);
        } catch (\Throwable $e) {
            wp_send_json_error(['message'=>$e instanceof \RuntimeException && $e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось вывести демосредства. Повторите попытку.'],422);
        }
        wp_send_json_success(['message'=>'Учебный вывод выполнен. Реальный платёж не производился.']);
    }

    public static function dashboard(int $user): string {
        $student=Auth::role($user,'student');$role=$student?'student':'tutor';
        if (!Dashboard::allowed($user,$role)) return '<p>Нет доступа к кошельку.</p>';
        global $wpdb;$j=Database::table('wallet_transactions');$summary=Dashboard::summary($user,$role);
        $items=[[$student?'Свободно, BYN':'Доступно к выводу, BYN',$summary['available'],$student?'Доступно для новых записей':'Свободные начисления за вычетом возвратов и выводов']];
        if ($student) $items[]=['В абонементах, BYN',$summary['packages'],'Неиспользованный оплаченный остаток'];
        $items[]=['В резерве, BYN',$summary['held'],'В том числе спорные: '.$summary['disputed'].' BYN'];
        $out='<section><h2>'.($student?'Мой кошелёк':'Заработок и ожидаемые начисления').'</h2><p>Учебные средства. Реальные платежи не выполняются.</p>'.Dashboard::stats($items);
        if ($student) $out.='<form class="tcs-wallet" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_wallet"><input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'">'
            .wp_nonce_field('tcs_wallet_byn','nonce',false,false).'<label>Сумма, BYN <input name="amount" type="number" min="0.01" max="30000" step="0.01" value="300" required></label> <button>Пополнить демобаланс</button><p role="status" aria-live="polite"></p></form>';
        if (!$student) {
            $limit=str_starts_with($summary['available'],'-')?0:min(3000000,self::cents($summary['available']));
            if ($limit>0) $out.='<form class="tcs-wallet" data-wallet-mode="withdraw" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
                .'<input type="hidden" name="action" value="tcs_wallet_withdraw"><input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'">'
                .wp_nonce_field('tcs_wallet_withdraw_byn','nonce',false,false).'<label>Сумма вывода, BYN <input name="amount" type="number" min="0.01" max="'.esc_attr(self::money($limit)).'" step="0.01" placeholder="0.00" required></label> <button>Вывести демосредства</button><p role="status" aria-live="polite"></p></form>';
            else $out.='<p class="tcs-help">Нет свободных средств для вывода.</p>';
        }
        $type=isset($_GET['operation_type'])&&is_string($_GET['operation_type'])?sanitize_key($_GET['operation_type']):'';
        $types=$student?[''=>'Все операции','topup'=>'Пополнения','payment'=>'Оплата и резерв','refund'=>'Возвраты']:[''=>'Все операции','release'=>'Начисления','refund'=>'Возвраты','withdrawal'=>'Вывод средств'];
        if ($student) $type=['hold'=>'payment','package_buy'=>'payment','package_refund'=>'refund','reversal'=>'refund'][$type]??$type;
        elseif ($type==='reversal') $type='refund';
        if (!isset($types[$type])) $type='';
        $page=isset($_GET['operation_page'])&&is_scalar($_GET['operation_page'])?max(1,min(100000,absint($_GET['operation_page']))):1;
        $bookings=Database::table('bookings');
        if ($student) {
            $where=$wpdb->prepare("(user_id=%d OR from_account=%s OR to_account=%s OR booking_id IN (SELECT id FROM $bookings WHERE student_id=%d))",$user,'wallet:'.$user,'wallet:'.$user,$user);
        } else {
            // Include dispute refunds for own lessons, even when funds returned from reserve.
            $where=$wpdb->prepare("(from_account=%s OR to_account=%s OR booking_id IN (SELECT id FROM $bookings WHERE tutor_id=%d)) AND entry_type IN ('release','refund','reversal','withdrawal') AND (entry_type<>'refund' OR booking_id IN (SELECT id FROM $bookings WHERE tutor_id=%d AND resolved_at IS NOT NULL))",'wallet:'.$user,'wallet:'.$user,$user,$user);
        }
        if ($student) {
            // Direct purchases use topup into a package, not into the wallet.
            $where.=" AND entry_type IN ('topup','hold','package_buy','refund','package_refund','reversal')";
            if ($type==='topup') $where.=" AND entry_type='topup' AND LEFT(to_account,8)<>'package:'";
            elseif ($type==='payment') $where.=" AND (entry_type IN ('hold','package_buy') OR (entry_type='topup' AND LEFT(to_account,8)='package:'))";
            elseif ($type==='refund') $where.=" AND entry_type IN ('refund','package_refund','reversal')";
        }
        elseif ($type==='refund') $where.=" AND entry_type IN ('refund','reversal')";
        elseif ($type!=='') $where.=$wpdb->prepare(' AND entry_type=%s',$type);
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $j WHERE $where");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $j WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",($page-1)*20));
        $out.='<h3>История операций</h3>';
        if ($student) {
            $out.='<nav class="mv-lesson-filters mv-wallet-filters" aria-label="Фильтр операций">';
            foreach ($types as $value=>$label) $out.='<a href="'.esc_url(Dashboard::link($role,'finance',['operation_type'=>$value])).'"'.($type===$value?' aria-current="page"':'').'>'.esc_html($label).'</a>';
            $out.='</nav>';
        } else {
            $out.='<form class="mv-operation-filter" method="get" action="'.esc_url(home_url('/dashboard/')).'"><input type="hidden" name="'.$role.'_tab" value="finance"><label>Операция<select name="operation_type">';
            foreach ($types as $value=>$label) $out.='<option value="'.esc_attr($value).'" '.selected($type,$value,false).'>'.esc_html($label).'</option>';
            $out.='</select></label><button>Показать</button></form>';
        }
        if (!$rows) $out.='<p>Операций пока нет.</p>';
        else {
            $out.='<div class="mv-table-scroll" tabindex="0" role="region" aria-label="История операций"><table><thead><tr><th>Дата</th><th>Операция</th><th>Перевод, BYN</th><th>Свободный остаток, BYN</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $date=Calendar::time($row->created_at);
                $label=['topup'=>'Демопополнение','hold'=>'Резерв за занятие','refund'=>'Возврат за занятие','release'=>'Начисление за занятие','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат абонемента','reversal'=>'Отмена начисления','withdrawal'=>'Вывод средств'][$row->entry_type]??'Операция';
                if ($student && $row->entry_type==='topup' && str_starts_with((string)($row->to_account??''),'package:')) $label='Покупка абонемента';
                if ($student && $row->entry_type==='reversal') $label='Возврат за занятие';
                if ($row->booking_id) $label.=' №'.(int)$row->booking_id;
                $out.='<tr><td>'.$date.'</td><td>'.esc_html($label).'</td><td>'.esc_html(Wallet::money($row->entry_type==='withdrawal'?-(int)$row->amount_cents:(int)$row->amount_cents)).'</td><td>'.esc_html($row->balance_after_cents!==null&&((int)$row->user_id===$user)?Wallet::money((int)$row->balance_after_cents):'—').'</td></tr>';
            }
            $out.='</tbody></table></div>';
            $out.='<p class="tcs-help">'.($student?'История показывает пополнения, оплату, резервирование и возвраты.':'История содержит начисления, возвраты по спорам, отмены начислений и учебные выводы. Возврат из резерва не списывает свободный баланс преподавателя.').' Остаток указан для вашего кошелька, когда операция его изменяла.</p>';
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
        const withdraw=form.dataset.walletMode==='withdraw';
        button.disabled=true; status.textContent=withdraw?'Выполняем учебный вывод…':'Пополняем демобаланс…';
        try {
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
            const result=await response.json();
            if(!result||typeof result.success!=='boolean') throw new Error();
            status.textContent=result.data.message;
            if(result.success) window.location.reload();
        } catch {
            status.textContent='Не удалось получить ответ сервера. Повторите попытку с той же суммой: операция не задвоится.';
        } finally {button.disabled=false;}
    });
});
</script>
HTML;
    }
}

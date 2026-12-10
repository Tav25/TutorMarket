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

    // Caller owns the transaction. Wallet row locking serializes all changes for a user.
    public static function entry(int $user,int $delta,string $key,string $type,int $booking,string $hash,string $reason): void {
        global $wpdb;
        if ($delta===0) throw new \RuntimeException('Сумма операции должна быть больше нуля.');
        Database::ensureWallet($user);
        $w=Database::table('wallets'); $j=Database::table('wallet_transactions');
        $balance=$wpdb->get_var($wpdb->prepare("SELECT balance_byn FROM $w WHERE user_id=%d FOR UPDATE",$user));
        if ($balance===null) throw new \RuntimeException('Кошелёк временно недоступен.');
        $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM $j WHERE operation_key=%s",$key));
        if ($old) {
            if ((int)$old->user_id!==$user || self::cents((string)ltrim($old->delta_byn,'-'))!==abs($delta)
                || (($old->delta_byn[0]??'')==='-')!==($delta<0) || !hash_equals((string)$old->request_hash,$hash)) {
                throw new \RuntimeException('Этот запрос уже использован для другой операции. Обновите страницу.');
            }
            return;
        }
        $after=self::cents((string)$balance)+$delta;
        if ($after<0) throw new \RuntimeException('Недостаточно средств. Пополните демобаланс в личном кабинете.');
        if ($after>100000000) throw new \RuntimeException('Демобаланс не может превышать 1 000 000 BYN.');
        $now=Database::now();
        if (Database::query($wpdb->prepare("UPDATE $w SET balance_byn=%s,updated_at=%s WHERE user_id=%d",self::money($after),$now,$user))!==1) throw new \RuntimeException('Database operation failed');
        $bookingSql=$booking>0?(string)$booking:'NULL';
        Database::query($wpdb->prepare("INSERT INTO $j (operation_key,entry_type,user_id,booking_id,delta_byn,balance_after_byn,actor_id,request_hash,reason,created_at) VALUES (%s,%s,%d,$bookingSql,%s,%s,%d,%s,%s,%s)",
            $key,$type,$user,self::money($delta),self::money($after),get_current_user_id(),$hash,$reason,$now));
    }

    public static function hold(int $student,int $booking,string $price): void {
        self::entry($student,-self::cents($price),'hold:'.$booking,'hold',$booking,hash('sha256','hold|'.$booking.'|'.$price),'Резервирование оплаты занятия');
    }

    public static function settle(object $booking,bool $refund): void {
        if ($booking->payment_status==='unpaid') return; // Earlier demo lessons were never charged.
        if ($booking->payment_status!=='held' || $booking->package_id) throw new \RuntimeException('Не удалось определить источник оплаты занятия.');
        $id=(int)$booking->id;
        self::entry((int)($refund?$booking->student_id:$booking->tutor_id),self::cents((string)$booking->total_price_byn),
            ($refund?'refund:':'release:').$id,$refund?'refund':'release',$id,
            hash('sha256',($refund?'refund|':'release|').$id.'|'.$booking->total_price_byn),
            $refund?'Возврат за отменённое занятие':'Оплата проведённого занятия');
    }

    public static function hooks(): void {
        add_action('wp_ajax_tcs_wallet',[self::class,'topup']);
        add_action('wp_ajax_nopriv_tcs_wallet',static function() {wp_send_json_error(['message'=>'Войдите под аккаунтом ученика.'],401);});
    }

    public static function topup(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму пополнения.'],405);
        if (!check_ajax_referer('tcs_wallet','nonce',false) || !Auth::role(get_current_user_id(),'student')) wp_send_json_error(['message'=>'Войдите под аккаунтом ученика и обновите страницу.'],403);
        try {
            $user=get_current_user_id();
            $amount=self::cents(Auth::value('amount'));
            if ($amount<1 || $amount>1000000) throw new \RuntimeException('Сумма пополнения — от 0,01 до 10 000 BYN.');
            $request=Auth::value('request');
            if (!preg_match('/^[a-f0-9-]{36}$/D',$request)) throw new \RuntimeException('Обновите форму пополнения.');
            Database::transaction(static function() use ($user,$amount,$request) {
                self::entry($user,$amount,'topup:'.$user.':'.$request,'topup',0,hash('sha256',$user.'|'.$amount),'Учебное пополнение, без реального платежа');
            });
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
            .wp_nonce_field('tcs_wallet','nonce',false,false).'<label>Сумма, BYN <input name="amount" type="number" min="0.01" max="10000" step="0.01" value="100" required></label> <button>Пополнить демобаланс</button><p role="status" aria-live="polite"></p></form>';
        $type=isset($_GET['operation_type'])&&is_string($_GET['operation_type'])?sanitize_key($_GET['operation_type']):'';
        $types=[''=>'Все операции','topup'=>'Пополнения','hold'=>'Резервирование','refund'=>'Возвраты','release'=>'Начисления'];
        if (!isset($types[$type])) $type='';
        $page=isset($_GET['operation_page'])&&is_scalar($_GET['operation_page'])?max(1,min(100000,absint($_GET['operation_page']))):1;
        $where=$wpdb->prepare('user_id=%d',$user);
        if ($type!=='') $where.=$wpdb->prepare(' AND entry_type=%s',$type);
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $j WHERE $where");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $j WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",($page-1)*20));
        $out.='<h3>История операций</h3><form class="mv-operation-filter" method="get" action="'.esc_url(home_url('/dashboard/')).'"><input type="hidden" name="'.$role.'_tab" value="finance"><label>Операция<select name="operation_type">';
        foreach ($types as $value=>$label) $out.='<option value="'.esc_attr($value).'" '.selected($type,$value,false).'>'.esc_html($label).'</option>';
        $out.='</select></label><button>Показать</button></form>';
        if (!$rows) $out.='<p>Операций пока нет.</p>';
        else {
            $out.='<div class="mv-table-scroll" tabindex="0" role="region" aria-label="История операций"><table><thead><tr><th>Дата (Минск)</th><th>Операция</th><th>Сумма, BYN</th><th>Остаток, BYN</th></tr></thead><tbody>';
            foreach ($rows as $row) {
                $date=(new \DateTimeImmutable($row->created_at,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Minsk'))->format('d.m.Y H:i');
                $label=['topup'=>'Демопополнение','hold'=>'Резерв за занятие','refund'=>'Возврат за занятие','release'=>'Начисление за занятие'][$row->entry_type]??'Операция';
                if ($row->booking_id) $label.=' №'.(int)$row->booking_id;
                $out.='<tr><td>'.esc_html($date).'</td><td>'.esc_html($label).'</td><td>'.esc_html($row->delta_byn).'</td><td>'.esc_html($row->balance_after_byn).'</td></tr>';
            }
            $out.='</tbody></table></div>';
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

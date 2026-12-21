<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Packages {
    public static function hooks(): void {add_action('wp_ajax_mv_package',[self::class,'handle']);}
    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !Auth::role(get_current_user_id(),'student') || !check_ajax_referer('mv_package_byn','nonce',false)) wp_send_json_error(['message'=>'Войдите учеником и обновите форму.'],403);
        try {
            $user=get_current_user_id();$op=Auth::value('op');
            $result=match($op){'buy'=>Finance::buy($user,absint(Auth::value('tutor')),absint(Auth::value('quantity')),Auth::value('source'),Auth::value('request'),Auth::value('quote_total')===''?null:(int)Auth::value('quote_total')),'close'=>Finance::close($user,absint(Auth::value('package')),Auth::value('request')),default=>throw new \RuntimeException('Неизвестное действие.')};
        } catch (\Throwable $e) {wp_send_json_error(['message'=>$e instanceof \RuntimeException&&$e->getMessage()!=='Database operation failed'?$e->getMessage():'Операция не выполнена. Повторите попытку.'],422);}
        wp_send_json_success(['message'=>$op==='buy'?'Абонемент оплачен. Выберите время занятия.':'Неиспользованный остаток возвращён в кошелёк.','result'=>$result]);
    }
    public static function form(string $op,string $body): string {
        return '<form class="mv-package-form" '.($op==='buy'?'data-package-calculator':'').' method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="mv_package"><input type="hidden" name="op" value="'.$op.'"><input type="hidden" name="request" value="'.esc_attr(wp_generate_uuid4()).'">'.wp_nonce_field('mv_package_byn','nonce',false,false).$body.'<p role="status" aria-live="polite"></p></form>';
    }
    public static function offer(int $tutor): string {
        if (!Auth::role(get_current_user_id(),'student')) return '';
        $rate=Finance::rate($tutor);$options='';
        foreach (Finance::DISCOUNTS as $n=>$discount) {$q=Finance::quote($rate,$n);$options.='<option value="'.$n.'" data-unit="'.$q['unit'].'" data-total="'.$q['total'].'" data-discount="'.$discount.'">'.$n.' '.($n===1?'урок':'уроков').' · '.$discount.'% · '.Wallet::money($q['total']).' BYN</option>';}
        return '<section><h2>Абонемент у преподавателя</h2><p>Урок длится 60 минут. Цена фиксируется при покупке; скидку предоставляет преподаватель.</p>'.self::form('buy','<input type="hidden" name="tutor" value="'.$tutor.'"><label>Количество уроков<select name="quantity">'.$options.'</select></label><input type="hidden" name="quote_total" value="'.$rate.'"><p data-package-total></p><label>Источник оплаты<select name="source"><option value="wallet">Из свободного кошелька</option><option value="direct">Учебная прямая оплата в абонемент</option></select></label><button>Купить абонемент</button>').'</section>'.self::script();
    }
    public static function script(): string {
        return <<<'HTML'
<script>
document.querySelectorAll('.mv-package-form').forEach(form=>{if(form.dataset.bound)return;form.dataset.bound='1';form.addEventListener('submit',async event=>{event.preventDefault();const button=form.querySelector('button'),status=form.querySelector('[role="status"]');if(button.disabled)return;button.disabled=true;status.textContent='Выполняем операцию…';try{const result=await(await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin'})).json();status.textContent=result.data.message;if(result.success)location.reload();}catch{status.textContent='Не удалось получить ответ. Повтор не создаст вторую оплату.';}finally{button.disabled=false;}});});
</script>
HTML;
    }
}

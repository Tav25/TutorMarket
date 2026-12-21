<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Finance {
    public const DISCOUNTS=[1=>0,5=>5,10=>10,15=>15];
    public static function quote(int $rate,int $quantity): array {
        if ($rate<1 || $rate>3000000 || !isset(self::DISCOUNTS[$quantity])) throw new \RuntimeException('Выберите пакет 1, 5, 10 или 15 уроков.');
        $discount=self::DISCOUNTS[$quantity];$unit=intdiv($rate*(100-$discount)+50,100);
        if ($unit<1) throw new \RuntimeException('Цена урока после скидки должна быть не меньше копейки.');
        return ['rate'=>$rate,'quantity'=>$quantity,'discount'=>$discount,'unit'=>$unit,'total'=>$unit*$quantity];
    }
    private static function student(int $id): void {
        if ($id!==get_current_user_id() || !Auth::role($id,'student')) throw new \RuntimeException('Действие доступно ученику.');
    }
    public static function rate(int $tutor): int {
        $id=Profiles::profileId($tutor);$post=$id?get_post($id):null;
        if (!Auth::role($tutor,'tutor') || !$post || $post->post_status!=='publish') throw new \RuntimeException('Анкета преподавателя недоступна.');
        $rate=(int)get_post_meta($id,'_mv_rate_cents',true);
        if ($rate<1 || $rate>3000000) throw new \RuntimeException('Преподаватель должен указать ставку.');
        return $rate;
    }
    public static function request(int $student,int $tutor,string $action,string $key,array $payload,callable $work): array {
        if (!preg_match('/^[A-Za-z0-9:-]{1,64}$/D',$key)) throw new \RuntimeException('Обновите форму и повторите действие.');
        global $wpdb;$r=Database::table('requests');$hash=hash('sha256',wp_json_encode($payload));
        return Database::transaction(static function() use ($wpdb,$r,$student,$tutor,$action,$key,$payload,$work,$hash) {
            $users=array_values(array_unique(array_filter([$student,$tutor])));sort($users,SORT_NUMERIC);
            foreach ($users as $user) {
                Database::ensureWallet($user);$w=Database::table('wallets');
                $wpdb->get_row($wpdb->prepare("SELECT * FROM $w WHERE user_id=%d FOR UPDATE",$user));
            }
            $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM $r WHERE user_id=%d AND action=%s AND request_key=%s",$student,$action,$key));
            if ($old) {
                if (!hash_equals($old->request_hash,$hash)) throw new \RuntimeException('Ключ запроса уже использован с другими параметрами.');
                return json_decode($old->result_json,true,512,JSON_THROW_ON_ERROR);
            }
            $result=$work('req:'.hash('sha256',$student.'|'.$action.'|'.$key));
            self::insert($r,['user_id'=>$student,'action'=>$action,'request_key'=>$key,'request_hash'=>$hash,'result_json'=>wp_json_encode($result),'created_at'=>Database::now()]);
            return $result;
        });
    }
    public static function insert(string $table,array $values): int {
        global $wpdb;if ($wpdb->insert($table,$values)===false) throw new \RuntimeException('Database operation failed');
        return (int)$wpdb->insert_id;
    }
    // The caller owns the transaction and locks both wallet rows in numeric user order.
    public static function move(string $from,string $to,int $amount,string $key,string $type,int $student,int $booking=0,int $package=0,string $reason=''): void {
        if ($amount<1 || $from===$to) throw new \RuntimeException('Некорректная сумма перевода.');
        global $wpdb;$w=Database::table('wallets');$j=Database::table('wallet_transactions');$user=$student;$delta=0;$after=null;
        foreach ([$from=>-$amount,$to=>$amount] as $account=>$change) if (preg_match('/^wallet:([0-9]+)$/D',$account,$m)) {
            $id=(int)$m[1];Database::ensureWallet($id);
            $balance=$wpdb->get_var($wpdb->prepare("SELECT balance_cents FROM $w WHERE user_id=%d FOR UPDATE",$id));
            if ($balance===null || (int)$balance+$change<0) throw new \RuntimeException('Недостаточно средств.');
            $value=(int)$balance+$change;
            if ($value>300000000) throw new \RuntimeException('Превышен предел учебного баланса.');
            Database::query($wpdb->prepare("UPDATE $w SET balance_cents=%d,updated_at=%s WHERE user_id=%d",$value,Database::now(),$id));
            $user=$id;$delta=$change;$after=$value;
        }
        self::insert($j,['operation_key'=>$key,'entry_type'=>$type,'user_id'=>$user,'booking_id'=>$booking?:null,'package_id'=>$package?:null,'from_account'=>$from,'to_account'=>$to,'amount_cents'=>$amount,'delta_cents'=>$delta,'balance_after_cents'=>$after,'actor_id'=>get_current_user_id(),'request_hash'=>hash('sha256',$from.'|'.$to.'|'.$amount),'reason'=>$reason,'created_at'=>Database::now()]);
    }
    public static function topup(int $user,int $amount,string $key): array {
        self::student($user);if ($amount<1 || $amount>3000000) throw new \RuntimeException('Пополнение — от 0,01 до 30 000 BYN.');
        return self::request($user,0,'topup',$key,[$amount],static function($prefix) use ($user,$amount) {
            self::move('external:training','wallet:'.$user,$amount,$prefix.':0','topup',$user,0,0,'Подтверждённое учебное пополнение, без реального платежа');
            return ['amount'=>$amount];
        });
    }
    /** Training-only payout of the tutor's own available balance. */
    public static function withdraw(int $user,int $amount,string $key): array {
        if ($user!==get_current_user_id() || !Auth::role($user,'tutor') || user_can($user,'manage_options') || user_can($user,'tcs_manage')) throw new \RuntimeException('Действие доступно преподавателю.');
        if ($amount<1 || $amount>3000000) throw new \RuntimeException('Вывод — от 0,01 до 30 000 BYN.');
        return self::request($user,0,'withdrawal',$key,[$amount],static function($prefix) use ($user,$amount) {
            self::move('wallet:'.$user,'external:withdrawal',$amount,$prefix.':0','withdrawal',$user,0,0,'Учебный вывод средств, без реального платежа');
            return ['amount'=>$amount];
        });
    }
    public static function buy(int $student,int $tutor,int $quantity,string $source,string $key,?int $quotedTotal=null): array {
        self::student($student);if (!in_array($source,['wallet','direct'],true)) throw new \RuntimeException('Выберите источник оплаты.');
        return self::request($student,$tutor,'buy',$key,[$tutor,$quantity,$source,$quotedTotal],static function($prefix) use ($student,$tutor,$quantity,$source,$quotedTotal) {
            $quote=self::quote(self::rate($tutor),$quantity);
            if ($quotedTotal!==null && $quotedTotal!==$quote['total']) throw new \RuntimeException('Цена изменилась или была подменена. Обновите форму.');
            $p=Database::table('packages');$now=Database::now();
            $id=self::insert($p,['student_id'=>$student,'tutor_id'=>$tutor,'rate_cents'=>$quote['rate'],'unit_cents'=>$quote['unit'],'quantity'=>$quantity,'discount_percent'=>$quote['discount'],'remaining_units'=>$quantity,'status'=>'open','created_at'=>$now,'updated_at'=>$now]);
            self::move($source==='direct'?'external:training':'wallet:'.$student,'package:'.$id,$quote['total'],$prefix.':0',$source==='direct'?'topup':'package_buy',$student,0,$id,$source==='direct'?'Подтверждённая учебная оплата сразу в пакет':'Покупка абонемента из кошелька');
            return ['package'=>$id]+$quote;
        });
    }
    public static function book(int $student,int $slotId,int $hours,int $package,string $topic,string $key,?int $quotedUnit=null): array {
        self::student($student);if (!in_array($hours,[1,2],true)) throw new \RuntimeException('Продолжительность — один или два часа.');
        $topic=sanitize_textarea_field($topic);if ($topic==='' || preg_match_all('/./us',$topic)>500) throw new \RuntimeException('Укажите тему занятия до 500 символов.');
        global $wpdb;$s=Database::table('slots');$b=Database::table('bookings');$p=Database::table('packages');
        $first=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE id=%d",$slotId));if (!$first) throw new \RuntimeException('Свободное время не найдено.');
        $tutor=(int)$first->tutor_id;
        return self::request($student,$tutor,'book',$key,[$slotId,$hours,$package,$topic,$quotedUnit],static function($prefix) use ($wpdb,$student,$tutor,$slotId,$hours,$package,$topic,$key,$s,$b,$p,$quotedUnit) {
            $rate=self::rate($tutor);$pack=null;
            if ($package) {
                $pack=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d FOR UPDATE",$package));
                if (!$pack || (int)$pack->student_id!==$student || (int)$pack->tutor_id!==$tutor || $pack->status!=='open' || (int)$pack->remaining_units<$hours) throw new \RuntimeException('В этом абонементе недостаточно уроков или он принадлежит другому преподавателю.');
            }
            $first=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE id=%d FOR UPDATE",$slotId));
            if (!$first || $first->status!=='free' || $first->start_at<=Database::now()) throw new \RuntimeException('Этот час уже занят или прошёл.');
            if (strtotime($first->end_at.' UTC')-strtotime($first->start_at.' UTC')!==3600) throw new \RuntimeException('Слот должен длиться 60 минут.');
            $slots=[$first];$end=$first->end_at;
            if ($hours===2) {
                $second=$wpdb->get_row($wpdb->prepare("SELECT * FROM $s WHERE tutor_id=%d AND start_at=%s FOR UPDATE",$tutor,$end));
                if (!$second || $second->status!=='free' || strtotime($second->end_at.' UTC')-strtotime($second->start_at.' UTC')!==3600) throw new \RuntimeException('Для двухчасового занятия нужны два свободных последовательных часа.');
                $slots[]=$second;$end=$second->end_at;
            }
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE tutor_id=%d AND booking_status IN ('scheduled','disputed') AND start_at<%s AND end_at>%s LIMIT 1",$tutor,$end,$first->start_at))) throw new \RuntimeException('У преподавателя уже есть занятие в это время. Обновите календарь.');
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE student_id=%d AND booking_status IN ('scheduled','disputed') AND start_at<%s AND end_at>%s LIMIT 1",$student,$end,$first->start_at))) throw new \RuntimeException('На это время у вас уже есть занятие.');
            $unit=$pack?(int)$pack->unit_cents:$rate;
            if ($quotedUnit!==null && $quotedUnit!==$unit) throw new \RuntimeException('Цена изменилась или была подменена. Обновите форму.');
            $price=$unit*$hours;$now=Database::now();
            $id=self::insert($b,['student_id'=>$student,'tutor_id'=>$tutor,'start_at'=>$first->start_at,'end_at'=>$end,'duration_minutes'=>60*$hours,'rate_cents'=>$pack?(int)$pack->rate_cents:$rate,'price_cents'=>$price,'package_id'=>$package?:null,'booking_status'=>'scheduled','payment_status'=>'held','topic'=>$topic,'request_id'=>$key,'request_hash'=>hash('sha256',$prefix),'created_at'=>$now,'updated_at'=>$now]);
            if ($pack) Database::query($wpdb->prepare("UPDATE $p SET remaining_units=remaining_units-%d,updated_at=%s WHERE id=%d",$hours,$now,$package));
            self::move($pack?'package:'.$package:'wallet:'.$student,'reserve:'.$id,$price,$prefix.':0','hold',$student,$id,$package,'Резервирование оплаты занятия');
            foreach ($slots as $slot) if (Database::query($wpdb->prepare("UPDATE $s SET status='booked',booking_id=%d WHERE id=%d AND status='free'",$id,$slot->id))!==1) throw new \RuntimeException('Этот час уже занят.');
            return ['booking'=>$id,'price'=>$price,'hours'=>$hours];
        });
    }
    public static function booking(int $id,bool $lock=false): object {
        global $wpdb;$b=Database::table('bookings');$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE id=%d".($lock?' FOR UPDATE':''),$id));
        if (!$row) throw new \RuntimeException('Занятие не найдено.');return $row;
    }
    private static function participant(object $row,int $actor): void {
        if (($actor!==(int)$row->student_id || !Auth::role($actor,'student')) && ($actor!==(int)$row->tutor_id || !Auth::role($actor,'tutor'))) throw new \RuntimeException('Это занятие вам недоступно.');
    }
    public static function change(int $id,string $op,int $actor,string $reason='',bool $automatic=false): array {
        if ($actor!==get_current_user_id()) throw new \RuntimeException('Войдите под участником занятия.');
        $row=self::booking($id);self::participant($row,$actor);
        if (!in_array($op,['cancel','confirm','dispute','auto'],true)) throw new \RuntimeException('Неизвестное действие.');
        if ($op==='auto' && !$automatic) throw new \RuntimeException('Автооплата недоступна вручную.');
        if ($op==='auto' && !self::due($row,Database::now())) return ['status'=>$row->booking_status];
        return self::request((int)$row->student_id,(int)$row->tutor_id,$op,$op.':'.$id.':'.$actor,[$id,$op,$actor],static function($prefix) use ($id,$op,$actor,$reason) {
            global $wpdb;$b=Database::table('bookings');$row=self::booking($id,true);$now=Database::now();
            if ($op==='auto' && !self::due($row,$now)) return ['status'=>$row->booking_status];
            if ($op==='cancel' && $row->booking_status==='cancelled') return ['status'=>'cancelled'];
            if (($op==='confirm' || $op==='auto') && $row->booking_status==='completed') return ['status'=>'completed'];
            if ($op==='dispute' && $row->booking_status==='disputed') return ['status'=>'disputed'];
            if ($row->booking_status!=='scheduled') throw new \RuntimeException('Статус занятия уже изменён.');
            if ($op==='cancel') {
                if ($row->start_at<=$now) throw new \RuntimeException('После начала занятие можно отменить только через спор и администратора.');
                if (trim($reason)==='' || preg_match_all('/./us',$reason)>500) throw new \RuntimeException('Укажите причину отмены до 500 символов.');
                self::settle($row,true,$prefix,$reason);return ['status'=>'cancelled'];
            }
            if ($op==='dispute') {
                if ($actor!==(int)$row->student_id || $row->start_at>$now) throw new \RuntimeException('Ученик может открыть спор после начала занятия.');
                if (trim($reason)==='' || preg_match_all('/./us',$reason)>500) throw new \RuntimeException('Укажите причину спора до 500 символов.');
                Database::query($wpdb->prepare("UPDATE $b SET booking_status='disputed',cancel_reason=%s,updated_at=%s WHERE id=%d",sanitize_textarea_field($reason),$now,$id));
                return ['status'=>'disputed'];
            }
            if ($row->end_at>$now) throw new \RuntimeException('Подтвердить проведение можно после окончания занятия.');
            if ($op!=='auto') {
                $field=$actor===(int)$row->tutor_id?'tutor_confirmed_at':'student_confirmed_at';
                if (!$row->$field) {Database::query($wpdb->prepare("UPDATE $b SET $field=%s,updated_at=%s WHERE id=%d",$now,$now,$id));$row->$field=$now;}
            }
            if ($op==='auto' || ($row->tutor_confirmed_at && $row->student_confirmed_at)) {self::settle($row,false,$prefix,'Проведение подтверждено');return ['status'=>'completed'];}
            return ['status'=>'scheduled'];
        });
    }
    public static function due(object $row,string $now): bool {
        return $row->booking_status==='scheduled' && $row->tutor_confirmed_at && max(strtotime($row->end_at.' UTC'),strtotime($row->tutor_confirmed_at.' UTC'))+86400<=strtotime($now.' UTC');
    }
    public static function autoComplete(int $user): void {
        if (!Auth::role($user,'student') && !Auth::role($user,'tutor')) return;
        global $wpdb;$b=Database::table('bookings');$field=Auth::role($user,'student')?'student_id':'tutor_id';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $b WHERE $field=%d AND booking_status='scheduled' AND tutor_confirmed_at IS NOT NULL ORDER BY end_at LIMIT 100",$user));
        foreach ($rows as $row) if (self::due($row,Database::now())) self::change((int)$row->id,'auto',$user,'',true);
    }
    // Called only for a locked booking inside a transaction.
    public static function settle(object $row,bool $refund,string $prefix,string $reason): void {
        global $wpdb;$b=Database::table('bookings');$s=Database::table('slots');$p=Database::table('packages');$id=(int)$row->id;$now=Database::now();
        if (!in_array($row->payment_status,['held','unpaid'],true)) throw new \RuntimeException('Статус оплаты не позволяет выполнить перевод.');
        $to='wallet:'.($refund?$row->student_id:$row->tutor_id);
        if ($refund && $row->package_id) {
            $pack=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d FOR UPDATE",$row->package_id));
            if (!$pack || $pack->status!=='open') throw new \RuntimeException('Исходный пакет недоступен.');
            Database::query($wpdb->prepare("UPDATE $p SET remaining_units=remaining_units+%d,updated_at=%s WHERE id=%d",intdiv((int)$row->duration_minutes,60),$now,$pack->id));$to='package:'.$pack->id;
        }
        if ($row->payment_status==='held') self::move('reserve:'.$id,$to,(int)$row->price_cents,$prefix.':settle',$refund?'refund':'release',(int)$row->student_id,$id,(int)$row->package_id,$reason);
        $values=['booking_status'=>$refund?'cancelled':'completed','payment_status'=>$row->payment_status==='unpaid'?'unpaid':($refund?'refunded':'released'),'updated_at'=>$now];
        if ($refund) $values['cancel_reason']=sanitize_textarea_field($reason);else $values['completed_at']=$now;
        if ($wpdb->update($b,$values,['id'=>$id])===false) throw new \RuntimeException('Database operation failed');
        if ($refund) Database::query($wpdb->prepare("UPDATE $s SET status=IF(start_at>%s,'free','elapsed'),booking_id=NULL WHERE booking_id=%d",$now,$id));
    }
    public static function resolve(int $id,string $decision,string $reason,bool $reverse=false): array {
        if (!AdminPanel::allowed()) throw new \RuntimeException('Действие доступно администратору.');
        if (trim($reason)==='' || preg_match_all('/./us',$reason)>1000 || !in_array($decision,['refund','complete'],true)) throw new \RuntimeException('Укажите решение и обоснование до 1000 символов.');
        $row=self::booking($id);
        return self::request((int)$row->student_id,(int)$row->tutor_id,$reverse?'reverse':'resolve',($reverse?'reverse:':'resolve:').$id.':'.$decision,[$id,$decision],static function($prefix) use ($id,$decision,$reason,$reverse) {
            global $wpdb;$b=Database::table('bookings');$p=Database::table('packages');$row=self::booking($id,true);$now=Database::now();
            if ($reverse) {
                if ($row->booking_status!=='completed' || $row->payment_status!=='released') throw new \RuntimeException('Исправить можно начисление за завершённое занятие.');
                $to='wallet:'.$row->student_id;
                if ($row->package_id) {
                    $pack=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d FOR UPDATE",$row->package_id));
                    if ($pack && $pack->status==='open') {Database::query($wpdb->prepare("UPDATE $p SET remaining_units=remaining_units+%d,updated_at=%s WHERE id=%d",intdiv((int)$row->duration_minutes,60),$now,$pack->id));$to='package:'.$pack->id;}
                }
                self::move('wallet:'.$row->tutor_id,$to,(int)$row->price_cents,$prefix.':0','reversal',(int)$row->student_id,$id,(int)$row->package_id,$reason);
                Database::query($wpdb->prepare("UPDATE $b SET booking_status='cancelled',payment_status='refunded',cancel_reason=%s,resolved_by=%d,resolved_at=%s,updated_at=%s WHERE id=%d",sanitize_textarea_field($reason),get_current_user_id(),$now,$now,$id));
            } else {
                if ($row->booking_status!=='disputed') throw new \RuntimeException('Спор уже решён или отсутствует.');
                if ($decision==='complete' && $row->end_at>$now) throw new \RuntimeException('Занятие ещё не закончилось.');
                self::settle($row,$decision==='refund',$prefix,$reason);
                Database::query($wpdb->prepare("UPDATE $b SET resolved_by=%d,resolved_at=%s,cancel_reason=%s WHERE id=%d",get_current_user_id(),$now,sanitize_textarea_field($reason),$id));
            }
            if(class_exists(AdminHistory::class)) {
                $destination=$reverse?$to:($decision==='complete'?'wallet:'.$row->tutor_id:($row->package_id?'package:'.$row->package_id:'wallet:'.$row->student_id));
                $logData=$row->payment_status==='unpaid'?['amount'=>'0.00','payment_status'=>'unpaid','reason_before'=>(string)($row->cancel_reason??'')]:['amount'=>Wallet::money((int)$row->price_cents),'from'=>$reverse?'wallet:'.$row->tutor_id:'reserve:'.$id,'to'=>$destination,'reason_before'=>(string)($row->cancel_reason??'')];
                AdminHistory::record($reverse?'reverse':'resolve_'.$decision,'booking',$id,$reason,$logData);
            }
            return ['status'=>$decision==='complete'&&!$reverse?'completed':'cancelled'];
        });
    }
    public static function close(int $user,int $id,string $key): array {
        self::student($user);global $wpdb;$p=Database::table('packages');$b=Database::table('bookings');$pack=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d",$id));
        if (!$pack || (int)$pack->student_id!==$user) throw new \RuntimeException('Абонемент недоступен.');
        return self::request($user,(int)$pack->tutor_id,'close',$key,[$id],static function($prefix) use ($wpdb,$user,$id,$p,$b) {
            $pack=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d FOR UPDATE",$id));
            if ($pack->status==='closed') return ['status'=>'closed'];
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $b WHERE package_id=%d AND booking_status IN ('scheduled','disputed') LIMIT 1",$id))) throw new \RuntimeException('Сначала завершите или отмените активные занятия абонемента.');
            $amount=(int)$pack->unit_cents*(int)$pack->remaining_units;
            if ($amount) self::move('package:'.$id,'wallet:'.$user,$amount,$prefix.':0','package_refund',$user,0,$id,'Возврат неиспользованных уроков по уплаченной цене');
            Database::query($wpdb->prepare("UPDATE $p SET status='closed',remaining_units=0,updated_at=%s WHERE id=%d",Database::now(),$id));
            return ['status'=>'closed','amount'=>$amount];
        });
    }
    public static function reconcile(): array {
        global $wpdb;$w=Database::table('wallets');$p=Database::table('packages');$b=Database::table('bookings');$j=Database::table('wallet_transactions');
        $wallets=(int)$wpdb->get_var("SELECT COALESCE(SUM(balance_cents),0) FROM $w");
        $packages=(int)$wpdb->get_var("SELECT COALESCE(SUM(remaining_units*unit_cents),0) FROM $p");
        $reserves=(int)$wpdb->get_var("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE payment_status='held'");
        $topups=(int)$wpdb->get_var("SELECT COALESCE(SUM(amount_cents),0) FROM $j WHERE from_account LIKE 'external:%'");
        $withdrawals=(int)$wpdb->get_var("SELECT COALESCE(SUM(amount_cents),0) FROM $j WHERE entry_type='withdrawal' AND to_account='external:withdrawal'");
        return ['wallets'=>$wallets,'packages'=>$packages,'reserves'=>$reserves,'topups'=>$topups,'withdrawals'=>$withdrawals,'ok'=>$wallets+$packages+$reserves===$topups-$withdrawals];
    }
}

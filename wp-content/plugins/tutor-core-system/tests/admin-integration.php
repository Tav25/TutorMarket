<?php
// Disposable WordPress only; includes the real finance and concurrency checks.
require __DIR__.'/finance-integration.php';
use TutorMarket\AdminHistory;use TutorMarket\AdminPanel;use TutorMarket\Finance;use TutorMarket\Database;
function admin_events_mv(int $id): array {return get_posts(['post_type'=>AdminHistory::TYPE,'post_status'=>'private','meta_query'=>[['key'=>'_mv_admin_object','value'=>'booking'],['key'=>'_mv_admin_object_id','value'=>$id]],'numberposts'=>-1]);}
act_mv($s1);$logBook=Finance::book($s1,slot_mv($t1),1,0,'Проверка журнала администратора','admin-log-book')['booking'];past_mv($logBook);Finance::change($logBook,'dispute',$s1,'Первоначальная причина спора');act_mv(1);
Finance::resolve($logBook,'complete','Проведение подтверждено администратором');$events=admin_events_mv($logBook);
check_mv(count($events)===1,'admin payout creates one private audit event');$event=json_decode($events[0]->post_content,true);
check_mv($event['data']['from']==='reserve:'.$logBook&&$event['data']['to']==='wallet:'.$t1&&$event['data']['reason_before']==='Первоначальная причина спора','audit preserves payment direction and original dispute reason');
Finance::resolve($logBook,'complete','Повтор запроса');check_mv(count(admin_events_mv($logBook))===1,'repeated admin decision creates neither duplicate transfer nor duplicate audit event');
Finance::resolve($logBook,'refund','Исправление проверочного начисления',true);check_mv(count(admin_events_mv($logBook))===2,'admin reversal creates its own audit event');
$wpdb->flush();$ledger=Database::table('wallet_transactions');$entry=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $ledger WHERE booking_id=%d AND entry_type='reversal'",$logBook));
$_GET=['tab'=>'finance','user'=>(string)$s1,'type'=>'reversal'];$html=AdminPanel::document();check_mv(str_contains($html,'aw-transfer-'.$entry),'student finance filter includes reversal journalled against tutor wallet');
act_mv($s1);$failedLog=Finance::book($s1,slot_mv($t1),1,0,'Атомарность журнала','admin-log-failure')['booking'];past_mv($failedLog);Finance::change($failedLog,'dispute',$s1,'Проверка отката');act_mv(1);$before=money_mv($s1);
$rejectLog=static fn($empty,$post)=>($post['post_type']??'')===AdminHistory::TYPE?true:$empty;add_filter('wp_insert_post_empty_content',$rejectLog,10,2);
no_mv(fn()=>Finance::resolve($failedLog,'refund','Сбой журнала'),'failed audit write rejects the entire financial decision');remove_filter('wp_insert_post_empty_content',$rejectLog,10);
check_mv(Finance::booking($failedLog)->booking_status==='disputed'&&Finance::booking($failedLog)->payment_status==='held'&&money_mv($s1)===$before&&!admin_events_mv($failedLog),'audit failure preserves reserve balance booking and event count');
Finance::resolve($failedLog,'refund','Успешное решение после сбоя');check_mv(count(admin_events_mv($failedLog))===1,'retry after audit failure succeeds exactly once');
$type=get_post_type_object(AdminHistory::TYPE);check_mv(!$type->public&&!$type->show_in_rest&&!$type->show_ui,'audit post type is private and absent from REST and ordinary WordPress screens');
act_mv($s1);$_GET=['tab'=>'history'];$html=AdminPanel::document();check_mv(str_contains($html,'Нет доступа')&&!str_contains($html,'Первоначальная причина спора'),'student cannot read admin history');
act_mv(1);$_GET=['tab'=>'history','object'=>'booking','object_id'=>$logBook];$html=AdminPanel::document();check_mv(str_contains($html,'Спор: выплата преподавателю')&&str_contains($html,'Исправлено начисление'),'admin history filters retain both decision and later correction');$_GET=[];
$unpaid=Finance::insert(Database::table('bookings'),['student_id'=>$s1,'tutor_id'=>$t1,'start_at'=>gmdate('Y-m-d H:i:s',time()-7200),'end_at'=>gmdate('Y-m-d H:i:s',time()-3600),'duration_minutes'=>60,'rate_cents'=>2000,'price_cents'=>2000,'booking_status'=>'disputed','payment_status'=>'unpaid','topic'=>'Ранняя демозапись без оплаты','request_id'=>wp_generate_uuid4(),'request_hash'=>hash('sha256','unpaid-check'),'created_at'=>Database::now(),'updated_at'=>Database::now()]);
$_GET=['tab'=>'disputes','id'=>$unpaid];$html=AdminPanel::document();check_mv(str_contains($html,'Денежного перевода нет'),'legacy unpaid dispute preview never promises a money transfer');
$earnedBefore=money_mv($t1);Finance::resolve($unpaid,'complete','Решение по ранней неоплаченной демозаписи');$unpaidEvents=admin_events_mv($unpaid);$unpaidEvent=json_decode($unpaidEvents[0]->post_content,true);
check_mv(money_mv($t1)===$earnedBefore&&$unpaidEvent['data']['amount']==='0.00'&&!isset($unpaidEvent['data']['from']),'unpaid decision changes no wallet and logs no fabricated transfer');$_GET=[];
echo "ALL ADMIN DATABASE CHECKS PASSED\n";

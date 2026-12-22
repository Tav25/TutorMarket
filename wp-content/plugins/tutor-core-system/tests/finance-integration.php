<?php
// Destructive fixtures are restricted to an explicitly selected disposable local WordPress.
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$root=getenv('MV_TEST_WP_ROOT');if (!$root) {fwrite(STDERR,"Set MV_TEST_WP_ROOT to a disposable local WordPress installation.\n");exit(2);}
require rtrim($root,'/').'/wp-load.php';
if (wp_get_environment_type()!=='local' || !getenv('MV_TEST_ALLOW_FIXTURES')) exit(2);
use TutorMarket\Finance;use TutorMarket\Wallet;use TutorMarket\Database;use TutorMarket\Calendar;use TutorMarket\Ratings;
function check_mv($ok,$label){if(!$ok)throw new RuntimeException('FAIL: '.$label);if(!Finance::reconcile()['ok'])throw new RuntimeException('FAIL invariant after '.$label);echo 'PASS: '.$label."\n";}
function no_mv($fn,$label){try{$fn();}catch(Throwable $e){check_mv(true,$label);return;}throw new RuntimeException('FAIL expected rejection: '.$label);}
function act_mv($user){wp_set_current_user($user);}
function money_mv($id){global $wpdb;return (int)$wpdb->get_var($wpdb->prepare('SELECT balance_cents FROM '.Database::table('wallets').' WHERE user_id=%d',$id));}
function slot_mv($tutor,$start=null){global $wpdb;static $offset=4;$start??=time()+(++$offset)*3600;return Finance::insert(Database::table('slots'),['tutor_id'=>$tutor,'start_at'=>gmdate('Y-m-d H:i:s',$start),'end_at'=>gmdate('Y-m-d H:i:s',$start+3600),'status'=>'free','created_at'=>Database::now()]);}
function past_mv($id){global $wpdb;$end=time()-86400*($id+2);$start=$end-3600; $wpdb->update(Database::table('bookings'),['start_at'=>gmdate('Y-m-d H:i:s',$start),'end_at'=>gmdate('Y-m-d H:i:s',$end)],['id'=>$id]);$wpdb->update(Database::table('slots'),['start_at'=>gmdate('Y-m-d H:i:s',$start),'end_at'=>gmdate('Y-m-d H:i:s',$end)],['booking_id'=>$id]);}
$stamp='mvtest_'.str_replace('.','',uniqid('',true));$ids=[];
foreach(['s1'=>'student','s2'=>'student','t1'=>'tutor','t2'=>'tutor']as$key=>$role){$id=wp_insert_user(['user_login'=>$stamp.'_'.$key,'user_pass'=>'123456','user_email'=>$stamp.'_'.$key.'@example.invalid','role'=>'tcs_'.$role]);if(is_wp_error($id))throw new RuntimeException('Fixture account failed');$ids[$key]=$id;Database::ensureWallet($id);}
extract($ids);$profiles=[];
foreach([$t1,$t2]as$t){$id=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$t,'post_title'=>'Language tutor '.$t,'post_content'=>'Разговорная практика для путешествий.'],true);$profiles[$t]=$id;update_post_meta($id,'_mv_rate_cents',2000);wp_set_object_terms($id,[(int)term_exists('Английский язык','tutor_subject')['term_id']],'tutor_subject');update_post_meta($id,'_mv_adapted','1');}
check_mv(money_mv($s1)===0&&money_mv($t1)===0,'new accounts start with zero BYN');
check_mv(Finance::quote(2000,5)['total']===9500&&Finance::quote(2000,5)['unit']===1900,'5 lessons at 20 BYN cost 95 BYN, unit 19 BYN');
check_mv(Finance::quote(1999,5)['total']===9495,'round unit first: 19.99 at 5% gives 94.95');
check_mv(Finance::quote(2000,10)['total']===18000&&Finance::quote(2000,15)['total']===25500,'10 and 15 lesson package totals');
check_mv(Calendar::parseStart('2030-12-10T12:00:00Z')==='2030-12-10 12:00:00','browser UTC input stored as UTC');
no_mv(fn()=>Calendar::parseStart('2030-02-30T12:00:00Z'),'invalid local-to-UTC date rejected');
act_mv($s1);no_mv(fn()=>Finance::topup($s1,-1,'negative'),'negative topup rejected');
Finance::topup($s1,50000,'topup-once');Finance::topup($s1,50000,'topup-once');check_mv(money_mv($s1)===50000,'repeated topup does not create money');
no_mv(fn()=>Finance::topup($s1,1,'topup-once'),'same topup key with changed amount rejected');
$pack=Finance::buy($s1,$t1,5,'wallet','buy-five')['package'];check_mv(money_mv($s1)===40500,'wallet package purchase debits exactly 95 BYN');
$slot=slot_mv($t1);$book=Finance::book($s1,$slot,1,$pack,'Разговорная практика','book-five')['booking'];
check_mv((int)Finance::booking($book)->price_cents===1900,'package booking uses fixed discounted unit');
Finance::book($s1,$slot,1,$pack,'Разговорная практика','book-five');check_mv(Finance::reconcile()['ok'],'booking retry returns original result');
no_mv(fn()=>Finance::book($s1,slot_mv($t2),1,$pack,'Тест','wrong-tutor'),'package cannot pay another tutor');
Finance::change($book,'cancel',$s1,'Планы изменились');Finance::change($book,'cancel',$s1,'Повтор');
check_mv((int)$wpdb->get_var('SELECT remaining_units FROM '.Database::table('packages').' WHERE id='.$pack)===5,'package cancellation restores one lesson once');
$book=Finance::book($s1,$slot,1,$pack,'Диалоги','rebook')['booking'];past_mv($book);
act_mv($t1);no_mv(fn()=>Finance::change($book,'cancel',$t1,'Поздняя отмена'),'tutor cannot cancel a started lesson');Finance::change($book,'confirm',$t1);
act_mv($s1);Finance::change($book,'confirm',$s1);Finance::change($book,'confirm',$s1);
check_mv(money_mv($t1)===1900,'completed package lesson pays 19 BYN exactly once');
$_POST=['rating'=>'5','review'=>'Полезная практика <script>alert(1)</script>'];Database::transaction(fn()=>Ratings::save(Finance::booking($book,true),$s1));
check_mv(str_contains(Ratings::reviews($t1),'Полезная практика')&&!str_contains(Ratings::reviews($t1),'<script>'),'student textual review sanitized and published');
$wpdb->update(Database::table('bookings'),['completed_at'=>gmdate('Y-m-d H:i:s',time()-91*86400)],['id'=>$book]);
check_mv(Ratings::text(Finance::booking($book))===''&&Ratings::summaries([$t1])[$t1]['average']==5,'review text expires after 90 days; score remains');
Finance::close($s1,$pack,'close-five');check_mv(money_mv($s1)===48100,'unused four lessons return 76 BYN, no discount repricing');
act_mv(1);Finance::resolve($book,'refund','Исправление ошибочного начисления',true);check_mv(money_mv($t1)===0&&money_mv($s1)===50000,'reversal after package closed returns 19 BYN to free wallet');
act_mv($s1);$before=money_mv($s1);$direct=Finance::buy($s1,$t1,5,'direct','direct')['package'];check_mv(money_mv($s1)===$before,'direct training payment fills package only');
update_post_meta($profiles[$t1],'_mv_rate_cents',2500);$book=Finance::book($s1,slot_mv($t1),1,$direct,'Старая цена','old-price')['booking'];check_mv((int)Finance::booking($book)->price_cents===1900,'rate change does not reprice purchased package');
no_mv(fn()=>Finance::close($s1,$direct,'close-active'),'package cannot close with active bookings');
past_mv($book);Finance::autoComplete($s1);check_mv(Finance::booking($book)->payment_status==='held','time alone without tutor confirmation cannot release reserve');
Finance::change($book,'dispute',$s1,'Занятие не состоялось');act_mv(1);Finance::resolve($book,'refund','Возврат по спору');Finance::resolve($book,'refund','Повтор решения');
check_mv((int)$wpdb->get_var('SELECT remaining_units FROM '.Database::table('packages').' WHERE id='.$direct)===5,'dispute returns exact payment to source package once');
act_mv($s1);$book=Finance::book($s1,slot_mv($t1),1,$direct,'Автоподтверждение','auto')['booking'];past_mv($book);act_mv($t1);Finance::change($book,'confirm',$t1);
act_mv($s1);Finance::autoComplete($s1);check_mv(Finance::booking($book)->booking_status==='scheduled','auto payment waits 24h from later tutor confirmation');
$wpdb->update(Database::table('bookings'),['tutor_confirmed_at'=>gmdate('Y-m-d H:i:s',time()-25*3600)],['id'=>$book]);Finance::autoComplete($s1);Finance::autoComplete($s1);check_mv(Finance::booking($book)->booking_status==='completed'&&money_mv($t1)===1900,'24h auto payment runs once only with tutor confirmation');
$autoBook=$book;
$twoStart=time()+80*3600;$one=slot_mv($t1,$twoStart);$two=slot_mv($t1,$twoStart+3600);$wpdb->update(Database::table('slots'),['status'=>'booked'],['id'=>$two]);$before=money_mv($s1);
no_mv(fn()=>Finance::book($s1,$one,2,0,'Два часа','two-fail'),'two-hour request fails atomically if second hour occupied');check_mv(money_mv($s1)===$before&&$wpdb->get_var('SELECT status FROM '.Database::table('slots').' WHERE id='.$one)==='free','failed two-hour booking leaves first slot and wallet intact');
$wpdb->update(Database::table('slots'),['status'=>'free'],['id'=>$two]);$book=Finance::book($s1,$one,2,0,'Два часа','two-good')['booking'];check_mv((int)Finance::booking($book)->duration_minutes===120&&(int)Finance::booking($book)->price_cents===5000,'two consecutive hours reserve both slots in one transaction');
no_mv(fn()=>Finance::book($s1,slot_mv($t2,$twoStart+1800),1,0,'Пересечение','overlap'),'student cannot book overlapping tutors');
act_mv($s2);no_mv(fn()=>Finance::book($s2,slot_mv($t2),1,0,'Недостаточно средств','no-money'),'zero-balance booking rejected without debit');
act_mv($s1);$failSlot=slot_mv($t1);$before=money_mv($s1);$count=(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Database::table('bookings'));
Database::query("CREATE TRIGGER mv_test_fail BEFORE INSERT ON ".Database::table('wallet_transactions')." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected journal failure'");
no_mv(fn()=>Finance::book($s1,$failSlot,1,0,'Ошибка журнала','db-failure'),'database failure rolls entire reservation back');Database::query('DROP TRIGGER mv_test_fail');
check_mv($before===money_mv($s1)&&$count===(int)$wpdb->get_var('SELECT COUNT(*) FROM '.Database::table('bookings'))&&$wpdb->get_var('SELECT status FROM '.Database::table('slots').' WHERE id='.$failSlot)==='free','rollback preserves balances, booking count and slot');
$legacy=get_option('mv_legacy_fixture');if($legacy){check_mv((int)$wpdb->get_var('SELECT price_cents FROM '.Database::table('bookings').' WHERE id='.(int)$legacy['booking'])===6000,'legacy booking converts to 60 BYN training value');check_mv($wpdb->get_var('SELECT balance_byn FROM wp_tutor_wallets WHERE user_id='.(int)$legacy['student'])==='80.00','BYN archive is unchanged');}
update_option('mv_integration_fixture',$ids+['profiles'=>$profiles]);echo 'ALL FINANCIAL INTEGRATION CHECKS PASSED'."\n";

// Separate PHP processes use separate MySQL connections and race for the same resources.
function race_mv(array $requests): array {
    $children=[];
    foreach($requests as$args){$cmd=array_merge([PHP_BINARY,__DIR__.'/finance-worker.php'],$args);$pipes=[];$proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$children[]=[$proc,$pipes];}
    $results=[];foreach($children as[$proc,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);proc_close($proc);$r=json_decode($out,true);if(!$r)throw new RuntimeException('Worker failed: '.$err.' '.$out);$results[]=$r;}return $results;
}
act_mv($s2);Finance::topup($s2,10000,'race-funds');$raceSlot=slot_mv($t2);$before1=money_mv($s1);$before2=money_mv($s2);
$r=race_mv([[(string)$s1,(string)$raceSlot,'0','race-slot-a'],[(string)$s2,(string)$raceSlot,'0','race-slot-b']]);
check_mv(count(array_filter($r,fn($x)=>$x['ok']))===1,'two students concurrently booking one slot: exactly one wins');
check_mv(($before1-money_mv($s1))+($before2-money_mv($s2))===2000,'losing concurrent booking has no debit');
act_mv($s1);$last=Finance::buy($s1,$t2,1,'direct','last-unit')['package'];$ra=slot_mv($t2);$rb=slot_mv($t2);
$r=race_mv([[(string)$s1,(string)$ra,(string)$last,'race-package-a'],[(string)$s1,(string)$rb,(string)$last,'race-package-b']]);
check_mv(count(array_filter($r,fn($x)=>$x['ok']))===1,'two concurrent requests for last package lesson: exactly one wins');
$open=Finance::book($s1,slot_mv($t1),1,$direct,'Обратный перевод в открытый пакет','reverse-open')['booking'];past_mv($open);act_mv($t1);Finance::change($open,'confirm',$t1);act_mv($s1);Finance::change($open,'confirm',$s1);
$remain=(int)$wpdb->get_var('SELECT remaining_units FROM '.Database::table('packages').' WHERE id='.$direct);act_mv(1);Finance::resolve($open,'refund','Ошибка начисления, открытый пакет',true);
check_mv((int)$wpdb->get_var('SELECT remaining_units FROM '.Database::table('packages').' WHERE id='.$direct)===$remain+1,'reversal restores a lesson in the original open package');
// Force an insufficient-earnings situation by a separately journaled test transfer, preserving the invariant.
$earned=money_mv($t1);Finance::request($s1,$t1,'test','drain-test',[$earned],function($prefix)use($s1,$t1,$earned){Finance::move('wallet:'.$t1,'wallet:'.$s1,$earned,$prefix.':0','test_transfer',$s1);return ['ok'=>true];});
no_mv(fn()=>Finance::resolve((int)$autoBook,'refund','Нет заработка',true),'reversal cannot create a negative tutor balance');
check_mv(Finance::reconcile()['ok'],'all real-DB and concurrent scenarios conserve funds');
echo "CONCURRENT FINANCIAL CHECKS PASSED\n";
act_mv($s1);$before=money_mv($s1);
no_mv(fn()=>Finance::buy($s1,$t1,5,'wallet','tampered-buy',1),'tampered package quote rejected');
no_mv(fn()=>Finance::book($s1,slot_mv($t1),1,0,'Подмена цены','tampered-book',1),'tampered lesson quote rejected');
check_mv(money_mv($s1)===$before,'price tampering never changes wallet');
$earned=money_mv($t2);$five=Finance::buy($s1,$t2,5,'direct','full-five')['package'];$again=Finance::buy($s1,$t2,5,'direct','full-five');check_mv($again['package']===$five,'repeated package purchase returns same package');
for($i=0;$i<5;$i++){act_mv($s1);$lesson=Finance::book($s1,slot_mv($t2),1,$five,'Практика','full-five-'.$i)['booking'];past_mv($lesson);act_mv($t2);Finance::change($lesson,'confirm',$t2);act_mv($s1);Finance::change($lesson,'confirm',$s1);}
check_mv(money_mv($t2)-$earned===9500&&(int)$wpdb->get_var('SELECT remaining_units FROM '.Database::table('packages').' WHERE id='.$five)===0,'all five discounted lessons pay tutor exactly 95 BYN');
$before=money_mv($t2);$audit=Finance::reconcile();
act_mv($s1);no_mv(fn()=>Finance::withdraw($s1,100,'student-withdraw'),'student cannot withdraw from tutor flow');
act_mv($t1);no_mv(fn()=>Finance::withdraw($t2,100,'foreign-withdraw'),'tutor cannot withdraw from another account');
act_mv($t2);no_mv(fn()=>Finance::withdraw($t2,0,'zero-withdraw'),'zero withdrawal rejected');
no_mv(fn()=>Finance::withdraw($t2,$before+1,'excess-withdraw'),'withdrawal cannot exceed available balance');
Finance::withdraw($t2,1500,'withdraw-test');Finance::withdraw($t2,1500,'withdraw-test');
check_mv(money_mv($t2)===$before-1500&&Finance::reconcile()['withdrawals']===$audit['withdrawals']+1500,'withdrawal debits once and reconciles external outflow');
no_mv(fn()=>Finance::withdraw($t2,1600,'withdraw-test'),'changed withdrawal replay rejected');
check_mv(money_mv($t2)===$before-1500,'rejected withdrawal leaves balance intact');
$j=Database::table('wallet_transactions');
check_mv((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $j WHERE user_id=%d AND entry_type='withdrawal' AND amount_cents=1500 AND delta_cents=-1500",$t2))===1,'journal records one debit with correct sign');
echo "ALL ACCEPTANCE SCENARIOS PASSED\n";

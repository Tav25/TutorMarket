<?php
/** Disposable local DB only; intentionally leaves the sample fixtures for UI testing. */
if (PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||getenv('MV_TEST_ALLOW_FIXTURES')!=='1') exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if (wp_get_environment_type()!=='local') exit(2);
use TutorMarket\Database;
use TutorMarket\DefenseData;
use TutorMarket\DemoData;
use TutorMarket\Finance;
use TutorMarket\Messenger;
function defense_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
$admins=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
wp_set_current_user((int)($admins[0]??0));
defense_check(current_user_can('manage_options'),'owner access');
if (!get_option(DemoData::OPTION)) DemoData::create();
if (get_option(DefenseData::OPTION)) throw new RuntimeException('Use a fresh disposable database before running this test.');
$b=Database::table('bookings');$s=Database::table('slots');$p=Database::table('packages');$m=Messenger::table('messages');
$original=$wpdb->get_results("SELECT * FROM $b ORDER BY id",ARRAY_A);
$one=DefenseData::seed()['summary'];$two=DefenseData::seed()['summary'];
defense_check($one===$two,'idempotent manifest');
$ids=implode(',',array_map('intval',$one['bookings']));
defense_check(count($one['bookings'])===25 && count($one['slots'])===28,'25 bookings and 3 free slots');
defense_check($original===$wpdb->get_results("SELECT * FROM $b WHERE id NOT IN ($ids) ORDER BY id",ARRAY_A),'original bookings unchanged');
$rows=$wpdb->get_results("SELECT booking_status,payment_status,COUNT(*) n FROM $b WHERE id IN ($ids) GROUP BY booking_status,payment_status",ARRAY_A);
$counts=[];foreach ($rows as $row) $counts[$row['booking_status'].'/'.$row['payment_status']]=(int)$row['n'];
defense_check($counts===['cancelled/refunded'=>4,'completed/released'=>11,'disputed/held'=>2,'scheduled/held'=>8] || ($counts['cancelled/refunded']??0)===4&&($counts['completed/released']??0)===11&&($counts['disputed/held']??0)===2&&($counts['scheduled/held']??0)===8,'booking and payment states');
$now=Database::now();
defense_check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE id IN ($ids) AND booking_status='scheduled' AND end_at<=%s AND tutor_confirmed_at IS NULL",$now))===3,'three tutor confirmations pending');
defense_check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE id IN ($ids) AND booking_status='scheduled' AND start_at>%s",$now))===5,'five upcoming');
foreach (['active'=>3,'used'=>0,'closed'=>0] as $name=>$remaining) {
    $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE id=%d",$one['packages'][$name]));
    defense_check((int)$row->remaining_units===$remaining && $row->status===($name==='closed'?'closed':'open'),'package '.$name);
}
$msgIds=implode(',',array_map('intval',$one['messages']));
defense_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $m WHERE id IN ($msgIds)")===6,'six messages');
foreach (['student','tutor'] as $role) defense_check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $m WHERE id IN ($msgIds) AND recipient_id=%d AND read_at IS NULL",$one[$role]))===1,'unread '.$role);
defense_check(get_post_status($one['moderation'])==='pending','pending moderation');
defense_check(Finance::reconcile()['ok'],'global financial reconciliation');
defense_check((int)$wpdb->get_var("SELECT COUNT(*) FROM $b a JOIN $b z ON z.id<>a.id AND (z.student_id=a.student_id OR z.tutor_id=a.tutor_id) AND z.start_at<a.end_at AND z.end_at>a.start_at WHERE a.id IN ($ids)")===0,'no conflicting bookings');

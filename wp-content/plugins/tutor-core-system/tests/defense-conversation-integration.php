<?php
/** Disposable local DB only. Test preserves sample fixtures for manual UI review. */
if (PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||getenv('MV_TEST_ALLOW_FIXTURES')!=='1') exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if (wp_get_environment_type()!=='local') exit(2);
use TutorMarket\Database;
use TutorMarket\DemoData;
use TutorMarket\DefenseConversation;
use TutorMarket\Messenger;
function chat_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
$admins=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
wp_set_current_user((int)($admins[0]??0));
chat_check(current_user_can('manage_options'),'owner access');
if (!get_option(DemoData::OPTION)) DemoData::create();
if (get_option(DefenseConversation::OPTION)) throw new RuntimeException('Use a clean disposable DB without the added chat.');
$student=(int)get_user_by('login','tm_demo_student_01')->ID;
$tutor=(int)get_user_by('login','tm_demo_tutor_01')->ID;
$other=(int)get_user_by('login','tm_demo_tutor_02')->ID;
Messenger::migrate();$c=Messenger::table('conversations');$m=Messenger::table('messages');
$original=Messenger::send($student,$tutor,'Существующее сообщение перед импортом','test-chat-existing-'.wp_generate_uuid4());
$unrelated=Messenger::send($student,$other,'Другой диалог не менять','test-chat-unrelated-'.wp_generate_uuid4());
$snapshot=static function() use ($wpdb) {
    $rows=[];foreach (Database::TABLES as $suffix) $rows[$suffix]=$wpdb->get_results('SELECT * FROM '.Database::table($suffix).' ORDER BY 1',ARRAY_A);
    return $rows;
};
$finance=$snapshot();
$before=$wpdb->get_results("SELECT * FROM $m ORDER BY id",ARRAY_A);
$otherBefore=$wpdb->get_results($wpdb->prepare("SELECT * FROM $c WHERE NOT(student_id=%d AND tutor_id=%d) ORDER BY id",$student,$tutor),ARRAY_A);
$plan=DefenseConversation::plan(time());
chat_check(count($plan)===22&&count(array_unique(array_column($plan,'body')))===22,'22 unique text messages');
chat_check($plan[21]['read_at']===null,'latest reply is initially unread');
$first=DefenseConversation::seed()['summary'];
chat_check($first['messages']===22,'22 new messages');
$after=$wpdb->get_results("SELECT * FROM $m ORDER BY id",ARRAY_A);
chat_check(count($after)===count($before)+22,'exact number added');
chat_check(array_slice($after,0,count($before))===$before,'all original message rows unchanged');
foreach (array_slice($after,count($before)) as $row) {
    chat_check((int)$row['conversation_id']===$first['conversation']&&in_array((int)$row['sender_id'],[$student,$tutor],true)&&in_array((int)$row['recipient_id'],[$student,$tutor],true),'only selected pair');
}
$preview=(int)$wpdb->get_var($wpdb->prepare("SELECT last_message_id FROM $c WHERE id=%d",$first['conversation']));
chat_check($preview===$original['id'],'newer existing message remains the preview');
chat_check($otherBefore===$wpdb->get_results($wpdb->prepare("SELECT * FROM $c WHERE NOT(student_id=%d AND tutor_id=%d) ORDER BY id",$student,$tutor),ARRAY_A),'other conversations unchanged');
chat_check($finance===$snapshot(),'financial, booking and schedule tables unchanged');
chat_check(DefenseConversation::seed()['summary']===$first,'normal retry idempotent');
delete_option(DefenseConversation::OPTION);
chat_check(DefenseConversation::seed()['summary']===$first,'retry after missing option idempotent');
chat_check($after===$wpdb->get_results("SELECT * FROM $m ORDER BY id",ARRAY_A),'retry preserves timestamps and read statuses');
wp_set_current_user($student);
$denied=false;try {DefenseConversation::seed();} catch (RuntimeException $e) {$denied=true;}
chat_check($denied,'student cannot seed data');

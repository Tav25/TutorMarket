<?php
/** Disposable WordPress only. Creates and removes its own users, profiles and messages. */
if (PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||getenv('MV_TEST_ALLOW_FIXTURES')!=='1') exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if (wp_get_environment_type()!=='local') exit(2);
use TutorMarket\Messenger;
function msg_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
function msg_denied(callable $fn,string $label): void {
    try {$fn();} catch (DomainException $e) {msg_check(true,$label);return;}
    throw new RuntimeException('FAIL: '.$label);
}
Messenger::migrate();Messenger::migrate();
$users=[];$profiles=[];$actor=get_current_user_id();$stamp=bin2hex(random_bytes(6));
try {
    foreach (['student','student','tutor','tutor'] as $i=>$role) {
        $id=wp_insert_user(['user_login'=>"mv_msg_{$stamp}_$i",'user_pass'=>wp_generate_password(),'user_email'=>"mv_msg_{$stamp}_$i@example.invalid",'role'=>'tcs_'.$role]);
        if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
        $users[]=(int)$id;
    }
    [$student,$stranger,$tutor,$hidden]=$users;
    $profile=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$tutor,'post_title'=>'Message fixture'],true);
    if (is_wp_error($profile)) throw new RuntimeException($profile->get_error_message());
    $profiles[]=$profile;
    msg_denied(fn()=>Messenger::thread($tutor,$student),'tutor cannot contact arbitrary student before booking or dialog');
    msg_denied(fn()=>Messenger::thread($student,$hidden),'unpublished tutor cannot be contacted');
    msg_denied(fn()=>Messenger::thread($student,$stranger),'same-role chat blocked');
    $fresh=Messenger::thread($student,$tutor);
    msg_check($fresh['messages']===[]&&$fresh['can_send'],'student can start conversation with published tutor');
    $key=wp_generate_uuid4();$body="Здравствуйте!\n<script>alert(1)</script>";
    $first=Messenger::send($student,$tutor,$body,$key);
    $retry=Messenger::send($student,$tutor,$body,$key);
    msg_check($first['id']===$retry['id'],'retry saves only one message');
    msg_denied(fn()=>Messenger::send($student,$tutor,'other text',$key),'key reuse with changed text blocked');
    msg_denied(fn()=>Messenger::send($student,$tutor,str_repeat('x',4001),wp_generate_uuid4()),'message length enforced');
    msg_check(Messenger::unread($tutor)===1&&Messenger::unread($student)===0,'incoming unread counter');
    $thread=Messenger::thread($tutor,$student);
    msg_check(count($thread['messages'])===1&&$thread['messages'][0]['body']===$body&&!$thread['messages'][0]['mine'],'recipient sees literal text, not sender status');
    msg_check(Messenger::dialogs($stranger)['dialogs']===[],'unrelated student sees no dialog');
    msg_denied(fn()=>Messenger::thread($stranger,$student),'unrelated user cannot access other conversation');
    Messenger::markRead($student,$tutor,$first['id']);
    msg_check(Messenger::unread($tutor)===1,'sender cannot mark recipient messages read');
    Messenger::markRead($tutor,$student,$first['id']);
    msg_check(Messenger::unread($tutor)===0&&Messenger::thread($student,$tutor)['read_through']===$first['id'],'read receipt reaches sender');
    $reply=Messenger::send($tutor,$student,'До встречи!',wp_generate_uuid4());
    $delta=Messenger::thread($student,$tutor,$first['id']);
    msg_check(count($delta['messages'])===1&&$delta['messages'][0]['id']===$reply['id'],'incremental reply retrieval');
    update_user_meta($tutor,'_tcs_suspended',1);
    msg_check(!Messenger::thread($student,$tutor)['can_send'],'suspended account receives no new messages');
    msg_denied(fn()=>Messenger::send($student,$tutor,'blocked',wp_generate_uuid4()),'server blocks sending to suspended account');
    msg_denied(fn()=>Messenger::dialogs($tutor),'suspended account cannot fetch dialogs');
    wp_set_current_user($student);
    msg_check(str_contains(Messenger::render($student),'data-mv-messenger'),'student workspace renders');
} finally {
    wp_set_current_user($actor);
    if ($users) {
        $ids=implode(',',array_map('intval',$users));
        $messages=Messenger::table('messages');$conversations=Messenger::table('conversations');
        $wpdb->query("DELETE FROM $messages WHERE sender_id IN ($ids) OR recipient_id IN ($ids)");
        $wpdb->query("DELETE FROM $conversations WHERE student_id IN ($ids) OR tutor_id IN ($ids)");
        require_once ABSPATH.'wp-admin/includes/user.php';
        foreach ($profiles as $id) wp_delete_post($id,true);
        foreach ($users as $id) wp_delete_user($id);
    }
}

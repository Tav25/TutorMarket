<?php
/** Disposable WordPress only. Creates and removes its own users, profiles and messages. */
if (PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||getenv('MV_TEST_ALLOW_FIXTURES')!=='1') exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if (wp_get_environment_type()!=='local') exit(2);
use TutorMarket\Messenger;
use TutorMarket\Database;
function msg_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
function msg_denied(callable $fn,string $label): void {
    try {$fn();} catch (DomainException $e) {msg_check(true,$label);return;}
    throw new RuntimeException('FAIL: '.$label);
}
Messenger::migrate();Messenger::migrate();
$users=[];$profiles=[];$bookingIds=[];$packageIds=[];$actor=get_current_user_id();$stamp=bin2hex(random_bytes(6));
try {
    foreach (['student','student','tutor','tutor'] as $i=>$role) {
        $id=wp_insert_user(['user_login'=>"mv_msg_{$stamp}_$i",'user_pass'=>wp_generate_password(),'user_email'=>"mv_msg_{$stamp}_$i@example.invalid",'role'=>'tcs_'.$role]);
        if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
        $users[]=(int)$id;
    }
    [$student,$stranger,$tutor,$hidden]=$users;
    $profile=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$tutor,'post_title'=>'Message fixture '.$stamp],true);
    if (is_wp_error($profile)) throw new RuntimeException($profile->get_error_message());
    $profiles[]=$profile;
    msg_denied(fn()=>Messenger::thread($tutor,$student),'tutor cannot contact arbitrary student before booking or dialog');
    msg_denied(fn()=>Messenger::thread($student,$hidden),'unpublished tutor cannot be contacted');
    msg_denied(fn()=>Messenger::thread($student,$stranger),'same-role chat blocked');
    $fresh=Messenger::thread($student,$tutor);
    msg_check($fresh['messages']===[]&&$fresh['can_send'],'student can start conversation with published tutor');
    $catalog=Messenger::contacts($student,$stamp);
    msg_check($catalog['contacts']===[],'student search excludes unrelated published tutors even after opening thread');
    msg_check(Messenger::contacts($tutor)['contacts']===[],'tutor cannot see arbitrary students after profile view');
    msg_check(Messenger::timeline($student,$tutor)['entries']===[],'opening an empty thread creates no event');
    $now=Database::now();$package=Database::table('packages');$bookings=Database::table('bookings');
    // Synthetic rows in disposable DB; no wallet or ledger operations.
    msg_check($wpdb->insert($package,['student_id'=>$stranger,'tutor_id'=>$tutor,'rate_cents'=>4500,'unit_cents'=>4500,'quantity'=>2,'discount_percent'=>0,'remaining_units'=>2,'status'=>'open','created_at'=>$now,'updated_at'=>$now])===1,'package fixture');
    $packageIds[]=(int)$wpdb->insert_id;
    $contacts=Messenger::contacts($tutor)['contacts'];
    msg_check(count($contacts)===1&&$contacts[0]['id']===$stranger&&$contacts[0]['group']==='contact','package purchaser automatically appears for tutor');
    $timeline=Messenger::timeline($tutor,$stranger);
    msg_check($timeline['can_send']&&count($timeline['entries'])===1&&$timeline['entries'][0]['kind']===1&&$timeline['entries'][0]['price']==='90.00 BYN','package event and permission before first text');
    $start=gmdate('Y-m-d H:i:s',time()+86400);$end=gmdate('Y-m-d H:i:s',time()+90000);
    msg_check($wpdb->insert($bookings,['student_id'=>$student,'tutor_id'=>$tutor,'start_at'=>$start,'end_at'=>$end,'duration_minutes'=>60,'rate_cents'=>4500,'price_cents'=>4500,'booking_status'=>'scheduled','payment_status'=>'held','topic'=>'Test','request_id'=>wp_generate_uuid4(),'request_hash'=>hash('sha256',$stamp),'created_at'=>$now,'updated_at'=>$now])===1,'booking fixture');
    $bookingIds[]=(int)$wpdb->insert_id;
    $contacts=Messenger::contacts($tutor)['contacts'];
    msg_check(count($contacts)===2&&in_array($student,array_column($contacts,'id'),true),'booking automatically adds second student');
    msg_check(Messenger::timeline($tutor,$student)['entries'][0]['kind']===0,'booking creates system event before messages');
    msg_check(array_column(Messenger::contacts($student)['contacts'],'id')===[$tutor],'active booking adds tutor to student list');
    msg_check(array_column(Messenger::contacts($stranger)['contacts'],'id')===[$tutor],'active package adds tutor to student list');
    $wpdb->update($bookings,['booking_status'=>'cancelled','updated_at'=>gmdate('Y-m-d H:i:s',time()+1)],['id'=>$bookingIds[0]]);
    msg_check(array_column(Messenger::timeline($student,$tutor)['entries'],'kind')===[0,3],'booking creation and cancellation retained');
    msg_check(Messenger::contacts($student)['contacts']===[],'cancelled booking alone no longer qualifies as active contact');
    $key=wp_generate_uuid4();$body="Здравствуйте!\n<script>alert(1)</script>";
    $first=Messenger::send($student,$tutor,$body,$key);
    $retry=Messenger::send($student,$tutor,$body,$key);
    msg_check($first['id']===$retry['id'],'retry saves only one message');
    msg_denied(fn()=>Messenger::send($student,$tutor,'other text',$key),'key reuse with changed text blocked');
    msg_denied(fn()=>Messenger::send($student,$tutor,str_repeat('x',4001),wp_generate_uuid4()),'message length enforced');
    msg_check(Messenger::unread($tutor)===1&&Messenger::unread($student)===0,'incoming unread counter');
    $contacts=Messenger::contacts($tutor)['contacts'];
    msg_check(count($contacts)===2&&$contacts[0]['id']===$student&&$contacts[0]['group']==='unread','unread contact moves first without duplication');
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
    msg_check(array_column(Messenger::contacts($student)['contacts'],'id')===[$tutor],'messages retain tutor after booking cancellation');
    // Newer active service sorts above an older unread dialogue; both are unique.
    $later=gmdate('Y-m-d H:i:s',time()+60);
    msg_check($wpdb->insert($package,['student_id'=>$student,'tutor_id'=>$hidden,'rate_cents'=>4500,'unit_cents'=>4500,'quantity'=>2,'discount_percent'=>0,'remaining_units'=>2,'status'=>'open','created_at'=>$later,'updated_at'=>$later])===1,'newer package fixture');
    $packageIds[]=(int)$wpdb->insert_id;
    $studentContacts=Messenger::contacts($student)['contacts'];
    msg_check(array_column($studentContacts,'id')===[$hidden,$tutor]&&$studentContacts[1]['unread']===1,'student orders by latest event, not by unread or dialogue group');
    msg_check($wpdb->insert($package,['student_id'=>$student,'tutor_id'=>$tutor,'rate_cents'=>4500,'unit_cents'=>4500,'quantity'=>2,'discount_percent'=>0,'remaining_units'=>2,'status'=>'open','created_at'=>gmdate('Y-m-d H:i:s',time()+120),'updated_at'=>$later])===1,'package for existing conversation');
    $packageIds[]=(int)$wpdb->insert_id;
    $studentContacts=Messenger::contacts($student)['contacts'];
    msg_check(array_column($studentContacts,'id')===[$tutor,$hidden]&&$studentContacts[0]['preview']==='Обновление занятия или абонемента','new event reorders existing dialogue without duplicate');
    $wpdb->update($package,['remaining_units'=>0],['id'=>$packageIds[1]]);
    msg_check(array_column(Messenger::contacts($student)['contacts'],'id')===[$tutor],'exhausted package alone no longer qualifies');
    update_user_meta($tutor,'_tcs_suspended',1);
    msg_check(!Messenger::thread($student,$tutor)['can_send'],'suspended account receives no new messages');
    msg_denied(fn()=>Messenger::send($student,$tutor,'blocked',wp_generate_uuid4()),'server blocks sending to suspended account');
    msg_denied(fn()=>Messenger::dialogs($tutor),'suspended account cannot fetch dialogs');
    wp_set_current_user($student);
    msg_check(str_contains(Messenger::render($student),'data-mv-messenger'),'student workspace renders');
} finally {
    wp_set_current_user($actor);
    foreach ($bookingIds as $id) $wpdb->delete(Database::table('bookings'),['id'=>$id]);
    foreach ($packageIds as $id) $wpdb->delete(Database::table('packages'),['id'=>$id]);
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

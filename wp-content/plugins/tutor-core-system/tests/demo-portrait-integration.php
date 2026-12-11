<?php
/** Run only against a disposable local WordPress database. */
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES'))exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\TutorPhotos;
use TutorMarket\Profiles;
function portrait_check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label."\n";}
$user=get_user_by('login','tm_demo_tutor_01');
$profile=$user?Profiles::profileId((int)$user->ID):0;
if(!$profile||TutorPhotos::demoIndex($profile)!==0)throw new RuntimeException('Seed the demo dataset first.');
$oldMeta=get_post_meta($profile);$oldDraft=get_user_meta($user->ID,'_tcs_profile_draft',true);
$fixture=0;$ordinary=0;
try {
    portrait_check(has_action('init',[TutorPhotos::class,'syncDemoPortraits'])===70,'upgrade runs automatically on a normal visit');
    $fixture=wp_insert_attachment(['post_mime_type'=>'image/png','post_title'=>'Old uploaded portrait fixture','post_status'=>'inherit','post_author'=>1],__DIR__.'/fixtures/photo.png');
    portrait_check((bool)set_post_thumbnail($profile,$fixture),'existing installation has an uploaded photo that overrides the demo');
    delete_post_meta($profile,'_mv_demo_portrait_version');
    update_user_meta($user->ID,'_tcs_profile_draft',['values'=>['photo_id'=>$fixture,'description'=>'Keep my draft text'],'version'=>'old-version']);
    $oldRevision=Profiles::revision((int)$user->ID);
    $ordinary=wp_insert_post(['post_type'=>'tutor_profile','post_title'=>'Елена Соколова','post_status'=>'draft','post_author'=>1]);
    set_post_thumbnail($ordinary,$fixture);
    $other=get_user_by('login','tm_demo_tutor_02');$otherProfile=Profiles::profileId((int)$other->ID);$otherPhoto=get_post_thumbnail_id($otherProfile);
    TutorPhotos::syncDemoPortraits();
    $photo=(int)get_post_thumbnail_id($profile);
    portrait_check($photo>0&&$photo!==$fixture,'old uploaded portrait is replaced in the actual profile');
    portrait_check(hash_file('sha256',get_attached_file($photo))===hash_file('sha256',dirname(__DIR__).'/assets/elena-sokolova-blonde.png'),'actual media file matches the portrait committed to Git');
    portrait_check((bool)get_post($fixture)&&is_file(__DIR__.'/fixtures/photo.png'),'previous media and shared files are preserved');
    portrait_check((int)get_post_thumbnail_id($ordinary)===$fixture&&get_post_thumbnail_id($otherProfile)===$otherPhoto,'same-name ordinary tutor and other demo tutors stay unchanged');
    $draft=get_user_meta($user->ID,'_tcs_profile_draft',true);
    portrait_check($draft['values']['photo_id']===$photo&&$draft['values']['description']==='Keep my draft text','draft uses the same photo and keeps its text');
    portrait_check($oldRevision!==Profiles::revision((int)$user->ID),'stale editor cannot restore the old photo');
    portrait_check(Profiles::values((int)$user->ID,false)['photo_id']===$photo&&Profiles::values((int)$user->ID,true)['photo_id']===$photo,'published and editable profile agree');
    portrait_check(str_contains(Profiles::photoHtml($profile),'elena-sokolova-blonde'),'shared public and admin photo renderer uses the new attachment');
    $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'");
    TutorPhotos::syncDemoPortraits();
    portrait_check((int)get_post_thumbnail_id($profile)===$photo&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'")===$count,'repeated visits create no duplicate media');
    delete_post_thumbnail($profile);delete_post_meta($profile,'_mv_demo_portrait_version');TutorPhotos::syncDemoPortraits();
    portrait_check((int)get_post_thumbnail_id($profile)===$photo&&(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'")===$count,'fresh installation reuses the same repository portrait');
    set_post_thumbnail($profile,$fixture);TutorPhotos::syncDemoPortraits();
    portrait_check((int)get_post_thumbnail_id($profile)===$fixture,'completed upgrade allows later intentional photo changes');
} finally {
    foreach(['_thumbnail_id','_mv_demo_portrait_version']as$key){delete_post_meta($profile,$key);foreach($oldMeta[$key]??[]as$value)add_post_meta($profile,$key,maybe_unserialize($value));}
    if($oldDraft!=='')update_user_meta($user->ID,'_tcs_profile_draft',$oldDraft);else delete_user_meta($user->ID,'_tcs_profile_draft');
    if($ordinary)wp_delete_post($ordinary,true);
    // The attachment points at a source fixture, so remove the row without deleting that file.
    if($fixture){delete_post_meta($fixture,'_wp_attached_file');wp_delete_attachment($fixture,true);}
}

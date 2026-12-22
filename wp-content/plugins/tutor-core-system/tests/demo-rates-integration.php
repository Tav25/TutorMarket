<?php
/** Run only with an existing demo dataset in a disposable local WordPress database. */
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES'))exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\DemoData;use TutorMarket\Profiles;use TutorMarket\Finance;use TutorMarket\Database;
function rate_check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label."\n";}
function financial_snapshot(): string {global $wpdb;$rows=[];foreach(['bookings','packages','wallets','wallet_transactions','slots','requests']as$table)$rows[$table]=$wpdb->get_results('SELECT * FROM '.Database::table($table).' ORDER BY 1',ARRAY_A);return hash('sha256',serialize($rows));}
$migrationVersion=get_option(DemoData::RATE_MIGRATION_OPTION);
$saved=[];$ordinary=0;$actor=get_current_user_id();
try {
    $plan=DemoData::plan('2026-12-11 12:00:00');
    rate_check(array_column($plan['tutors'],'rate')===array_map(static fn($v)=>$v.'.00',DemoData::HOURLY_RATES),'fresh dataset uses the same affordable rates');
    rate_check(min(DemoData::HOURLY_RATES)>=30&&max(DemoData::HOURLY_RATES)<=66&&array_slice(DemoData::HOURLY_RATES,0,3)===[30,45,54],'all twelve rates are in range with the requested first three prices');
    foreach(DemoData::HOURLY_RATES as$index=>$dollars){
        $user=get_user_by('login',sprintf('tm_demo_tutor_%02d',$index+1));$profile=$user?Profiles::profileId((int)$user->ID):0;
        if(!$profile)throw new RuntimeException('Seed the demo dataset first.');
        $saved[$profile]=['user'=>(int)$user->ID,'rate'=>get_post_meta($profile,'_mv_rate_cents',true),'version'=>get_post_meta($profile,'_mv_demo_rate_version',true),'draft'=>get_user_meta($user->ID,'_tcs_profile_draft',true),'photo'=>get_post_thumbnail_id($profile)];
        update_post_meta($profile,'_mv_rate_cents',4500+$index*100);delete_post_meta($profile,'_mv_demo_rate_version');
        update_user_meta($user->ID,'_tcs_profile_draft',['values'=>['rate'=>'45.00','photo_id'=>$saved[$profile]['photo'],'description'=>'Keep this draft'],'version'=>'stale']);
    }
    $first=(int)array_key_first($saved);$firstUser=$saved[$first]['user'];$oldRevision=Profiles::revision($firstUser);
    $ordinary=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'draft','post_author'=>1,'post_title'=>'Елена Соколова']);update_post_meta($ordinary,'_mv_rate_cents',9900);
    $before=financial_snapshot();delete_option(DemoData::RATE_MIGRATION_OPTION);wp_set_current_user(0);DemoData::updateCourseworkRates();
    foreach(array_keys($saved)as$index=>$profile){
        $cents=DemoData::HOURLY_RATES[$index]*100;$user=$saved[$profile]['user'];$draft=get_user_meta($user,'_tcs_profile_draft',true);
        rate_check(Profiles::rate($profile)===number_format($cents/100,2,'.','')&&Finance::rate($user)===$cents,'profile and new booking rate agree for tutor '.($index+1));
        rate_check($draft['values']['rate']===Profiles::rate($profile)&&$draft['values']['description']==='Keep this draft'&&$draft['values']['photo_id']===$saved[$profile]['photo']&&get_post_thumbnail_id($profile)===$saved[$profile]['photo'],'draft rate updated without changing text or photo for tutor '.($index+1));
    }
    rate_check(Profiles::revision($firstUser)!==$oldRevision,'stale form cannot restore the old rate');
    rate_check(Finance::quote(Finance::rate($firstUser),5)['total']===14250,'new five-lesson package uses thirty Belarusian rubles with the existing discount');
    rate_check((int)get_post_meta($ordinary,'_mv_rate_cents',true)===9900,'unrelated same-name profile is untouched');
    rate_check(financial_snapshot()===$before,'existing bookings packages balances reserves and ledger remain unchanged');
    $draft=get_user_meta($firstUser,'_tcs_profile_draft',true);DemoData::updateCourseworkRates();
    rate_check($draft===get_user_meta($firstUser,'_tcs_profile_draft',true),'repeat visits do not rewrite completed upgrades');
    update_post_meta($first,'_mv_rate_cents',1200);DemoData::updateCourseworkRates();
    rate_check((int)get_post_meta($first,'_mv_rate_cents',true)===1200,'later intentional rate edits survive repeat visits');
} finally {
    foreach($saved as$profile=>$data){update_post_meta($profile,'_mv_rate_cents',$data['rate']);if($data['version']!=='')update_post_meta($profile,'_mv_demo_rate_version',$data['version']);else delete_post_meta($profile,'_mv_demo_rate_version');if($data['draft']!=='')update_user_meta($data['user'],'_tcs_profile_draft',$data['draft']);else delete_user_meta($data['user'],'_tcs_profile_draft');}
    if($migrationVersion===false)delete_option(DemoData::RATE_MIGRATION_OPTION);else update_option(DemoData::RATE_MIGRATION_OPTION,$migrationVersion);
    if($ordinary)wp_delete_post($ordinary,true);wp_set_current_user($actor);
}

<?php
/** Disposable local fixture, real WP query checks, and optional browser handoff. */
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES')||!getenv('MV_LANGUAGE_FIXTURE'))exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\LanguageProfiles;use TutorMarket\Profiles;use TutorMarket\AdminTeaching;
$file=getenv('MV_LANGUAGE_FIXTURE');
if(($argv[1]??'')==='cleanup'){
    $f=json_decode(file_get_contents($file),true);wp_delete_post($f['profileId'],true);
    require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($f['tutor']);unlink($file);exit;
}
function language_check($ok,$label){if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label."\n";}
wp_set_current_user(1);LanguageProfiles::seed();$stamp='languages_'.bin2hex(random_bytes(5));
$tutor=wp_insert_user(['user_login'=>$stamp,'user_email'=>$stamp.'@example.invalid','user_pass'=>wp_generate_password(),'role'=>'tcs_tutor']);
if(is_wp_error($tutor))throw new RuntimeException('Cannot create language fixture');
$post=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$tutor,'post_title'=>'Преподаватель двух языков','post_content'=>'Разговорная практика и понятные объяснения.']);
$en=(int)term_exists('Английский язык','tutor_subject')['term_id'];$es=(int)term_exists('Испанский язык','tutor_subject')['term_id'];
wp_set_object_terms($post,[$en,$es],'tutor_subject');update_post_meta($post,'_mv_adapted','1');update_post_meta($post,'_mv_rate_cents',1500);
$settings=[$en=>['levels'=>['C1','C2'],'native'=>'1'],$es=>['levels'=>['A1','A2'],'native'=>'0']];
foreach(['language_settings'=>$settings,'levels'=>['A1','A2','C1','C2'],'native'=>'1','goals'=>['conversation']]as$key=>$value)update_post_meta($post,'_mv_'.$key,$value);
// Persist cleanup information before assertions so a failed run can still be cleaned up.
$expiration=time()+3600;$token=WP_Session_Tokens::get_instance($tutor)->create($expiration);
$f=['baseURL'=>home_url('/'),'tutor'=>$tutor,'profileId'=>$post,'profile'=>get_permalink($post),'english'=>$en,'spanish'=>$es,'cookie'=>['name'=>LOGGED_IN_COOKIE,'value'=>wp_generate_auth_cookie($tutor,$expiration,'logged_in',$token),'domain'=>parse_url(home_url('/'),PHP_URL_HOST),'path'=>'/','httpOnly'=>true,'sameSite'=>'Lax']];
file_put_contents($file,wp_json_encode($f));chmod($file,0600);
foreach([[$en,'C2','1',true],[$es,'C2','',false],[$es,'A1','1',false],[$es,'A1','',true],[0,'A1','1',false]]as[$language,$level,$native,$match]){
    $_GET=['subject'=>(string)$language,'level'=>$level,'native'=>$native];$args=LanguageProfiles::query(LanguageProfiles::filters(),1);$args['fields']='ids';$q=new WP_Query($args);
    language_check(in_array($post,array_map('intval',$q->posts),true)===$match,'catalogue matches language '.$language.' / '.$level.' / native '.$native);
}
AdminTeaching::reset();$_GET=['language'=>'Испанский язык','level'=>'C2'];language_check(!in_array($tutor,AdminTeaching::teacherIds(),true),'admin filter excludes unrelated language levels');
$_GET=['language'=>'Испанский язык','level'=>'A1'];language_check(in_array($tutor,AdminTeaching::teacherIds(),true),'admin filter includes exact language and level');
$dom=new DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.Profiles::publicCard(get_post($post)));$xp=new DOMXPath($dom);
$rows=$xp->query('//div[@class="mv-language-summary"]');language_check($rows->length===2,'public card has two language groups');
foreach($rows as$row){$text=$row->textContent;if(str_contains($text,'Испанский'))language_check(str_contains($text,'A1')&&!str_contains($text,'C2')&&!str_contains($text,'Носитель'),'Spanish public row has only Spanish levels');}
$admin=AdminTeaching::card(get_userdata($tutor));
language_check(substr_count($admin,'class="mv-language-summary"')===2,'admin profile groups levels by language');
language_check(!LanguageProfiles::complete(LanguageProfiles::withSettings(['levels'=>[],'native'=>'0'],[$en,$es],[$en=>$settings[$en]])),'incomplete second language cannot pass moderation checklist');
echo "LANGUAGE QUERY CHECKS PASSED; BROWSER FIXTURE READY\n";

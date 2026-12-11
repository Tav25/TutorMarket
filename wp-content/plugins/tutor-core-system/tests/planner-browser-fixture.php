<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=getenv('MV_TEST_WP_ROOT');$file=getenv('MV_CALENDAR_FIXTURE');
if(!$root||!$file||!getenv('MV_TEST_ALLOW_FIXTURES')){fwrite(STDERR,"Set MV_TEST_WP_ROOT, MV_CALENDAR_FIXTURE and MV_TEST_ALLOW_FIXTURES for a disposable local installation.\n");exit(2);}
require rtrim($root,'/').'/wp-load.php';
if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\Database;use TutorMarket\Finance;use TutorMarket\LanguageProfiles;
wp_set_current_user(1);$stamp='cal_'.uniqid();$ids=[];
foreach(['student','tutor']as$role){$id=wp_insert_user(['user_login'=>$stamp.'_'.$role,'user_pass'=>'123456','display_name'=>$role==='tutor'?'Анна Соколова':'Александр','user_email'=>$stamp.'_'.$role.'@example.invalid','role'=>'tcs_'.$role]);if(is_wp_error($id))throw new RuntimeException('User fixture');$ids[$role]=$id;Database::ensureWallet($id);}
$t=$ids['tutor'];$s=$ids['student'];$spec=LanguageProfiles::demo(0);$profile=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$t,'post_title'=>'Анна Соколова','post_content'=>$spec['description']]);
wp_set_object_terms($profile,[(int)term_exists('Английский язык','tutor_subject')['term_id']],'tutor_subject');update_post_meta($profile,'_mv_rate_cents',2000);update_post_meta($profile,'_mv_adapted','1');
foreach(LanguageProfiles::FIELDS as$key)update_post_meta($profile,'_mv_'.$key,$spec[$key]);
$zone=new DateTimeZone('Europe/Minsk');$base=new DateTimeImmutable('tomorrow 00:00:00',$zone);$free=[];
foreach([0,1,3,7,9,14,20,28]as$day)foreach([13,14,17]as$hour){$start=$base->modify('+'.$day.' days')->setTime($hour,0)->getTimestamp();$free[]=Finance::insert(Database::table('slots'),['tutor_id'=>$t,'start_at'=>gmdate('Y-m-d H:i:s',$start),'end_at'=>gmdate('Y-m-d H:i:s',$start+3600),'status'=>'free','created_at'=>Database::now()]);}
wp_set_current_user($s);Finance::topup($s,30000,'planner-fixture');$b=Finance::book($s,$free[2],1,0,'Подготовка к поездке: разговорная практика','planner-fixture-book')['booking'];
$other=wp_insert_user(['user_login'=>$stamp.'_other_tutor','user_pass'=>'123456','display_name'=>'Другой преподаватель','user_email'=>$stamp.'_other@example.invalid','role'=>'tcs_tutor']);
if(is_wp_error($other))throw new RuntimeException('Other tutor fixture');
$otherProfile=wp_insert_post(['post_type'=>'tutor_profile','post_status'=>'publish','post_author'=>$other,'post_title'=>'Другой преподаватель','post_content'=>$spec['description']]);
wp_set_object_terms($otherProfile,[(int)term_exists('Английский язык','tutor_subject')['term_id']],'tutor_subject');update_post_meta($otherProfile,'_mv_rate_cents',1500);update_post_meta($otherProfile,'_mv_adapted','1');
foreach(LanguageProfiles::FIELDS as$key)update_post_meta($otherProfile,'_mv_'.$key,$spec[$key]);
foreach([13,14,17]as$hour){$start=$base->setTime($hour,0)->getTimestamp();Finance::insert(Database::table('slots'),['tutor_id'=>$other,'start_at'=>gmdate('Y-m-d H:i:s',$start),'end_at'=>gmdate('Y-m-d H:i:s',$start+3600),'status'=>'free','created_at'=>Database::now()]);}
$out=['baseURL'=>home_url('/'),'student'=>$s,'tutor'=>$t,'profile'=>get_permalink($profile),'otherProfile'=>get_permalink($otherProfile),'date'=>$base->format('Y-m-d'),'booking'=>$b];
foreach(['student'=>$s,'tutor'=>$t,'admin'=>1]as$key=>$id){$expiration=time()+7200;$token=WP_Session_Tokens::get_instance($id)->create($expiration);$out[$key.'_cookie']=['name'=>LOGGED_IN_COOKIE,'value'=>wp_generate_auth_cookie($id,$expiration,'logged_in',$token),'domain'=>parse_url(home_url('/'),PHP_URL_HOST),'path'=>'/','httpOnly'=>true,'sameSite'=>'Lax'];}
$fixtureOutput=getenv('MV_CALENDAR_FIXTURE');
if(file_put_contents($fixtureOutput,json_encode($out))===false)throw new RuntimeException('Cannot write fixture JSON');
chmod($fixtureOutput,0600);echo "Calendar browser fixtures ready\n";

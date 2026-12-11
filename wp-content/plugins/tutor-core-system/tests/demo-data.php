<?php
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES')){fwrite(STDERR,"Set MV_TEST_WP_ROOT and MV_TEST_ALLOW_FIXTURES for a disposable local WordPress.\n");exit(2);}
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\DemoData;use TutorMarket\Finance;use TutorMarket\Database;
function check_demo($ok,$label){if(!$ok||!Finance::reconcile()['ok'])throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label."\n";}
wp_set_current_user(1);$previous=get_option(DemoData::OPTION);$before=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
$result=DemoData::create();$batch=get_option(DemoData::OPTION);check_demo($batch['summary']['students']===50&&$batch['summary']['tutors']===12,'demo has fifty students and twelve language tutors');
check_demo(count($batch['users'])===62&&count($batch['profiles'])===12,'demo identities and profiles match manifest');
\TutorMarket\TutorPhotos::syncDemoPortraits();
foreach($batch['profiles']as$index=>$id){$photo=get_post_thumbnail_id($id);if($index===0){if(!$photo||!str_contains(\TutorMarket\Profiles::photoHtml($id),'elena-sokolova-blonde'))throw new RuntimeException('Managed Elena portrait missing');}elseif($photo||!str_contains(\TutorMarket\Profiles::photoHtml($id),'mv-demo-portrait'))throw new RuntimeException('Raster demo portrait missing');if(!get_post_meta($id,'_mv_rate_cents',true))throw new RuntimeException('USD rate missing');}
check_demo(true,'demo profiles have integer USD rates and the expected raster portraits');
$after=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");DemoData::create();check_demo((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}")===$after,'repeat import adds no accounts or money');
check_demo(wp_check_password('123456',get_userdata($batch['users'][0])->user_pass),'coursework password retained');
if(!$previous){DemoData::remove();check_demo((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}")===$before&&!get_option(DemoData::OPTION),'cleanup removes only untouched demo manifest');DemoData::create();$batch=get_option(DemoData::OPTION);}
$student=$batch['users'][0];wp_set_current_user($student);Finance::topup($student,100,'demo-test-activity');wp_set_current_user(1);
try{DemoData::remove();throw new RuntimeException('Cleanup should fail');}catch(RuntimeException $e){if($e->getMessage()==='Cleanup should fail')throw $e;check_demo((bool)get_userdata($student),'new demo activity blocks destructive cleanup');}
echo "DEMO DATABASE CHECKS PASSED\n";

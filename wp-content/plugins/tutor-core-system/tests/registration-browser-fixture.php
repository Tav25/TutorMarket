<?php
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES')||!getenv('MV_REGISTRATION_FIXTURE'))exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if(wp_get_environment_type()!=='local')exit(2);
use TutorMarket\Auth;
$stamp='registration_'.bin2hex(random_bytes(5));
$id=wp_insert_user(['user_login'=>$stamp.'_existing','user_email'=>$stamp.'@example.invalid','user_pass'=>wp_generate_password(),'role'=>'tcs_tutor']);
if(is_wp_error($id))throw new RuntimeException('Cannot create registration fixture');
$nickname='teacher_'.bin2hex(random_bytes(4));update_user_meta($id,'_tcs_meetings',['telegram'=>'https://t.me/'.$nickname]);
$values=['login'=>$stamp.'_new','email'=>$stamp.'_new@example.invalid','role'=>'student','telegram_nick'=>''];
foreach([6,12]as$length)if(Auth::registrationErrors($values,str_repeat('x',$length)))throw new RuntimeException('Valid password boundary rejected');
foreach([0,5,13]as$length)if(!isset(Auth::registrationErrors($values,str_repeat('x',$length))['password']))throw new RuntimeException('Invalid password boundary accepted');
if(!isset(Auth::registrationErrors(array_replace($values,['email'=>'bad@@example.invalid']),'123456')['email']))throw new RuntimeException('Invalid raw email accepted');
if(isset(Auth::registrationErrors(array_replace($values,['telegram_nick'=>'not valid']),'123456')['telegram_nick']))throw new RuntimeException('Student Telegram should be ignored');
$out=['baseURL'=>home_url('/'),'stamp'=>$stamp,'existingLogin'=>$stamp.'_existing','existingEmail'=>$stamp.'@example.invalid','existingNickname'=>$nickname];
file_put_contents(getenv('MV_REGISTRATION_FIXTURE'),wp_json_encode($out));
echo "PASS: registration server validation and password boundaries\n";

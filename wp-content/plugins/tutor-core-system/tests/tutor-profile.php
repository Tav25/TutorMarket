<?php
// Isolated profile/photo tests share the theme's WordPress fixtures; no real DB is opened.
require dirname(__DIR__,3).'/themes/tutor-market-theme/tests/theme.php';
use TutorMarket\Profiles;
use TutorMarket\TutorPhotos;
use TutorMarket\TutorDashboard;
function profileRequest($actor,$values,$intent='submit',$revision=null){
    $GLOBALS['actor']=$actor;
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=$values+['intent'=>$intent,'revision'=>$revision??Profiles::revision($actor),'_wpnonce'=>'test-nonce'];
    try{Profiles::save();}catch(JsonResult $r){return $r;}
}
fixture(3000,'attachment','owner-photo','Фото', '',99);
fixture(3001,'attachment','my-photo','Моё фото','',10);
fixture(3002,'attachment','other-photo','Чужое фото','',11);
update_post_meta(3001,'_tcs_tutor_photo_owner',10);update_post_meta(3002,'_tcs_tutor_photo_owner',11);
set_post_thumbnail(201,3000);
$values=['title'=>'Имя преподавателя','description'=>"Понятные объяснения и практика.\nВопросы можно задавать.",'education'=>'Университет, специальность «Математика»','experience'=>'0','rate'=>'45.50','subjects'=>[1,2],'photo_id'=>'3001','google_meet'=>'','zoom'=>'','telegram'=>''];
$invalid=$values;$invalid['photo_id']='3002';
check(isset(Profiles::validatePayload($invalid,true,10)['errors']['photo_id']),'foreign photo rejected');
check(TutorPhotos::owns(3000,10,201),'previous approved photo preserved even when uploaded by owner');
$invalid=$values;$invalid['experience']='2.5';check(isset(Profiles::validatePayload($invalid,true,10)['errors']['experience']),'fractional experience rejected');
$invalid=$values;$invalid['experience']='81';check(isset(Profiles::validatePayload($invalid,true,10)['errors']['experience']),'experience upper bound enforced');
$empty=['title'=>'','description'=>'','rate'=>'','subjects'=>[],'photo_id'=>'0'];
check(!Profiles::validatePayload($empty,false,10)['errors'],'partial draft is valid');
check(count(Profiles::validatePayload($empty,true,10)['errors'])===4,'submission requires name description subjects and rate');
$before=serialize(get_post(201));$beforeRate=get_post_meta(201,'_tcs_rate');
$r=profileRequest(10,$values,'draft');check($r->success,'draft saves');
check(serialize(get_post(201))===$before&&get_post_meta(201,'_tcs_rate')===$beforeRate&&get_post_thumbnail_id(201)===3000,'draft leaves public profile and photo untouched');
check(Profiles::values(10)['photo_id']===3001&&Profiles::values(10)['education']===$values['education'],'draft values restored in editor');
$stale=Profiles::revision(10);
$next=$values;$next['education']='Новые сведения';
$r=profileRequest(10,$next,'draft');check($r->success,'new draft saves');
$r=profileRequest(10,$values,'submit',$stale);check(!$r->success,'stale tab cannot overwrite draft');
$GLOBALS['valid_nonce']=false;$r=profileRequest(10,$next,'draft');check(!$r->success&&$r->status===403,'profile requires nonce');$GLOBALS['valid_nonce']=true;
$r=profileRequest(20,$next,'submit');check(!$r->success&&$r->status===403,'student cannot write tutor profile');
$prior=serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]);
$GLOBALS['fail_meta']='_tcs_education';
$r=profileRequest(10,$next,'submit');check(!$r->success,'metadata failure reported');
check(serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']])===$prior,'failed submit restores published data and draft');
$GLOBALS['fail_meta']='';
$r=profileRequest(10,$next,'submit');check($r->success&&get_post(201)->post_status==='pending','submission enters moderation');
check(get_post_thumbnail_id(201)===3001&&get_post_meta(201,'_tcs_education')==='Новые сведения'&&get_post_meta(201,'_tcs_experience')==='0','photo education and zero years saved');
check(!get_user_meta(10,'_tcs_profile_draft'),'successful submission clears private draft');
$oldRevision=Profiles::revision(10);get_post(201)->post_status='publish';
$r=profileRequest(10,$next,'draft',$oldRevision);check(!$r->success,'moderation change invalidates stale form');
$removed=$next;$removed['photo_id']='0';
$r=profileRequest(10,$removed,'draft');check($r->success&&get_post_thumbnail_id(201)===3001,'draft removal does not change public photo');
$r=profileRequest(10,$removed,'submit');check($r->success&&get_post_thumbnail_id(201)===0,'submitted removal detaches photo');
check((bool)get_post(3001),'photo removal never deletes a media attachment used elsewhere');
$valid=__DIR__.'/fixtures/photo.png';$small=__DIR__.'/fixtures/small.png';
TutorPhotos::validate(['name'=>'portrait.png','tmp_name'=>$valid,'error'=>UPLOAD_ERR_OK]);check(true,'valid PNG and dimensions accepted');
try{TutorPhotos::validate(['name'=>'portrait.php','tmp_name'=>$valid,'error'=>UPLOAD_ERR_OK]);check(false,'bad extension');}catch(RuntimeException $e){check(true,'executable extension rejected');}
try{TutorPhotos::validate(['name'=>'portrait.jpg','tmp_name'=>$valid,'error'=>UPLOAD_ERR_OK]);check(false,'wrong mime');}catch(RuntimeException $e){check(true,'extension and real MIME must match');}
try{TutorPhotos::validate(['name'=>'small.png','tmp_name'=>$small,'error'=>UPLOAD_ERR_OK]);check(false,'small photo');}catch(RuntimeException $e){check(true,'too-small image rejected');}
try{TutorPhotos::validate(['name'=>'portrait.png','tmp_name'=>$valid,'error'=>UPLOAD_ERR_INI_SIZE]);check(false,'upload size');}catch(RuntimeException $e){check(true,'PHP upload failure rejected');}
$large=tempnam(sys_get_temp_dir(),'tutor-large-');file_put_contents($large,str_repeat('x',2097153));
try{TutorPhotos::validate(['name'=>'large.png','tmp_name'=>$large,'error'=>UPLOAD_ERR_OK]);check(false,'oversize');}catch(RuntimeException $e){check(true,'file over two MB rejected');}finally{unlink($large);}
$GLOBALS['actor']=20;$_SERVER['REQUEST_METHOD']='POST';
try{TutorPhotos::upload();}catch(JsonResult $r){check(!$r->success&&$r->status===403,'student cannot upload tutor photo');}
$GLOBALS['actor']=10;$_FILES=['photo'=>['name'=>'portrait.png','tmp_name'=>$valid,'error'=>UPLOAD_ERR_OK]];
try{TutorPhotos::upload();}catch(JsonResult $r){check(!$r->success,'non-HTTP local path cannot be uploaded');}
$_FILES=[];
$GLOBALS['actor']=20;check(str_contains(TutorDashboard::render(10),'Нет доступа'),'tutor overview cannot read another account');
$GLOBALS['actor']=10;
$final=$next;$final['photo_id']='3001';$r=profileRequest(10,$final,'submit');check($r->success,'profile with photo ready for preview fixtures');
foreach(['overview','profile','schedule','lessons','finance']as $tab)renderPreview('tutor-'.$tab,'page.php',get_post(3),10,['tutor_tab'=>$tab]);
$html=file_get_contents($GLOBALS['preview'].'/tutor-profile.html');
check(str_contains($html,'enctype="multipart/form-data"')&&str_contains($html,'name="education"')&&str_contains($html,'name="experience"'),'full editor renders');
check(str_contains($html,'Сохранить черновик')&&str_contains($html,'Отправить на модерацию')&&str_contains($html,'Предпросмотр'),'editor has distinct actions');
check(str_contains($html,'Ученики')===false,'unfinished students section is not a dead navigation item');
$slots=file_get_contents($GLOBALS['preview'].'/tutor-schedule.html');$lessons=file_get_contents($GLOBALS['preview'].'/tutor-lessons.html');
check(str_contains($slots,'Добавить свободный час')&&!str_contains($slots,'Оценка занятия'),'schedule contains slots without duplicate lesson list');
check(!str_contains($lessons,'Добавить свободный час')&&str_contains($lessons,'Оценка занятия'),'lessons are separated from slots');
get_post(201)->post_status='publish';
renderPreview('profile-photo','single-tutor_profile.php',get_post(201),20);
renderPreview('catalog-photo','page.php',get_post(4));
renderPreview('home-photo','front-page.php',get_post(1));
check(str_contains(file_get_contents($GLOBALS['preview'].'/profile-photo.html'),'Новые сведения'),'public profile shows education');
check(str_contains(file_get_contents($GLOBALS['preview'].'/catalog-photo.html'),'tcs-profile-thumbnail'),'catalog renders uploaded photo');
echo "PASS: tutor step one completed\n";

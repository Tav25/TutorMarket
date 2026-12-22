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
$values=['title'=>'Имя преподавателя','about'=>"Преподаю с 2015 года.\nПомогаю уверенно говорить.",'description'=>"Понятные объяснения и практика.\nВопросы можно задавать.",'education'=>'Университет, специальность «Математика»','experience'=>'0','rate'=>'45.50','subjects'=>[2],'levels'=>['A1','B1'],'goals'=>['conversation','travel'],'native'=>'1','certificates'=>'TESOL — учебный пример','certificate_url'=>'https://example.com/certificate.png','video'=>'https://youtu.be/abcdefghijk','photo_id'=>'3001','google_meet'=>'','zoom'=>'','telegram'=>'@Fixture_Tutor'];
$invalid=$values;$invalid['photo_id']='3002';
check(isset(Profiles::validatePayload($invalid,true,10)['errors']['photo_id']),'foreign photo rejected');
check(TutorPhotos::owns(3000,10,201),'previous approved photo preserved even when uploaded by owner');
$invalid=$values;$invalid['experience']='2.5';check(isset(Profiles::validatePayload($invalid,true,10)['errors']['experience']),'fractional experience rejected');
$invalid=$values;$invalid['experience']='81';check(isset(Profiles::validatePayload($invalid,true,10)['errors']['experience']),'experience upper bound enforced');
foreach ([false,true] as $submit) {
    $telegram=Profiles::validatePayload($values,$submit,10);
    check(!isset($telegram['errors']['telegram'])&&$telegram['values']['links']['telegram']==='https://t.me/fixture_tutor','Telegram handle normalized for draft and submission');
}
foreach (['@abc','@valid_name/path','@bad name','https://t.me.evil.test/fixture_tutor','http://t.me/fixture_tutor'] as $badTelegram) {
    $invalid=$values;$invalid['telegram']=$badTelegram;
    check(isset(Profiles::validatePayload($invalid,true,10)['errors']['telegram']),'invalid Telegram address rejected: '.$badTelegram);
}
foreach (['','https://t.me/Valid_Name','https://t.me/+InviteCode'] as $existingTelegram) {
    $validTelegram=$values;$validTelegram['telegram']=$existingTelegram;$result=Profiles::validatePayload($validTelegram,true,10);
    check(!isset($result['errors']['telegram'])&&$result['values']['links']['telegram']===$existingTelegram,'existing Telegram URL or empty field remains valid');
}

$limit=$values;$limit['about']=str_repeat('я',1500);
check(!isset(Profiles::validatePayload($limit,true,10)['errors']['about']),'1500 Cyrillic biography characters accepted');
$limit['about'].='я';
check(isset(Profiles::validatePayload($limit,true,10)['errors']['about'])&&isset(Profiles::validatePayload($limit,false,10)['errors']['about']),'biography length enforced on submit and draft');
$oldCard=Profiles::publicCard(get_post(201));
check(str_contains($oldCard,'Помогаю разобраться'),'legacy catalogue excerpt remains without biography');

$empty=['title'=>'','description'=>'','rate'=>'','subjects'=>[],'photo_id'=>'0'];
check(!Profiles::validatePayload($empty,false,10)['errors'],'partial draft is valid');
check(count(Profiles::validatePayload($empty,true,10)['errors'])===6,'submission requires name description language rate levels and goals');
$before=serialize(get_post(201));$beforeRate=get_post_meta(201,'_mv_rate_cents');$beforeLinks=get_user_meta(10,'_tcs_meetings',true);
$r=profileRequest(10,$values,'draft');check($r->success,'draft saves');
check(serialize(get_post(201))===$before&&get_post_meta(201,'_mv_rate_cents')===$beforeRate&&get_post_thumbnail_id(201)===3000,'draft leaves public profile and photo untouched');
check(Profiles::values(10)['photo_id']===3001&&Profiles::values(10)['education']===$values['education']&&Profiles::values(10)['about']===$values['about'],'draft values restored in editor');
check(get_post_meta(201,'_tcs_about',true)===''&&!str_contains(Profiles::publicCard(get_post(201)),'Преподаю с 2015 года'),'private biography draft is not public');
check(Profiles::values(10)['links']['telegram']==='https://t.me/fixture_tutor'&&get_user_meta(10,'_tcs_meetings',true)===$beforeLinks,'normalized Telegram draft is private');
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
check(get_user_meta(10,'_tcs_meetings',true)['telegram']==='https://t.me/fixture_tutor','submitted handle stored as clickable URL');
check(get_post_meta(201,'_tcs_about',true)===$next['about']&&get_post(201)->post_content===$next['description'],'biography and lesson format stored independently');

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
check(substr_count($html,'name="rate"')===1&&substr_count($html,'<fieldset data-field="subjects">')===1&&substr_count($html,'Языки, уровни и стоимость')===1&&!str_contains($html,'<h3>Языки и обучение</h3>'),'language selection and hourly rate occur once in one teaching section');
check(str_contains($html,'Сохранить черновик')&&str_contains($html,'Отправить на модерацию')&&str_contains($html,'Предпросмотр'),'editor has distinct actions');
check(substr_count($html,'id="tcs-account-security"')===1&&str_contains($html,'href="'.esc_url(wp_lostpassword_url()).'">Изменить пароль →</a>'),'tutor profile links to standard password reset exactly once');
check(strpos($html,'id="tcs-account-security"')>strpos($html,'</form>',strpos($html,'id="tcs-profile-form"')),'account security is outside the profile edit form');
foreach (['overview','schedule','lessons','finance'] as $tab) check(!str_contains(file_get_contents($GLOBALS['preview'].'/tutor-'.$tab.'.html'),'id="tcs-account-security"'),'password block is specific to tutor profile: '.$tab);
check(str_contains($html,'Ученики')===false,'unfinished students section is not a dead navigation item');
$slots=file_get_contents($GLOBALS['preview'].'/tutor-schedule.html');$lessons=file_get_contents($GLOBALS['preview'].'/tutor-lessons.html');
check(str_contains($slots,'Добавить свободный час')&&!str_contains($slots,'Оценка ученика:'),'schedule contains slots without duplicate lesson list');
check(!str_contains($lessons,'Добавить свободный час')&&str_contains($lessons,'Оценка ученика:'),'lessons are separated from slots');
get_post(201)->post_status='publish';
renderPreview('profile-photo','single-tutor_profile.php',get_post(201),20);
renderPreview('catalog-photo','page.php',get_post(4));
renderPreview('home-photo','front-page.php',get_post(1));
check(str_contains(file_get_contents($GLOBALS['preview'].'/profile-photo.html'),'Новые сведения'),'public profile shows education');
$publishedCard=Profiles::publicCard(get_post(201));
check(str_contains($publishedCard,'Преподаю с 2015 года')&&!str_contains($publishedCard,'Понятные объяснения'),'catalogue uses biography rather than lesson format');
$publishedProfile=file_get_contents($GLOBALS['preview'].'/profile-photo.html');
check(str_contains($publishedProfile,'Преподаю с 2015 года')&&str_contains($publishedProfile,'Формат занятий')&&str_contains($publishedProfile,'Понятные объяснения'),'public profile shows both independent fields');
check(str_contains(file_get_contents($GLOBALS['preview'].'/catalog-photo.html'),'tm-avatar-photo'),'catalog renders uploaded photo');
echo "PASS: tutor step one completed\n";

// Language profile acceptance cases from the corrected explanatory note.
use TutorMarket\LanguageProfiles;
$bad=$next;$bad['levels']=['C3'];check(isset(Profiles::validatePayload($bad,true,10)['errors']['levels']),'unknown CEFR level rejected');
$bad['levels']=[['A1']];check(isset(Profiles::validatePayload($bad,true,10)['errors']['levels']),'nested level payload rejected');
$bad=$next;$bad['subjects']=[1];check(isset(Profiles::validatePayload($bad,true,10)['errors']['subjects']),'school subject cannot be submitted as language');
$bad=$next;$bad['video']='https://youtube.com.evil.test/watch?v=abcdefghijk';check(isset(Profiles::validatePayload($bad,true,10)['errors']['video']),'lookalike video host rejected');
$bad=$next;$bad['certificate_url']='javascript:alert(1)';check(isset(Profiles::validatePayload($bad,true,10)['errors']['certificate_url']),'unsafe certificate link rejected');
check(LanguageProfiles::video('https://youtu.be/abcdefghijk')['embed']==='https://www.youtube-nocookie.com/embed/abcdefghijk','YouTube link becomes restricted embed');
check(!isset(LanguageProfiles::video('https://www.tiktok.com/@teacher/video/123456789')['embed']),'TikTok remains external link');
check(LanguageProfiles::nickname('@My_Teacher')===LanguageProfiles::nickname('https://t.me/my_teacher'),'messenger nickname normalized');
update_user_meta(99,'_tcs_meetings',['telegram'=>'https://t.me/my_teacher']);
try{LanguageProfiles::assertNickname('my_teacher',10);check(false,'duplicate nickname');}catch(RuntimeException $e){check(true,'duplicate normalized nickname rejected');}
delete_user_meta(99,'_tcs_meetings');
get_post(201)->post_status='publish';$state=LanguageProfiles::values(201);
$private='https://meet.google.com/abc-defg-hij';update_user_meta(10,'_tcs_meetings',['google_meet'=>$private]);
check(!str_contains(LanguageProfiles::details(201,true),$private),'public language fields never include private contacts');
$r=profileRequest(10,[],'hide');check($r->success&&get_post(201)->post_status==='draft','tutor hides own profile without deleting account');
check(LanguageProfiles::values(201)===$state&&get_userdata(10)!==false,'hiding retains profile data and tutor account');
$r=profileRequest(10,$next,'submit');check($r->success&&get_post(201)->post_status==='pending','hidden profile can be resubmitted for moderation');
$_GET=['subject'=>'2','level'=>'B1','goal'=>'travel','native'=>'1','min_price'=>'20','max_price'=>'60'];
$args=LanguageProfiles::query(LanguageProfiles::filters(),2);
check($args['paged']===2&&count($args['meta_query'])===4&&isset($args['post__in'])&&$args['tax_query'][0]['terms']===[2],'combined filters apply before pagination');
$_GET=['subject'=>'1'];$args=LanguageProfiles::query(LanguageProfiles::filters(),1);check($args['tax_query'][0]['terms']===[0],'old subject filter cannot expose non-language profiles');
$_GET=['rating'=>'4.5'];$GLOBALS['rating_authors']=[10];$args=LanguageProfiles::query(LanguageProfiles::filters(),1);check($args['author__in']===[10],'rating restricts authors before pagination');
$GLOBALS['rating_authors']=[];$args=LanguageProfiles::query(LanguageProfiles::filters(),1);check($args['author__in']===[0],'no rating matches returns no authors');
// Two-language settings must survive drafts and submission without leaking levels/native flags.
$GLOBALS['terms'][]=(object)['term_id'=>50,'name'=>'Испанский язык'];
$multi=$next;$multi['subjects']=[2,50];unset($multi['levels'],$multi['native']);
$multi['language_settings_present']='1';
$multi['language_settings']=[2=>['levels'=>['C1','C2'],'native'=>'1'],50=>['levels'=>['A1','A2'],'native'=>'0']];
$oldPublic=LanguageProfiles::values(201);
$r=profileRequest(10,$multi,'draft');check($r->success,'two-language draft saves');
check(Profiles::values(10)['language_settings']===$multi['language_settings'],'draft restores each language independently');
check(LanguageProfiles::values(201)===$oldPublic,'private language draft leaves public settings unchanged');
$mapSnapshot=serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]);$GLOBALS['fail_meta']='_mv_language_settings';
$r=profileRequest(10,$multi,'submit');check(!$r->success&&serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']])===$mapSnapshot,'failed language map write rolls back entire submission and keeps draft');$GLOBALS['fail_meta']='';
$r=profileRequest(10,$multi,'submit');check($r->success,'two-language profile enters moderation');
check(get_post_meta(201,'_mv_language_settings',true)===$multi['language_settings'],'canonical per-language settings persist');
check(LanguageProfiles::matchesLanguage(201,2,'C2',true)&&!LanguageProfiles::matchesLanguage(201,50,'C2')&&!LanguageProfiles::matchesLanguage(201,50,'A1',true),'levels and native flags match the same language');
$bad=$multi;$bad['language_settings'][50]['levels']=[];check(isset(Profiles::validatePayload($bad,true,10)['errors']['language_settings.50']),'every selected language needs a level on submit');
check(!Profiles::validatePayload($bad,false,10)['errors'],'incomplete language levels may be saved as draft');
$bad=$multi;$bad['language_settings'][99]=['levels'=>['A1']];check(isset(Profiles::validatePayload($bad,true,10)['errors']['language_settings']),'unselected language settings rejected');
foreach([['C3'],[['A1']]] as $invalidLevels){$bad=$multi;$bad['language_settings'][50]['levels']=$invalidLevels;check(isset(Profiles::validatePayload($bad,true,10)['errors']['language_settings.50']),'invalid per-language level rejected');}
$bad=$multi;$bad['language_settings'][50]['native']=['1'];check(isset(Profiles::validatePayload($bad,true,10)['errors']['language_settings.50']),'nested native value rejected');
$single=$multi;$single['subjects']=[50];$single['language_settings']=[50=>$multi['language_settings'][50]];
$r=profileRequest(10,$single,'submit');check($r->success&&array_keys(LanguageProfiles::values(201)['language_settings'])===[50],'removed language does not retain settings in saved profile');
update_user_meta(10,'_tcs_profile_draft',['values'=>['subjects'=>[2],'levels'=>['B1'],'native'=>'1']]);
check(Profiles::values(10)['language_settings']===[2=>['levels'=>['B1'],'native'=>'1']],'legacy draft converted from draft subjects rather than published settings');
delete_user_meta(10,'_tcs_profile_draft');
$legacy=LanguageProfiles::withSettings(['levels'=>['B1'],'native'=>'1'],[2,50]);
check($legacy['legacy_native']&&$legacy['language_settings'][2]['levels']===['B1']&&$legacy['language_settings'][50]['native']==='0','legacy levels preserved without assigning ambiguous native status to every language');
unset($GLOBALS['postmeta'][201]['_mv_language_settings']);
$_GET=[];$GLOBALS['actor']=99;LanguageProfiles::seed();
$beforeIds=array_keys($GLOBALS['users']);unset($GLOBALS['postmeta'][201]['_mv_adapted']);LanguageProfiles::adaptLegacy();
check(str_starts_with(get_post(201)->post_content,'Английский язык')&&$GLOBALS['profile_terms'][201] === [2],'legacy profile is rewritten as language teacher');
check($beforeIds===array_keys($GLOBALS['users']),'language adaptation preserves account identities');
$adapted=serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]);LanguageProfiles::adaptLegacy();check($adapted===serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]),'repeat language adaptation leaves profiles unchanged');
// Save useful, fully populated visual fixtures.
get_post(201)->post_status='publish';
renderPreview('language-catalog','page.php',get_post(4));
renderPreview('language-profile','single-tutor_profile.php',get_post(201));
renderPreview('language-editor','page.php',get_post(3),10,['tutor_tab'=>'profile']);

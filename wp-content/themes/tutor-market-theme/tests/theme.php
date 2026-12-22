<?php
// Isolated tests and previews. This script never loads wp-load.php or a live database.
namespace {
define('ABSPATH','/');define('OBJECT','OBJECT');define('TutorMarket\VERSION','0.12.0');
#[\AllowDynamicProperties] class WP_Post {}
class WP_User {public string $user_email;function __construct(public int $ID,public array $roles,public string $display_name){$this->user_email='user'.$ID.'@example.invalid';}}
class WP_Error {}
class JsonResult extends \Exception {function __construct(public bool $success,public array $data,public int $status=200){parent::__construct();}}
$GLOBALS['actor']=0;$GLOBALS['meta']=[];$GLOBALS['postmeta']=[];$GLOBALS['options']=[];$GLOBALS['filters']=[];$GLOBALS['actions']=[];$GLOBALS['posts']=[];$GLOBALS['nextid']=1000;
$GLOBALS['users']=[99=>new WP_User(99,['administrator'],'Владелец'),20=>new WP_User(20,['tcs_student'],'Учебный ученик'),10=>new WP_User(10,['tcs_tutor'],'Учебный преподаватель')];
$GLOBALS['terms']=[(object)['term_id'=>1,'name'=>'Математика'],(object)['term_id'=>2,'name'=>'Английский язык'],(object)['term_id'=>3,'name'=>'Физика'],(object)['term_id'=>4,'name'=>'Информатика']];
function fixture($id,$type,$slug,$title,$content='',$author=99) {$p=new WP_Post;foreach(['ID'=>$id,'post_type'=>$type,'post_name'=>$slug,'post_title'=>$title,'post_content'=>$content,'post_excerpt'=>'','post_author'=>$author,'post_status'=>'publish','post_date'=>'2026-12-02 12:00:00','post_modified_gmt'=>'2026-12-02 12:00:00']as $k=>$v)$p->$k=$v;$GLOBALS['posts'][$id]=$p;return $p;}
fixture(1,'page','login','Вход','[tcs_login]');fixture(2,'page','register','Регистрация','[tcs_register]');fixture(3,'page','dashboard','Личный кабинет','[tcs_dashboard]');fixture(4,'page','tutors','Репетиторы','[tcs_catalog]');
for($i=0;$i<3;$i++) {$id=201+$i;fixture($id,'tutor_profile','teacher-'.$id,'Учебный преподаватель '.($i+1),'Помогаю разобраться в теме и спокойно перейти к практике. На занятиях обсуждаем вопросы и разбираем задачи.',10+$i);$GLOBALS['postmeta'][$id]['_mv_rate_cents']=(45+$i*5)*100;$GLOBALS['users'][10+$i]=new WP_User(10+$i,['tcs_tutor'],'Учебный преподаватель '.($i+1));}
function add_action($tag,$fn,...$args){$GLOBALS['actions'][$tag][]=$fn;}
function add_filter($tag,$fn,...$args){$GLOBALS['filters'][$tag][]=$fn;}
function is_admin(){return (bool)($GLOBALS['is_admin']??false);}
function wp_html_split($html){return preg_split('~(<[^>]*>)~u',$html,-1,PREG_SPLIT_DELIM_CAPTURE);}
function add_shortcode(...$args){}
function shortcode_exists($tag){return $tag==='tcs_dashboard';}
function add_theme_support(...$args){}
function get_current_user_id(){return $GLOBALS['actor'];}
function get_userdata($id){return $GLOBALS['users'][(int)$id]??false;}
function wp_get_current_user(){return get_userdata($GLOBALS['actor'])?:new WP_User(0,[],'');}
function is_user_logged_in(){return $GLOBALS['actor']!==0;}
function user_can($user,$cap){$u=$user instanceof WP_User?$user:get_userdata($user);return $u&&in_array('administrator',$u->roles,true);}
function current_user_can($cap){return user_can($GLOBALS['actor'],$cap);}
function get_users($args){return [99];}
function get_user_meta($id,$key,...$args){return $GLOBALS['meta'][$id][$key]??'';}
function get_post_meta($id,$key,...$args){return $GLOBALS['postmeta'][$id][$key]??'';}
function update_post_meta($id,$key,$value){if(($GLOBALS['fail_meta']??'')===$key)return false;$GLOBALS['postmeta'][$id][$key]=$value;return true;}
function update_user_meta($id,$key,$value){$GLOBALS['meta'][$id][$key]=$value;return true;}
function delete_user_meta($id,$key){unset($GLOBALS['meta'][$id][$key]);}
function clean_user_cache($id){}
function clean_post_cache($id){}
function clean_object_term_cache(...$args){}
function wp_cache_delete(...$args){}
function wp_set_object_terms($id,$terms,$tax){$GLOBALS['profile_terms'][$id]=$terms;return $terms;}
function wp_create_nonce($action){return 'test-nonce';}
function check_ajax_referer(...$args){return $GLOBALS['valid_nonce']??true;}
function wp_send_json_error($data,$status=400){throw new JsonResult(false,$data,$status);}
function wp_send_json_success($data){throw new JsonResult(true,$data);}
function sanitize_textarea_field($value){return trim(strip_tags($value));}
function get_post_thumbnail_id($id){return (int)get_post_meta($id,'_thumbnail_id');}
function set_post_thumbnail($id,$photo){update_post_meta($id,'_thumbnail_id',$photo);}
function delete_post_thumbnail($id){unset($GLOBALS['postmeta'][$id]['_thumbnail_id']);}
function has_post_thumbnail($id){return (bool)get_post_thumbnail_id($id);}
function wp_attachment_is_image($id){return (get_post($id)->post_type??'')==='attachment';}
function wp_get_attachment_image_url($id,$size){return get_post($id)?'http://theme.test/fixtures/photo.png':false;}
function wp_get_attachment_image($id,$size,$icon=false,$attrs=[]){if(!get_post($id))return '';return '<img src="http://theme.test/fixtures/photo.png" width="200" height="200" class="'.esc_attr($attrs['class']??'').'" alt="'.esc_attr($attrs['alt']??'').'">';}
function get_the_post_thumbnail($id,$size,$attrs=[]){return wp_get_attachment_image(get_post_thumbnail_id($id),$size,false,$attrs);}
function wp_get_image_mime($path){$h=file_get_contents($path,false,null,0,12);return str_starts_with($h,"\x89PNG")?'image/png':(str_starts_with($h,"\xFF\xD8")?'image/jpeg':(str_starts_with($h,'RIFF')&&substr($h,8,4)==='WEBP'?'image/webp':false));}
function wp_getimagesize($path){return getimagesize($path);}
function wp_check_filetype_and_ext($path,$name,$mimes){$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));return ['ext'=>in_array($ext,['jpg','jpeg','png','webp'])?$ext:false,'type'=>['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][$ext]??false];}

function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$args){$GLOBALS['options'][$key]=$value;}
function is_wp_error($value){return $value instanceof WP_Error;}
function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
function wp_slash($value){return $value;}
function wp_unslash($value){return $value;}
function wp_kses_post($value){return $value;}
function sanitize_text_field($value){return trim(strip_tags($value));}
function sanitize_key($value){return strtolower(preg_replace('/[^a-zA-Z0-9_-]/','',$value));}
function absint($value){return abs((int)$value);}
function get_post($id=0){return $GLOBALS['posts'][$id?:($GLOBALS['current']->ID??0)]??null;}
function get_page_by_path($slug,$output=OBJECT,$type='page'){foreach($GLOBALS['posts']as $p)if($p->post_name===$slug&&$p->post_type===$type)return $p;return null;}
function wp_update_post($data,$error=false){return wp_insert_post($data,$error);}
function wp_insert_post($data,$error=false){$id=$data['ID']??$GLOBALS['nextid']++;$p=$GLOBALS['posts'][$id]??fixture($id,$data['post_type'],$data['post_name'],$data['post_title']);foreach($data as $k=>$v)$p->$k=$v;return $id;}
function get_posts($args){$r=array_values(array_filter($GLOBALS['posts'],static function($p)use($args){if(isset($args['post_type'])&&$p->post_type!==$args['post_type'])return false;if(isset($args['post_status'])&&!in_array($p->post_status,(array)$args['post_status'],true))return false;if(isset($args['author'])&&$p->post_author!==$args['author'])return false;if(isset($args['meta_key'])&&get_post_meta($p->ID,$args['meta_key'])!==$args['meta_value'])return false;return true;}));if(($args['fields']??'')==='ids')$r=array_map(static fn($p)=>$p->ID,$r);return isset($args['numberposts'])&&$args['numberposts']>0?array_slice($r,0,$args['numberposts']):$r;}
function term_exists($slug,$taxonomy){if($taxonomy==='tutor_subject'){foreach($GLOBALS['terms']as $term)if((string)$term->term_id===(string)$slug||$term->name===$slug)return ['term_id'=>$term->term_id];return null;}return $GLOBALS['categories'][$slug]??null;}
function wp_insert_term($title,$tax,$args=[]){if($tax==='tutor_subject'){$id=count($GLOBALS['terms'])+1;$GLOBALS['terms'][]=(object)['term_id'=>$id,'name'=>$title];return ['term_id'=>$id];}$id=count($GLOBALS['categories']??[])+1;return $GLOBALS['categories'][$args['slug']]=['term_id'=>$id];}
function wp_delete_term($id,$tax){$GLOBALS['terms']=array_values(array_filter($GLOBALS['terms'],static fn($t)=>(int)$t->term_id!==$id));return true;}
function wp_set_post_categories($id,$categories,$append=false){$GLOBALS['categories_by_post'][$id]=$categories;return $categories;}
function get_terms(...$args){return $GLOBALS['terms'];}
function get_the_terms($id,$tax){$ids=wp_get_object_terms($id,$tax,['fields'=>'ids']);return array_values(array_filter($GLOBALS['terms'],static fn($term)=>in_array($term->term_id,$ids,true)))?:false;}
function wp_get_object_terms($id,$tax,$args){$ids=$GLOBALS['profile_terms'][$id]??[2];return ($args['fields']??'')==='ids'?$ids:array_values(array_map(static fn($t)=>$t->name,array_filter($GLOBALS['terms'],static fn($t)=>in_array($t->term_id,$ids,true))));}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return esc_html($s);}
function esc_textarea($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function wp_parse_url($url){return parse_url($url);}
function wp_strip_all_tags($s){return strip_tags($s);}
function wp_trim_words($s,$count){return implode(' ',array_slice(preg_split('/\s+/u',$s),0,$count));}
function selected($a,$b,$echo=false){return (string)$a===(string)$b?'selected':'';}
function checked($a,$b,$echo=false){return $a===$b?'checked':'';}
function wp_nonce_field($action,$name='_wpnonce',...$args){return '<input type="hidden" name="'.$name.'" value="test-nonce">';}
function home_url($path=''){return 'http://theme.test'.$path;}
function admin_url($path=''){return 'http://theme.test/wp-admin/'.$path;}
function wp_make_link_relative($url){return str_replace('http://theme.test','',$url);}
function get_permalink($p){$p=is_object($p)?$p:get_post($p);return home_url('/'.$p->post_name.'/');}
function wp_logout_url(...$args){return home_url('/logout/');}
function wp_lostpassword_url(){return home_url('/wp-login.php?action=lostpassword');}
function add_query_arg($key,$value=null,$url=null){if(is_array($key)){$args=$key;$url=$value?:home_url('/tutors/');}else{$args=[$key=>$value];$url=$url?:home_url('/tutors/');}return $url.(str_contains($url,'?')?'&':'?').http_build_query($args);}
function paginate_links($args){return '<a class="page-numbers" href="?tcs_page=1">1</a><a class="page-numbers" href="?tcs_page=2">2</a>';}
function wp_date($format){return date($format,strtotime('2026-12-02'));}
function get_the_date($format){return date($format,strtotime(get_post()->post_date));}
function get_the_ID(){return get_post()->ID;}
function get_post_field($key,$id){return get_post($id)->$key;}
function is_page($slug){return ($GLOBALS['current']->post_type??'')==='page'&&($GLOBALS['current']->post_name??'')===$slug;}
function is_singular($type){return ($GLOBALS['current']->post_type??'')===$type;}
function is_main_query(){return true;}
function in_the_loop(){return true;}
function language_attributes(){echo 'lang="ru"';}
function bloginfo($key){echo 'UTF-8';}
function body_class($class=''){echo 'class="test-preview '.esc_attr($class).'"';}
function wp_body_open(){}
function get_theme_file_uri($path){return 'http://theme.test'.$path;}
function plugins_url($path,$file=''){return 'http://theme.test/plugin/'.$path;}
function wp_head(){echo '<title>MarleVox — проверка оформления</title><link rel="stylesheet" href="http://theme.test/style.css">';if(tm_design_is_workspace())echo '<link rel="stylesheet" href="http://theme.test/assets/tutor-workspace.css">';}
function wp_footer(){echo '<script src="http://theme.test/assets/site.js"></script>';}
function get_header(){require dirname(__DIR__).'/header.php';}
function get_footer(){require dirname(__DIR__).'/footer.php';}
function have_posts(){return !($GLOBALS['loop_done']??false);}
function the_post(){$GLOBALS['loop_done']=true;}
function the_title(){echo esc_html(get_post()->post_title);}
function get_the_archive_title(){return 'Материалы';}
function is_search(){return false;}
function the_posts_pagination(...$args){}
function do_shortcode($value){$map=['tcs_catalog'=>['\TutorMarket\Profiles','catalog'],'tcs_login'=>['\TutorMarket\Auth','loginForm'],'tcs_register'=>['\TutorMarket\Auth','registerForm'],'tcs_dashboard'=>['\TutorMarket\Core','dashboard']];if(preg_match('/^\[(tcs_[a-z]+)\]$/',$value,$m)&&isset($map[$m[1]])){$value=call_user_func($map[$m[1]]);foreach($GLOBALS['filters']['do_shortcode_tag']??[] as $fn)$value=$fn($value,$m[1]);}return $value;}
function the_content(){$raw=get_post()->post_content;$value=do_shortcode($raw);if($value===$raw&&!str_contains($value,'<'))$value='<p>'.esc_html($value).'</p>';foreach($GLOBALS['filters']['the_content']??[]as $fn)$value=$fn($value);echo $value;}
class WP_Query {
 public array $posts;public int $found_posts;public int $max_num_pages;
 function __construct($args){$this->posts=get_posts($args);if(isset($args['post__not_in']))$this->posts=array_values(array_filter($this->posts,static fn($p)=>!in_array($p->ID,$args['post__not_in'],true)));if(isset($args['category_name']))$this->posts=array_values(array_filter($this->posts,static fn($p)=>!empty(get_post_meta($p->ID,'_tm_content_key'))));$this->found_posts=count($this->posts);$size=$args['posts_per_page']??20;$this->max_num_pages=(int)ceil($this->found_posts/$size);$this->posts=array_slice($this->posts,(($args['paged']??1)-1)*$size,$size);}
}
class FakeDB {
 public string $prefix='wp_';public array $args=[];public array $locks=[];
 function prepare($sql,...$a){$key='q'.count($this->args);$this->args[$key]=[$sql,$a];return $key;}
 function get_row($key){return $GLOBALS['next_booking']??null;}
 function get_var($key){[$sql,$a]=$this->args[$key]??[$key,[]];if(str_contains($sql,'GET_LOCK')){$this->locks[$a[0]]=true;return 1;}if(str_contains($sql,'RELEASE_LOCK')){unset($this->locks[$a[0]]);return 1;}if(str_contains($sql,'COUNT(*)'))return str_contains($sql,"booking_status='completed'")||str_contains($sql,"status='free'")?'1':'0';return str_contains($sql,'FROM packages')?'0':(str_contains($sql,'SUM(')?'4500':'10000');}
 function get_col($key){return $GLOBALS['rating_authors']??[];}
 function get_results($key){[$sql,$a]=$this->args[$key]??[$key,[]];if(str_contains($sql,'AVG(tutor_rating)'))return [];if(str_contains($sql,'wallet_transactions'))return [(object)['created_at'=>'2026-12-02 12:00:00','entry_type'=>'topup','booking_id'=>null,'amount_cents'=>10000,'delta_cents'=>10000,'balance_after_cents'=>10000,'user_id'=>20]];if(str_contains($sql,'FROM slots'))return [(object)['id'=>1,'tutor_id'=>10,'start_at'=>'2030-12-03 12:00:00','end_at'=>'2030-12-03 13:00:00','status'=>'free']];if(str_contains($sql,'FROM bookings'))return [(object)['id'=>2,'student_id'=>20,'tutor_id'=>10,'start_at'=>'2026-12-01 12:00:00','end_at'=>'2026-12-01 13:00:00','price_cents'=>4500,'topic'=>'Разговорная практика','completed_at'=>'2026-12-01 13:00:00','review_text'=>'','booking_status'=>'completed','payment_status'=>'released','resolved_by'=>null,'resolved_at'=>null,'student_rating'=>null,'tutor_rating'=>null,'student_confirmed_at'=>'2026-12-01 13:00:00','tutor_confirmed_at'=>'2026-12-01 13:00:00','cancel_reason'=>'']];return [];}
}
$GLOBALS['wpdb']=new FakeDB;
function wp_generate_uuid4(){$GLOBALS['uuid_seq']=($GLOBALS['uuid_seq']??0)+1;return sprintf('12345678-1234-1234-1234-%012d',$GLOBALS['uuid_seq']);}
}
namespace TutorMarket {
class Database {
 static function table($s){return $s;}static function now(){return '2026-12-02 12:00:00';}static function ensureWallet($id){}
 static function transaction($work){$snapshot=serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta'],$GLOBALS['profile_terms']??[]]);try{return $work();}catch(\Throwable $e){[$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta'],$GLOBALS['profile_terms']]=unserialize($snapshot);throw $e;}}
}
}
namespace {
foreach(['Auth','TutorPhotos','LanguageProfiles','Calendar','Planner','Finance','Packages','Profiles','Ratings','Wallet','Schedule','TutorLessons','AdminHistory','AdminTeaching','AdminPanel','Disputes','Dashboard','StudentDashboard','TutorDashboard','Core']as $file)require dirname(__DIR__,3).'/plugins/tutor-core-system/includes/'.$file.'.php';
require dirname(__DIR__).'/functions.php';
\TutorMarket\Schedule::hooks();
function check($value,$name){if(!$value)throw new \Exception('FAIL: '.$name);echo 'PASS: '.$name."\n";}
$beforeUsers=serialize($GLOBALS['users']);$beforeProfiles=serialize(array_filter($GLOBALS['posts'],static fn($p)=>$p->post_type==='tutor_profile'));
$first=tm_design_install_content();check(count($first['created'])===3&&!$first['errors'],'three articles imported');
$second=tm_design_install_content();check(count($second['unchanged'])===3&&!$second['created']&&!$second['updated'],'repeat import has no duplicates or rewrites');
check($beforeUsers===serialize($GLOBALS['users'])&&$beforeProfiles===serialize(array_filter($GLOBALS['posts'],static fn($p)=>$p->post_type==='tutor_profile')),'content import leaves accounts and tutor profiles intact');
check((bool)get_page_by_path('articles'),'articles page created');
check(tm_design_reading_minutes('одно два три')===1,'reading time is calculated');
$catalog=do_shortcode('[tcs_catalog]');check(str_contains($catalog,'class="tm-entry tm-catalog"')&&str_contains($catalog,'name="subject"')&&str_contains($catalog,'name="max_price"'),'catalog styling preserves existing filter fields');

check(str_contains($catalog,'class="tutor-card mv-tutor-card"')&&str_contains($catalog,'Посмотреть анкету'),'catalog uses shared tutor card');
$cardPost=get_post(201);
update_post_meta(201,'_mv_levels',['A1','A2','B1']);
update_post_meta(201,'_mv_goals',['conversation','travel']);
update_post_meta(201,'_mv_native','1');
$card=\TutorMarket\Profiles::publicCard($cardPost,['average'=>4.1,'votes'=>13]);
check(str_contains($card,'45 Br')&&str_contains($card,'4,1')&&str_contains($card,'Оценок: 13'),'card displays stored BYN price and actual rating');
check(strpos($card,'tutor-rating')<strpos($card,'mv-card-levels')&&strpos($card,'mv-card-levels')<strpos($card,'mv-card-footer'),'card hierarchy puts rating first and action last');
check(str_contains($card,'Английский язык')&&str_contains($card,'Носитель языка')&&str_contains($card,'Разговорная практика')&&str_contains($card,'>B1<'),'card retains languages native status levels and goals');
check(str_contains($card,'href="http://theme.test/teacher-201/"')&&str_contains($card,'aria-label="Посмотреть анкету:'),'card links to the correct profile');
$beforeRate=get_post_meta(201,'_mv_rate_cents',true);update_post_meta(201,'_mv_rate_cents',4555);
check(str_contains(\TutorMarket\Profiles::publicCard($cardPost),'45.55 Br'),'fractional BYN rate is not rounded or truncated');
update_post_meta(201,'_mv_rate_cents',$beforeRate);
ob_start();tm_design_tutor_card($cardPost);$homeCard=ob_get_clean();
check($homeCard===\TutorMarket\Profiles::publicCard($cardPost,null,'h3')&&str_contains($homeCard,'Пока без оценок'),'homepage uses same renderer and honest missing rating state');

$_COOKIE['tcs_csrf']=str_repeat('a',64);
$register=do_shortcode('[tcs_register]');check(str_contains($register,'name="role"')&&str_contains($register,'minlength="6"')&&str_contains($register,'maxlength="12"')&&str_contains($register,'value="tcs_register"'),'registration preserves handler and accepted password rule');
$preview=sys_get_temp_dir().'/tutormarket-theme-preview';if(!is_dir($preview))mkdir($preview,0777,true);
function renderPreview($name,$file,$post,$actor=0,$query=[]){$GLOBALS['current']=$post;$GLOBALS['loop_done']=false;$GLOBALS['actor']=$actor;$_GET=$query;ob_start();(static function($__theme_file){require $__theme_file;})(dirname(__DIR__).'/'.$file);$html=(string)ob_get_clean();check(str_contains($html,'<!doctype html>')&&str_contains($html,'<main id="main-content"'),'renders '.$name);file_put_contents($GLOBALS['preview'].'/'.$name.'.html',$html);}
$GLOBALS['preview']=$preview;
renderPreview('home','front-page.php',get_post(1));
renderPreview('catalog','page.php',get_post(4));
renderPreview('articles','page-articles.php',get_page_by_path('articles'));
$article=get_posts(['post_type'=>'post','post_status'=>'publish','numberposts'=>1])[0];
renderPreview('article','single.php',$article);
renderPreview('login','page.php',get_post(1));
renderPreview('register','page.php',get_post(2));
renderPreview('student','page-dashboard.php',get_post(3),20);
renderPreview('tutor','page-dashboard.php',get_post(3),10);
renderPreview('profile','single-tutor_profile.php',get_post(201),20);
renderPreview('404','404.php',get_post(1));
// Load the actual messenger and exercise the logged-in student, not just guest cards.
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
require dirname(__DIR__,3).'/plugins/tutor-core-system/includes/Messenger.php';
$GLOBALS['actor']=20;
$studentCard=\TutorMarket\Profiles::publicCard($cardPost);
check(substr_count($studentCard,'class="button mv-profile-link"')===1&&!str_contains($studentCard,'mv-message-link'),'student card has only the profile CTA');
$studentCatalog=do_shortcode('[tcs_catalog]');
check(str_contains($studentCatalog,'Посмотреть анкету')&&!str_contains($studentCatalog,'Написать преподавателю'),'student catalogue has no direct message CTA');
renderPreview('profile-student','single-tutor_profile.php',get_post(201),20);
$studentProfile=file_get_contents($preview.'/profile-student.html');
check(str_contains($studentProfile,'Написать преподавателю')&&str_contains($studentProfile,'student_tab=messages')&&str_contains($studentProfile,'peer=10'),'profile keeps message CTA for the correct tutor');

}

$article=get_post($article->ID);$article->post_title='Редакторский заголовок';
$edited=tm_design_install_content();check(count($edited['preserved'])===1&&$article->post_title==='Редакторский заголовок','manual edits are preserved');
check(count($edited['unchanged'])===2,'unmodified articles remain unchanged');
foreach($GLOBALS['posts']as $p)if($p->post_type==='post'&&$p->post_name==='kak-zamechat-progress'){unset($GLOBALS['postmeta'][$p->ID]['_tm_content_key']);$collision=$p;break;}
$result=tm_design_install_content();check(in_array('kak-zamechat-progress (существующая запись не принадлежит импорту)',$result['preserved'],true),'unowned slug collision is not overwritten');
$articles=array_filter($GLOBALS['posts'],static fn($p)=>$p->post_type==='post');check(count($articles)===3,'no duplicate posts after edits and conflicts');
$GLOBALS['actor']=99;check(tm_design_cabinet_url()==='http://theme.test/market-admin/','owner cabinet link retained');$GLOBALS['actor']=20;check(tm_design_cabinet_url()==='http://theme.test/dashboard/','student cabinet link retained');
$branding=end($GLOBALS['actions']['admin_init']);
$GLOBALS['options']['blogname']='TutorMarket';$GLOBALS['options']['blogdescription']='Just another WordPress site';
$GLOBALS['actor']=20;$branding();check(get_option('blogname')==='TutorMarket','student visit does not migrate site settings');
$GLOBALS['actor']=99;$branding();check(get_option('blogname')==='MarleVox'&&get_option('marlevox_branding_version')==='1','owner visit upgrades existing site branding');
check($article->post_title==='Редакторский заголовок','branding upgrade preserves edited article');
$GLOBALS['options']['blogname']='Моя языковая школа';$branding();check(get_option('blogname')==='Моя языковая школа','repeated owner visit preserves custom site title');
unset($GLOBALS['options']['marlevox_branding_version']);$branding();check(get_option('blogname')==='Моя языковая школа','first migration also preserves custom site title');

}

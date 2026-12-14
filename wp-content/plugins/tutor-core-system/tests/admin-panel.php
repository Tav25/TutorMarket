<?php
namespace {
define('ABSPATH','/');define('OBJECT','OBJECT');define('TutorMarket\VERSION','0.7.0');
class JsonResult extends \Exception {function __construct(public bool $success,public array $data,public int $status=200){parent::__construct();}}
class WP_Error {function __construct(public string $code='',public string $message=''){}}
#[\AllowDynamicProperties]
class WP_Post {}
class FakeRole {
 function __construct(public string $name,public array $caps=[]){}
 function has_cap($cap){return !empty($this->caps[$cap]);}
 function add_cap($cap){$this->caps[$cap]=true;}
}
class WP_User {
 public string $display_name;public string $user_login;public string $user_email;
 function __construct(public int $ID=0,public array $roles=[]){$this->display_name='User '.$ID;$this->user_login='login'.$ID;$this->user_email='user'.$ID.'@test.local';}
 function add_role($role){$this->roles=array_values(array_unique([...$this->roles,$role]));}
 function remove_role($role){$this->roles=array_values(array_diff($this->roles,[$role]));}
 function get_role_caps(){}
}
class WP_Session_Tokens {
 function __construct(public int $id){}
 static function get_instance($id){return new self($id);}
 function destroy_all(){$GLOBALS['sessions'][$this->id]=($GLOBALS['sessions'][$this->id]??0)+1;}
}
$GLOBALS['roles']=['administrator'=>new FakeRole('administrator',['read'=>true,'manage_options'=>true])];
$GLOBALS['users']=[99=>new WP_User(99,['administrator']),98=>new WP_User(98,['tcs_manager']),20=>new WP_User(20,['tcs_student']),10=>new WP_User(10,['tcs_tutor']),21=>new WP_User(21,['tcs_student'])];
$GLOBALS['actor']=99;$GLOBALS['meta']=[];$GLOBALS['postmeta']=[7=>['_tcs_rate'=>'45.00']];$GLOBALS['posts']=[];$GLOBALS['options']=[];$GLOBALS['filters']=[];$GLOBALS['actions']=[];$GLOBALS['writes']=0;
$post=new WP_Post;foreach(['ID'=>7,'post_type'=>'tutor_profile','post_status'=>'pending','post_author'=>10,'post_title'=>'Test tutor','post_content'=>'Description <unsafe>','post_modified_gmt'=>'2026-12-01 10:00:00','post_name'=>'tutor-test']as $k=>$v)$post->$k=$v;$GLOBALS['posts'][7]=$post;
function add_role($role,$label,$caps){if(!isset($GLOBALS['roles'][$role]))$GLOBALS['roles'][$role]=new FakeRole($role,$caps);}
function get_role($role){return $GLOBALS['roles'][$role]??null;}
function get_userdata($id){return $GLOBALS['users'][(int)$id]??false;}
function wp_get_current_user(){return get_userdata($GLOBALS['actor'])?:new WP_User;}
function get_current_user_id(){return $GLOBALS['actor'];}
function is_user_logged_in(){return $GLOBALS['actor']!==0;}
function user_can($user,$cap){$u=$user instanceof WP_User?$user:get_userdata($user);if(!$u)return false;foreach($u->roles as $role)if(get_role($role)?->has_cap($cap))return true;return false;}
function current_user_can($cap){return user_can($GLOBALS['actor'],$cap);}
function get_user_meta($id,$key,$single=true){return $GLOBALS['meta'][$id][$key]??'';}
function update_user_meta($id,$key,$value){$GLOBALS['meta'][$id][$key]=$value;}
function delete_user_meta($id,$key){unset($GLOBALS['meta'][$id][$key]);}
function add_user_meta($id,$key,$value,$unique=false){$GLOBALS['meta'][$id][$key][]=$value;}
function get_post($id){return $GLOBALS['posts'][$id]??null;}
function clean_post_cache($id){}
function clean_user_cache($id){}
function get_posts($args){return array_values(array_filter($GLOBALS['posts'],static fn($p)=>$p->post_type===($args['post_type']??'post')&&$p->post_status===($args['post_status']??'publish')&&$p->post_author===($args['author']??0)));}
function wp_update_post($data,$error=false){$p=get_post($data['ID']);if(!$p)return new WP_Error;foreach($data as $k=>$v)$p->$k=$v;$GLOBALS['writes']++;return $p->ID;}
function wp_insert_post($data,$error=false){$p=new WP_Post;foreach($data as $k=>$v)$p->$k=$v;$p->ID=count($GLOBALS['posts'])+100;$GLOBALS['posts'][$p->ID]=$p;$GLOBALS['writes']++;return $p->ID;}
function get_page_by_path($slug,...$args){foreach($GLOBALS['posts']as $p)if(($p->post_name??'')===$slug&&$p->post_type==='page')return $p;return null;}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$args){$GLOBALS['options'][$key]=$value;$GLOBALS['writes']++;}
function is_wp_error($v){return $v instanceof WP_Error;}
function get_post_meta($id,$key,...$args){return $GLOBALS['postmeta'][$id][$key]??'';}
function update_post_meta($id,$key,$value){$GLOBALS['postmeta'][$id][$key]=$value;}
function absint($value){return abs((int)$value);}
function wp_unslash($v){return $v;}
function wp_slash($v){return $v;}
function wp_json_encode($v){return json_encode($v);}
function sanitize_key($s){return strtolower(preg_replace('/[^a-zA-Z0-9_-]/','',$s));}
function wp_strip_all_tags($s){return strip_tags($s);}
function sanitize_text_field($s){return trim(strip_tags($s));}
function sanitize_textarea_field($s){return trim(strip_tags($s));}
function check_ajax_referer(...$args){return $GLOBALS['nonce']??true;}
function wp_send_json_error($data,$status=400){throw new JsonResult(false,$data,$status);}
function wp_send_json_success($data){throw new JsonResult(true,$data);}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return esc_html($s);}
function esc_url($s){return esc_html($s);}
function wp_make_link_relative($s){return $s;}
function home_url($path=''){return 'http://site.test'.$path;}
function plugins_url($path,$file=''){return 'http://site.test/plugin/'.$path;}
function admin_url($path=''){return '/wp-admin/'.$path;}
function wp_logout_url($path=''){return '/logout';}
function wp_lostpassword_url(){return '/reset';}
function wp_nonce_field(...$args){return '<input name="nonce" value="test">';}
function selected($a,$b,$echo=false){return $a===$b?'selected':'';}
function add_query_arg($key,$value=null,$url=''){if(is_array($key))return ($value?:'/market-admin/').'?'.http_build_query($key);return ($url?:'/market-admin/').'?'.urlencode($key).'='.urlencode($value);}
function wp_get_object_terms(...$args){return ['Math'];}
function count_users(){$r=[];foreach($GLOBALS['users']as $u)foreach($u->roles as $role)$r[$role]=($r[$role]??0)+1;return ['avail_roles'=>$r];}
function wp_count_posts($type){$r=(object)['pending'=>0];foreach($GLOBALS['posts']as $p)if($p->post_type===$type&&$p->post_status==='pending')$r->pending++;return $r;}
function add_action($key,$fn,...$args){$GLOBALS['actions'][$key][]=$fn;}
function add_filter($key,$fn,...$args){$GLOBALS['filters'][$key][]=$fn;}
function add_shortcode(...$args){}
class WP_Query {
 public array $posts;public int $found_posts;
 function __construct($args){$this->posts=array_values(array_filter($GLOBALS['posts'],static fn($p)=>$p->post_type===$args['post_type']&&in_array($p->post_status,(array)$args['post_status'],true)));$this->found_posts=count($this->posts);}
}
class WP_User_Query {
 private array $users;
 function __construct($args){$this->users=array_values(array_filter($GLOBALS['users'],static fn($u)=>(bool)array_intersect($u->roles,$args['role__in'])));}
 function get_results(){return $this->users;}
 function get_total(){return count($this->users);}
}
class FakeDB {
 public string $prefix='wp_';public array $args=[];public array $locks=[];public int $reads=0;
 public array $lessons=[];public array $ledger=[];
 function prepare($sql,...$a){$key='query'.count($this->args);$this->args[$key]=[$sql,$a];return $key;}
 function unpack($key){return $this->args[$key]??[$key,[]];}
 function get_var($key){$this->reads++;[$sql,$a]=$this->unpack($key);if(str_contains($sql,'GET_LOCK')){$this->locks[$a[0]]=true;return 1;}if(str_contains($sql,'RELEASE_LOCK')){unset($this->locks[$a[0]]);return 1;}return str_contains($sql,'SUM(')?'45.00':(string)count($this->lessons);}
 function get_results($key){$this->reads++;[$sql,$a]=$this->unpack($key);if(str_contains($sql,'wallet_transactions'))return $this->ledger;if(str_contains($sql,'resolved_by IS NOT NULL'))return [];return $this->lessons;}
}
$GLOBALS['wpdb']=new FakeDB;
$GLOBALS['wpdb']->lessons[]=(object)['id'=>1,'student_id'=>20,'tutor_id'=>10,'start_at'=>'2026-12-01 10:00:00','end_at'=>'2026-12-01 11:00:00','booking_status'=>'disputed','payment_status'=>'held','price_cents'=>4500,'completed_at'=>'2026-12-01 11:00:00','cancel_reason'=>'Not conducted','resolved_by'=>null,'resolved_at'=>null];
$GLOBALS['wpdb']->ledger[]=(object)['id'=>1,'user_id'=>20,'created_at'=>'2026-12-01 10:00:00','entry_type'=>'hold','booking_id'=>1,'amount_cents'=>4500,'delta_cents'=>-4500,'balance_after_cents'=>5500];
}
namespace TutorMarket {
class Profiles {static function rate($id){return '45.00';}static function photoHtml($id){return '';}}
class Database {static function now(){return '2026-12-02 12:00:00';}static function table($s){return 'wp_tutor_'.$s;}}
}
namespace {
require __DIR__.'/../includes/Auth.php';
require __DIR__.'/../includes/Calendar.php';
require __DIR__.'/../includes/Planner.php';
require __DIR__.'/../includes/Finance.php';
require __DIR__.'/../includes/Wallet.php';
require __DIR__.'/../includes/DemoData.php';
require __DIR__.'/../includes/AdminHistory.php';
require __DIR__.'/../includes/AdminTeaching.php';
require __DIR__.'/../includes/AdminPanel.php';
require __DIR__.'/../includes/Disputes.php';
function check($condition,$name){if(!$condition)throw new \Exception('FAIL: '.$name);echo 'PASS: '.$name."\n";}
function get_theme_file_uri($file){return "/theme".$file;}
function request($actor,$op,$data=[]){$GLOBALS['actor']=$actor;$_SERVER['REQUEST_METHOD']='POST';$_POST=['op'=>$op]+$data;try{\TutorMarket\AdminPanel::handle();}catch(JsonResult $r){check(!$GLOBALS['wpdb']->locks,'moderation locks released');return $r;}}
function revision($post){return hash('sha256',$post->post_status.'|'.$post->post_modified_gmt.'|'.$post->post_title.'|'.$post->post_content.'|'.get_post_meta($post->ID,'_tcs_rate',true).'|'.get_post_meta($post->ID,'_tcs_profile_revision',true));}
\TutorMarket\AdminPanel::install();
check(get_role('tcs_manager')->has_cap('tcs_manage')&&!get_role('tcs_manager')->has_cap('manage_options'),'market role has no WordPress settings capability');
check((bool)get_page_by_path('market-admin'),'admin page created automatically');
$writes=$GLOBALS['writes'];\TutorMarket\AdminPanel::install();check($GLOBALS['writes']===$writes,'installation does not rewrite on every request');
check(\TutorMarket\Auth::destination(99)==='/market-admin/'&&\TutorMarket\Auth::destination(98)==='/market-admin/'&&\TutorMarket\Auth::destination(20)==='/dashboard/','login destinations follow roles');
\TutorMarket\Auth::hooks();\TutorMarket\AdminPanel::hooks();
$filter=$GLOBALS['filters']['login_redirect'][0];
check($filter('/wp-admin/','',get_userdata(98))==='http://site.test/market-admin/','WordPress login sends manager to marketplace');
$r=request(20,'approve',['profile'=>'7']);check(!$r->success&&$r->status===403,'student cannot call admin action');
$r=request(10,'approve',['profile'=>'7']);check(!$r->success,'tutor cannot call admin action');
$r=request(0,'approve',['profile'=>'7']);check(!$r->success,'guest cannot call admin action');
$GLOBALS['nonce']=false;$r=request(98,'approve',['profile'=>'7']);check(!$r->success,'admin actions require nonce');$GLOBALS['nonce']=true;
$r=request(98,'approve',['profile'=>'7','expected'=>'pending','revision'=>'old']);check(!$r->success,'stale moderation rejected');
$r=request(98,'approve',['profile'=>'7','expected'=>'pending','revision'=>revision(get_post(7))]);check($r->success&&get_post(7)->post_status==='publish','market manager can approve profile');
$r=request(98,'reject',['profile'=>'7','expected'=>'publish','revision'=>revision(get_post(7)),'reason'=>'']);check(!$r->success,'moderation rejection requires reason');
$r=request(98,'reject',['profile'=>'7','expected'=>'publish','revision'=>revision(get_post(7)),'reason'=>'Уточните описание']);check($r->success&&get_post(7)->post_status==='draft'&&get_post_meta(7,'_tcs_moderation_reason')==='Уточните описание','manager rejects with reason');
$r=request(98,'grant_manager',['user'=>'21']);check(!$r->success&&!user_can(21,'tcs_manage'),'manager cannot appoint another manager');
$r=request(99,'grant_manager',['user'=>'21']);check($r->success&&user_can(21,'tcs_manage')&&!user_can(21,'manage_options')&&in_array('tcs_student',get_userdata(21)->roles,true),'owner grants limited role preserving student account');
$r=request(98,'suspend',['user'=>'21','reason'=>'test']);check(!$r->success,'manager cannot suspend another manager');
$r=request(99,'revoke_manager',['user'=>'21']);check($r->success&&!user_can(21,'tcs_manage')&&in_array('tcs_student',get_userdata(21)->roles,true),'owner revokes only marketplace role');
$r=request(98,'suspend',['user'=>'99','reason'=>'test']);check(!$r->success,'owner cannot be suspended');
$r=request(98,'suspend',['user'=>'98','reason'=>'test']);check(!$r->success,'self suspension rejected');
$r=request(98,'approve',['profile'=>'7','expected'=>'draft','revision'=>revision(get_post(7))]);check($r->success,'profile republished');
$r=request(98,'suspend',['user'=>'10','reason'=>'Нарушение правил']);check($r->success&&get_user_meta(10,'_tcs_suspended')&&get_post(7)->post_status==='pending','suspension withdraws published profile');
check(!\TutorMarket\Auth::role(10,'tutor')&&($GLOBALS['sessions'][10]??0)>0,'suspension revokes sessions and marketplace actions');
$authFilter=$GLOBALS['filters']['authenticate'][0];check($authFilter(get_userdata(10)) instanceof WP_Error,'suspended user cannot sign in');
$r=request(98,'approve',['profile'=>'7','expected'=>'pending','revision'=>revision(get_post(7))]);check(!$r->success,'suspended tutor cannot be approved');
$r=request(98,'restore',['user'=>'10']);check($r->success&&\TutorMarket\Auth::role(10,'tutor'),'manager can restore account');
check(count($GLOBALS['wpdb']->lessons)===1&&count($GLOBALS['wpdb']->ledger)===1,'account management preserves lessons and financial records');
foreach([20,10,0]as $actor){$GLOBALS['actor']=$actor;$before=$GLOBALS['wpdb']->reads;$_GET=[];$html=\TutorMarket\AdminPanel::document();check(str_contains($html,'Нет доступа')&&!str_contains($html,'user99@test.local')&&$GLOBALS['wpdb']->reads===$before,'non-admin page has no private data: '.$actor);}
foreach(['overview','profiles','users','lessons','finance','disputes']as $tab){$GLOBALS['actor']=98;$_GET=['tab'=>$tab,'status'=>'all'];$html=\TutorMarket\AdminPanel::document();check(str_contains($html,'<!doctype html>')&&str_contains($html,'aria-current="page"')&&str_contains($html,'КАБИНЕТ АДМИНИСТРАТОРА'),'manager page renders: '.$tab);check(!str_contains($html,'Технические настройки WordPress'),'manager never sees technical settings');if($tab==='users')check(!str_contains($html,'Назначить администратором маркетплейса'),'manager cannot see staff grant controls');}
$GLOBALS['actor']=99;$_GET=['tab'=>'users'];$html=\TutorMarket\AdminPanel::document();check(!str_contains($html,'Назначить администратором маркетплейса')&&str_contains($html,'aw-user-link'),'user list links directly to cards without intermediate action panels');
$_GET=['tab'=>'users','id'=>'10'];$html=\TutorMarket\AdminPanel::document();check(str_contains($html,'Назначить администратором маркетплейса')&&str_contains($html,'Технические настройки WordPress'),'owner has staff management inside user card and technical link');

$GLOBALS['actor']=98;$_GET=['tab'=>'demo'];$html=\TutorMarket\AdminPanel::document();check(!str_contains($html,'Создать демоданные')&&!str_contains($html,'>Демоданные</a>'),'manager cannot see or open demo import');
$GLOBALS['actor']=99;$_GET=['tab'=>'demo'];$html=\TutorMarket\AdminPanel::document();check(str_contains($html,'Создать демоданные')&&str_contains($html,'tcs_demo_data'),'owner can open demo import from own cabinet');

if(getenv('TCS_PREVIEW_DIR')) file_put_contents(getenv('TCS_PREVIEW_DIR').'/demo-empty.html',$html);

}

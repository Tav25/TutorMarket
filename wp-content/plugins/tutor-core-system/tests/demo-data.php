<?php
namespace {
define('ABSPATH','/');
class WP_Error {}
class JsonResult extends \Exception {function __construct(public bool $success,public array $data,public int $status=200){}}
$GLOBALS['owner']=true;$GLOBALS['nonce']=true;$GLOBALS['options']=[];$GLOBALS['users']=[];$GLOBALS['usermeta']=[];$GLOBALS['posts']=[];$GLOBALS['postmeta']=[];$GLOBALS['terms']=[];$GLOBALS['next_user']=10;$GLOBALS['next_post']=100;$GLOBALS['next_term']=1;
function current_user_can($cap){return $GLOBALS['owner']||($cap==='tcs_manage'&&!empty($GLOBALS['manager']));}function get_current_user_id(){return 1;}
function is_multisite(){return false;}function get_option($key){return $GLOBALS['options'][$key]??false;}function update_option($k,$v,$autoload=false){$GLOBALS['options'][$k]=$v;return true;}function delete_option($k){unset($GLOBALS['options'][$k]);}
function username_exists($login){foreach($GLOBALS['users'] as $id=>$row)if($row['user_login']===$login)return $id;return false;}
function email_exists($email){foreach($GLOBALS['users'] as $id=>$row)if($row['user_email']===$email)return $id;return false;}
function wp_json_encode($value){return json_encode($value);}function wp_check_password($password,$hash,$id){return $password===$hash;}function wp_set_password($password,$id){$GLOBALS['users'][$id]['user_pass']=$password;}
function wp_generate_password($length,$special){return 'abc123';}function wp_insert_user($row){$id=$GLOBALS['next_user']++;$GLOBALS['users'][$id]=$row;return $id;}
function get_userdata($id){return isset($GLOBALS['users'][$id])?(object)($GLOBALS['users'][$id]+['ID'=>$id]):false;}function user_can($user,$cap){return !empty($user->staff);}
function update_user_meta($id,$key,$value){$GLOBALS['usermeta'][$id][$key]=$value;}function get_user_meta($id,$key,$single){return $GLOBALS['usermeta'][$id][$key]??'';}
function get_post($id){return isset($GLOBALS['posts'][$id])?(object)($GLOBALS['posts'][$id]+['ID'=>$id]):null;}function wp_update_post($row,$error){$id=$row['ID'];$GLOBALS['posts'][$id]=array_merge($GLOBALS['posts'][$id],$row);return $id;}function wp_slash($value){return $value;}
function wp_insert_post($row,$error){$id=$GLOBALS['next_post']++;$GLOBALS['posts'][$id]=$row;return $id;}function update_post_meta($id,$key,$value){$GLOBALS['postmeta'][$id][$key]=$value;}function get_post_meta($id,$key,$single){return $GLOBALS['postmeta'][$id][$key]??'';}
function term_exists($name,$taxonomy){return isset($GLOBALS['terms'][$name])?['term_id'=>$GLOBALS['terms'][$name]]:false;}function wp_insert_term($name,$taxonomy){$GLOBALS['terms'][$name]=$GLOBALS['next_term']++;return ['term_id'=>$GLOBALS['terms'][$name]];}
function wp_set_object_terms($id,$terms,$taxonomy){return $terms;}function get_date_from_gmt($value){return $value;}function get_terms($args){return array_values($GLOBALS['terms']);}function wp_update_term_count_now($ids,$taxonomy){}
function is_wp_error($v){return $v instanceof WP_Error;}function clean_user_cache($id){}function clean_post_cache($id){}function clean_term_cache($id,$taxonomy){}function wp_cache_delete($key,$group){}
function check_ajax_referer($action,$key,$die){return $GLOBALS['nonce'];}function wp_send_json_error($data,$status=400){throw new JsonResult(false,$data,$status);}function wp_send_json_success($data){throw new JsonResult(true,$data);}
function esc_html($s){return htmlspecialchars($s,ENT_QUOTES);}function esc_url($s){return $s;}function wp_make_link_relative($s){return $s;}function admin_url($s){return '/wp-admin/'.$s;}function wp_nonce_field(...$args){return '<input type="hidden" name="nonce" value="ok">';}
class DemoDB {
 public $prefix='wp_',$users='wp_users',$usermeta='wp_usermeta',$posts='wp_posts',$postmeta='wp_postmeta',$terms='wp_terms',$term_taxonomy='wp_term_taxonomy',$term_relationships='wp_term_relationships',$options='wp_options',$comments='wp_comments',$insert_id=0,$rows=[],$sequence=[],$snapshot,$failAt=0,$writes=0,$lock=true,$engine='InnoDB',$last_error='',$failRead=false;
 function prepare($sql,...$args){foreach($args as $arg)$sql=preg_replace('/%[ds]/',is_int($arg)?(string)$arg:"'".str_replace("'","''",$arg)."'",$sql,1);return $sql;}
 function get_var($sql){if(str_contains($sql,'GET_LOCK'))return $this->lock?1:0;if(str_contains($sql,'RELEASE_LOCK'))return 1;if(str_contains($sql,'SELECT ENGINE'))return $this->engine;
  if(str_contains($sql,'SELECT COUNT')){if($this->failRead)return null;
   if(preg_match('/FROM (wp_tutor_\w+)/',$sql,$m)){ $rows=$this->rows[$m[1]]??[];preg_match('/IN \(([^)]+)\)/',$sql,$ids);$users=array_map('intval',explode(',',$ids[1]??''));preg_match('/id NOT IN \(([^)]+)\)/',$sql,$excluded);$excluded=array_map('intval',explode(',',$excluded[1]??''));$count=0;foreach($rows as $id=>$row){$related=in_array($row['user_id']??$row['student_id']??$row['tutor_id']??0,$users,true)||in_array($row['tutor_id']??0,$users,true);if($related&&!in_array($id,$excluded,true))$count++;}return $count;}
   if(str_contains($sql,'wp_posts')){preg_match('/post_author IN \(([^)]+)\)/',$sql,$ids);preg_match('/ID NOT IN \(([^)]+)\)/',$sql,$allowed);return count(array_filter($GLOBALS['posts'],fn($p,$id)=>in_array($p['post_author'],explode(',',$ids[1]))&&!in_array($id,explode(',',$allowed[1])),ARRAY_FILTER_USE_BOTH));}
   return 0;
  }throw new \Exception('Unexpected SQL: '.$sql);
 }
 function get_results($sql){if(str_contains($sql,'FOR UPDATE'))return [];throw new \Exception('Unexpected result SQL');}
 function insert($table,$row){if($this->failAt&&++$this->writes===$this->failAt)return false;$id=($this->sequence[$table]??0)+1;$this->sequence[$table]=$id;$this->insert_id=$id;$this->rows[$table][$id]=$row;return 1;}
 function update($table,$values,$where){foreach($this->rows[$table]??[] as $id=>$row)if(!array_diff_assoc($where,$row))$this->rows[$table][$id]=array_merge($row,$values);return 1;}
 function query($sql){if(str_starts_with($sql,'SELECT user_id')&&str_contains($sql,'FOR UPDATE'))return 62;if($sql==='START TRANSACTION'){$this->snapshot=serialize([$this->rows,$this->sequence,$GLOBALS['options'],$GLOBALS['users'],$GLOBALS['usermeta'],$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['terms']]);return 1;}if($sql==='COMMIT')return 1;if($sql==='ROLLBACK'){[$this->rows,$this->sequence,$GLOBALS['options'],$GLOBALS['users'],$GLOBALS['usermeta'],$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['terms']]=unserialize($this->snapshot);return 1;}
  if(preg_match('/DELETE FROM (\w+) WHERE (\w+) IN \(([^)]+)\)/',$sql,$m)){$ids=array_map('intval',explode(',',$m[3]));$key=$m[2];if(str_starts_with($m[1],'wp_tutor_')){foreach($this->rows[$m[1]]??[] as $id=>$row)if(in_array($key==='id'?$id:$row[$key],$ids,true))unset($this->rows[$m[1]][$id]);}else{$g=['wp_users'=>'users','wp_usermeta'=>'usermeta','wp_posts'=>'posts','wp_postmeta'=>'postmeta'][$m[1]]??null;if($g)foreach($ids as $id)unset($GLOBALS[$g][$id]);}return 1;}
  throw new \Exception('Unexpected mutation '.$sql);
 }
}
$GLOBALS['wpdb']=new DemoDB;
require __DIR__.'/../includes/Database.php';require __DIR__.'/../includes/Wallet.php';require __DIR__.'/../includes/DemoData.php';require_once __DIR__.'/../includes/AdminPanel.php';
function check($pass,$message){if(!$pass)throw new \RuntimeException('FAIL: '.$message);static $seen=[];if(!isset($seen[$message]))echo 'PASS: '.$message."\n";$seen[$message]=1;}
function rejects($fn,$message){try{$fn();}catch(\RuntimeException $e){echo 'PASS: '.$message."\n";return;}throw new \RuntimeException('FAIL: '.$message);}
}
namespace TutorMarket { final class Auth {public static function value($key){return $_POST[$key]??'';}} }
namespace {
require_once dirname(__DIR__).'/includes/LanguageProfiles.php';
use TutorMarket\DemoData;use TutorMarket\Database;use TutorMarket\Wallet;
$p=DemoData::plan('2026-12-02 12:00:00');check(count($p['students'])===50&&count($p['tutors'])===12,'50 students and 12 tutors');check($p===DemoData::plan('2026-12-02 12:00:00'),'deterministic plan');
check(count(array_unique(array_column($p['students'],'name')))===50,'unique fictional student names');
$busy=[];$completed=[];$future=[];
foreach($p['bookings'] as $r){check($r['created_at']<=$p['now']&&$r['updated_at']<=$p['now'],'booking timestamps are not in future');foreach(['s'=>$r['student'],'t'=>$r['tutor']] as $type=>$id){$key=$type.$id.'|'.$r['start_at'];if(isset($busy[$key]))throw new \RuntimeException('FAIL overlap');$busy[$key]=1;}if($r['booking_status']==='completed'){$completed[$r['student']]=1;check($r['end_at']<$p['now']&&($r['resolved']||($r['tutor_confirmed_at']&&$r['student_confirmed_at'])),'completed has past time and confirmations');}if($r['start_at']>$p['now'])$future[$r['student']]=1;check(($r['tutor_rating']===null&&$r['student_rating']===null)||$r['booking_status']==='completed','only completed lessons rated');}
check(count($completed)===50&&count($future)===50,'every student has past and future lessons');
foreach($p['slots'] as $s)check(!isset($busy['t'.$s['tutor'].'|'.$s['start_at']]),'free availability does not overlap bookings');
$statuses=array_count_values(array_column($p['bookings'],'booking_status'));check(($statuses['disputed']??0)===4&&($statuses['cancelled']??0)===27,'open disputes and refunds represented');
$GLOBALS['users'][2]=['user_login'=>'existing','user_email'=>'existing@test.local','display_name'=>'Keep me'];$before=$GLOBALS['users'];$GLOBALS['posts'][5]=['post_type'=>'post','post_author'=>2,'post_title'=>'Existing content'];$beforePosts=$GLOBALS['posts'];
$GLOBALS['owner']=false;rejects(fn()=>DemoData::create(),'non-owner cannot import');$GLOBALS['owner']=true;
$GLOBALS['wpdb']->lock=false;rejects(fn()=>DemoData::create(),'parallel import refused');$GLOBALS['wpdb']->lock=true;
$GLOBALS['wpdb']->engine='MyISAM';rejects(fn()=>DemoData::create(),'nontransactional tables refused');$GLOBALS['wpdb']->engine='InnoDB';
$GLOBALS['users'][3]=['user_login'=>'tm_demo_student_01','user_email'=>'collision@example.invalid'];rejects(fn()=>DemoData::create(),'existing login collision leaves data intact');unset($GLOBALS['users'][3]);
foreach([20,400,1100] as $at){$GLOBALS['wpdb']->writes=0;$GLOBALS['wpdb']->failAt=$at;rejects(fn()=>DemoData::create(),'database failure reported at write '.$at);check($GLOBALS['users']===$before&&!get_option(DemoData::OPTION)&&empty($GLOBALS['wpdb']->rows),'failed import fully rolled back at write '.$at);}$GLOBALS['wpdb']->failAt=0;
$r=DemoData::create();$batch=get_option(DemoData::OPTION);check(count($GLOBALS['users'])===63&&count($batch['users'])===62,'full import preserves existing user');check(count($batch['profiles'])===12,'12 published profiles');check(!str_contains(json_encode($GLOBALS['postmeta']),'_thumbnail_id'),'no photos created');check(!str_contains(json_encode($GLOBALS['options']),'abc123'),'password not stored in manifest');check(str_contains($r['message'],'123456'),'shared coursework password returned');
$rows=$GLOBALS['wpdb']->rows;$balance=[];$prev='';$topups=0;
foreach($rows['wp_tutor_wallet_transactions'] as $row){if($row['created_at']<$prev)throw new \RuntimeException('FAIL unordered journal');$prev=$row['created_at'];$id=$row['user_id'];$delta=Wallet::cents(ltrim($row['delta_byn'],'-'))*(str_starts_with($row['delta_byn'],'-')?-1:1);$balance[$id]=($balance[$id]??0)+$delta;check($balance[$id]>=0&&Wallet::money($balance[$id])===$row['balance_after_byn'],'chronological journal balance');if($row['entry_type']==='topup')$topups+=$delta;else check($row['request_hash']===hash('sha256',$row['entry_type'].'|'.$row['booking_id'].'|'.Wallet::money(abs($delta))),'financial hash compatible with normal settlement');}
$held=0;foreach($rows['wp_tutor_bookings'] as $id=>$row){$held+=$row['payment_status']==='held'?Wallet::cents($row['total_price_byn']):0;$journal=array_filter($rows['wp_tutor_wallet_transactions'],fn($j)=>$j['booking_id']===$id);$types=array_column($journal,'entry_type');check(count(array_filter($types,fn($t)=>$t==='hold'))===1,'one hold per booking');check(($row['payment_status']==='held'&&count($types)===1)||($row['payment_status']==='released'&&in_array('release',$types)&&count($types)===2)||($row['payment_status']==='refunded'&&in_array('refund',$types)&&count($types)===2),'booking and settlement agree');}
check(array_sum($balance)+$held===$topups,'all demo money conserved');foreach($rows['wp_tutor_wallets'] as $row)check($row['balance_byn']===Wallet::money($balance[$row['user_id']]??0),'wallet matches journal');
$r2=DemoData::create();check($GLOBALS['wpdb']->rows===$rows&&count($GLOBALS['users'])===63&&!str_contains($r2['message'],'abc123'),'repeat import adds nothing and does not reveal password');
$GLOBALS['wpdb']->failRead=true;rejects(fn()=>DemoData::remove(),'read failure prevents cleanup');$GLOBALS['wpdb']->failRead=false;
$demo=$batch['users'][0];$GLOBALS['users'][$demo]['staff']=true;rejects(fn()=>DemoData::remove(),'privileged demo account blocks cleanup');unset($GLOBALS['users'][$demo]['staff']);
$GLOBALS['wpdb']->insert('wp_tutor_wallet_transactions',['user_id'=>$demo,'delta_byn'=>'1.00']);$extra=$GLOBALS['wpdb']->insert_id;rejects(fn()=>DemoData::remove(),'new activity prevents destructive cleanup');unset($GLOBALS['wpdb']->rows['wp_tutor_wallet_transactions'][$extra]);
$GLOBALS['usermeta'][$demo]['session_tokens']=['active'];rejects(fn()=>DemoData::remove(),'active demo session blocks cleanup');unset($GLOBALS['usermeta'][$demo]['session_tokens']);
DemoData::remove();check($GLOBALS['users']===$before&&!get_option(DemoData::OPTION),'cleanup removes only demo users');check($GLOBALS['posts']===$beforePosts,'cleanup preserves existing content');foreach($GLOBALS['wpdb']->rows as $table=>$rows)check(!$rows,'demo records removed: '.$table);
DemoData::create();check(count($GLOBALS['users'])===63,'recreate after cleanup works');
$GLOBALS['nonce']=false;$_SERVER['REQUEST_METHOD']='POST';try{DemoData::handle();throw new \RuntimeException('FAIL nonce');}catch(JsonResult $r){check(!$r->success&&$r->status===403,'endpoint rejects invalid nonce');}
$GLOBALS['nonce']=true;$GLOBALS['owner']=false;try{DemoData::handle();throw new \RuntimeException('FAIL access');}catch(JsonResult $r){check(!$r->success&&$r->status===403,'endpoint rejects non-owner');}check(DemoData::page()==='<p>Нет доступа.</p>','demo UI hidden from ordinary managers');$GLOBALS['owner']=true;check(str_contains(DemoData::page(),'DELETE DEMO'),'owner sees guarded cleanup');
echo 'SUMMARY '.json_encode(get_option(DemoData::OPTION)['summary'],JSON_UNESCAPED_UNICODE)."\n";
if(getenv('TCS_PREVIEW_DIR')) {require_once __DIR__.'/../includes/AdminPanel.php';$styles=(new \ReflectionMethod(\TutorMarket\AdminPanel::class,'styles'))->invoke(null);file_put_contents(getenv('TCS_PREVIEW_DIR').'/demo-filled.html','<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'.$styles.'</style><main class="tm-content">'.DemoData::page().'</main></html>');}

$batch=get_option(DemoData::OPTION);$profile=$batch['profiles'][0];$GLOBALS['posts'][$profile]['post_content'].="\n\nДемонстрационная анкета: данные вымышлены.";
$GLOBALS['owner']=false;$GLOBALS['manager']=false;DemoData::installCoursework();check(!get_option('tcs_coursework_installed_v1'),'ordinary visitor cannot trigger installation');
$GLOBALS['manager']=true;DemoData::installCoursework();check(get_option('tcs_coursework_installed_v1')===1,'marketplace manager automatically installs coursework');check(!str_contains($GLOBALS['posts'][$profile]['post_content'],'Демонстрационная анкета'),'legacy public label removed');check(count($GLOBALS['users'])===63,'existing dataset reused without duplicates');
$GLOBALS['owner']=true;DemoData::remove();DemoData::installCoursework();check(count($GLOBALS['users'])===1,'intentional cleanup is not undone by auto installer');
delete_option('tcs_coursework_installed_v1');delete_option('tcs_coursework_attempt_v1');$GLOBALS['owner']=false;
$GLOBALS['wpdb']->writes=0;$GLOBALS['wpdb']->failAt=1;DemoData::installCoursework();check(!get_option('tcs_coursework_installed_v1')&&get_option('tcs_coursework_error_v1'),'automatic failure is visible and not marked complete');check(count($GLOBALS['users'])===1,'automatic failure rolls back');$writes=$GLOBALS['wpdb']->writes;DemoData::installCoursework();check($writes===$GLOBALS['wpdb']->writes,'failed automatic import throttled');
$GLOBALS['wpdb']->failAt=0;update_option('tcs_coursework_attempt_v1',time()-61);DemoData::installCoursework();check(get_option('tcs_coursework_installed_v1')===1&&!get_option('tcs_coursework_error_v1'),'automatic retry succeeds and clears error');check(count($GLOBALS['users'])===63,'automatic manager visit creates full site history');$batch=get_option(DemoData::OPTION);foreach($batch['users'] as $id)check($GLOBALS['users'][$id]['user_pass']==='123456','automatic coursework account password');foreach($batch['profiles'] as $id)check(!str_contains($GLOBALS['posts'][$id]['post_content'],'Демонстрационная анкета'),'normal published profile without fixture label');
DemoData::installCoursework();check(count($GLOBALS['users'])===63,'automatic repeat creates no duplicates');

$batch=get_option(DemoData::OPTION);$target=$batch['users'][0];$privileged=$batch['users'][1];$GLOBALS['users'][$target]['user_pass']='oldpass';$GLOBALS['users'][$privileged]['staff']=true;$GLOBALS['users'][$privileged]['user_pass']='admin-old';$GLOBALS['users'][2]['user_pass']='owner-old';delete_option('tcs_coursework_passwords_v1');
DemoData::installCoursework();check($GLOBALS['users'][$target]['user_pass']==='123456','previously created account password migrated');check($GLOBALS['users'][$privileged]['user_pass']==='admin-old'&&$GLOBALS['users'][2]['user_pass']==='owner-old','administrators and unrelated users preserved');
$GLOBALS['users'][$target]['user_pass']='changed-later';DemoData::installCoursework();check($GLOBALS['users'][$target]['user_pass']==='changed-later','password migration runs once per dataset');

}

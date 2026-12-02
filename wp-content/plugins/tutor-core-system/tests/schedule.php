<?php
namespace {
define('ABSPATH','/');
class WP_Post { public $ID=7; public $post_author=10; }
class JsonResult extends \Exception { public function __construct(public bool $success, public array $data) {parent::__construct();} }
function wp_send_json_error($data,$status=400) {throw new JsonResult(false,$data);}
function wp_send_json_success($data) {throw new JsonResult(true,$data);}
function check_ajax_referer(...$args) {return true;}
function get_current_user_id() {return $GLOBALS['user'];}
function absint($value) {return abs((int)$value);}
function get_posts($args) {return [new WP_Post];}
function get_post_meta(...$args) {return '45.00';}
class FakeDB {
 public $prefix='wp_'; public $slots=[]; public $bookings=[]; public $insert_id=0; public $args=[]; public $locks=[];
 function prepare($sql,...$args) {$key='query'.count($this->args);$this->args[$key]=[$sql,$args];return $key;}
 function get_var($key) {
  [$sql,$a]=$this->args[$key];
  if(str_contains($sql,'GET_LOCK')) {$this->locks[$a[0]]=true;return 1;}
  if(str_contains($sql,'RELEASE_LOCK')) {unset($this->locks[$a[0]]);return 1;}
  if(str_contains($sql,'request_id')) {foreach($this->bookings as $b) if($b->student_id===$a[0]&&$b->request_id===$a[1])return $b->id;return null;}
  $rows=str_contains($sql,'FROM slots')?$this->slots:$this->bookings;
  foreach($rows as $row) {
   $who=str_contains($sql,'tutor_id=%d')?$row->tutor_id:$row->student_id;
   if($who===$a[0]&&$row->start_at<$a[1]&&$row->end_at>$a[2])return $row->id;
  }
  return null;
 }
 function get_row($key) {[$sql,$a]=$this->args[$key];return isset($this->slots[$a[0]])?clone $this->slots[$a[0]]:null;}
 function query($key) {
  [$sql,$a]=$this->args[$key];
  if(str_starts_with($sql,'INSERT INTO slots')) {$id=count($this->slots)+1;$this->slots[$id]=(object)['id'=>$id,'tutor_id'=>$a[0],'start_at'=>$a[1],'end_at'=>$a[2],'status'=>'free'];return 1;}
  if(str_starts_with($sql,'INSERT INTO bookings')) {$id=count($this->bookings)+1;$this->insert_id=$id;$this->bookings[$id]=(object)['id'=>$id,'student_id'=>$a[0],'tutor_id'=>$a[1],'start_at'=>$a[2],'end_at'=>$a[3],'request_id'=>$a[6]];return 1;}
  if(str_starts_with($sql,'UPDATE slots')) {$this->slots[$a[1]]->status='booked';$this->slots[$a[1]]->booking_id=$a[0];return 1;}
  if(str_starts_with($sql,'DELETE FROM slots')) {unset($this->slots[$a[0]]);return 1;}
  throw new \Exception('Unhandled query: '.$sql);
 }
}
$GLOBALS['wpdb']=new FakeDB;
}
namespace TutorMarket {
class Auth { static function role($id,$role) {return $role==='tutor'?$id===10:in_array($id,[20,21]);} static function value($key) {return $_POST[$key]??'';} }
class Database {
 static function table($name) {return $name;} static function now() {return gmdate('Y-m-d H:i:s');}
 static function query($sql) {return $GLOBALS['wpdb']->query($sql);}
 static function transaction($fn) {$db=$GLOBALS['wpdb'];$snapshot=serialize([$db->slots,$db->bookings]);try{return $fn();}catch(\Throwable $e){[$db->slots,$db->bookings]=unserialize($snapshot);throw $e;}}
}
}
namespace {
require __DIR__.'/../includes/Schedule.php';
function check($condition,$name) {if(!$condition)throw new \Exception('FAIL: '.$name);echo 'PASS: '.$name."\n";}
function request($user,$op,$data=[]) {$GLOBALS['user']=$user;$_SERVER['REQUEST_METHOD']='POST';$_POST=['op'=>$op]+$data;try{\TutorMarket\Schedule::handle();}catch(JsonResult $r){check(!$GLOBALS['wpdb']->locks,'locks released');return $r;}}
}

namespace {
$future=(new \DateTimeImmutable('tomorrow',new \DateTimeZone('Europe/Minsk')))->format('Y-m-d').'T10:00';
$r=request(10,'add',['start'=>$future]);check($r->success,'tutor adds hour');
check($GLOBALS['wpdb']->slots[1]->start_at===substr($future,0,10).' 07:00:00','Minsk converted to UTC');
$r=request(10,'add',['start'=>substr($future,0,10).'T10:30']);check(!$r->success,'overlap rejected');
$r=request(20,'add',['start'=>$future]);check(!$r->success,'student cannot add slots');
$r=request(20,'book',['slot'=>'1']);check($r->success,'student books hour');
check(count($GLOBALS['wpdb']->bookings)===1&&$GLOBALS['wpdb']->slots[1]->status==='booked','booking and slot saved together');
$r=request(20,'book',['slot'=>'1']);check($r->success&&count($GLOBALS['wpdb']->bookings)===1,'retry creates no duplicate');
$r=request(21,'book',['slot'=>'1']);check(!$r->success,'second student cannot take booked hour');
$r=request(10,'delete',['slot'=>'1']);check(!$r->success,'booked slot cannot be deleted');
$r=request(10,'add',['start'=>substr($future,0,10).'T11:00']);check($r->success,'adjacent hour allowed');
$r=request(10,'delete',['slot'=>'2']);check($r->success&&!isset($GLOBALS['wpdb']->slots[2]),'free slot removed');
try {\TutorMarket\Schedule::parseStart('2099-02-30T10:00');check(false,'bad date');}catch(\RuntimeException $e){check(true,'invalid date rejected');}
try {\TutorMarket\Schedule::parseStart('2020-01-01T10:00');check(false,'past date');}catch(\RuntimeException $e){check(true,'past date rejected');}
}

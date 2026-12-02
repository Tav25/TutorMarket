<?php
namespace {
define('ABSPATH','/');
class WP_Post { public $ID=7; public $post_author=10; }
class JsonResult extends \Exception { public function __construct(public bool $success, public array $data) {parent::__construct();} }
function wp_send_json_error($data,$status=400) {throw new JsonResult(false,$data);}
function wp_send_json_success($data) {throw new JsonResult(true,$data);}
function check_ajax_referer(...$args) {return true;}
function get_current_user_id() {return $GLOBALS['user'];}
function sanitize_textarea_field($value) {return trim(strip_tags($value));}
function absint($value) {return abs((int)$value);}
function get_posts($args) {return [new WP_Post];}
function get_post_meta(...$args) {return '45.00';}
class FakeDB {
 public $failFree=false; public $prefix='wp_'; public $slots=[]; public $bookings=[]; public $insert_id=0; public $args=[]; public $locks=[];
 function prepare($sql,...$args) {$key='query'.count($this->args);$this->args[$key]=[$sql,$args];return $key;}
 function get_var($key) {
  [$sql,$a]=$this->args[$key];
  if(str_contains($sql,'GET_LOCK')) {$this->locks[$a[0]]=true;return 1;}
  if(str_contains($sql,'RELEASE_LOCK')) {unset($this->locks[$a[0]]);return 1;}
  if(str_contains($sql,'request_id')) {foreach($this->bookings as $b) if($b->student_id===$a[0]&&$b->request_id===$a[1])return $b->id;return null;}
  $rows=str_contains($sql,'FROM slots')?$this->slots:$this->bookings;
  foreach($rows as $row) {
   $who=str_contains($sql,'tutor_id=%d')?$row->tutor_id:$row->student_id;
   if(isset($row->booking_status) && $row->booking_status!=='scheduled') continue;
   if($who===$a[0]&&$row->start_at<$a[1]&&$row->end_at>$a[2])return $row->id;
  }
  return null;
 }
 function get_row($key) {
  [$sql,$a]=$this->args[$key];
  if(str_contains($sql,'FROM bookings')) {
   if(str_contains($sql,'request_id')) {foreach($this->bookings as $b) if($b->student_id===$a[0]&&$b->request_id===$a[1])return clone $b;return null;}
   return isset($this->bookings[$a[0]])?clone $this->bookings[$a[0]]:null;
  }
  return isset($this->slots[$a[0]])?clone $this->slots[$a[0]]:null;
 }
 function query($key) {
  [$sql,$a]=$this->args[$key];
  if(str_starts_with($sql,'INSERT INTO slots')) {$id=count($this->slots)+1;$this->slots[$id]=(object)['id'=>$id,'tutor_id'=>$a[0],'start_at'=>$a[1],'end_at'=>$a[2],'status'=>'free'];return 1;}
  if(str_starts_with($sql,'INSERT INTO bookings')) {$id=count($this->bookings)+1;$this->insert_id=$id;$this->bookings[$id]=(object)['id'=>$id,'student_id'=>$a[0],'tutor_id'=>$a[1],'start_at'=>$a[2],'end_at'=>$a[3],'request_id'=>$a[6],'request_hash'=>$a[7],'booking_status'=>'scheduled','payment_status'=>'unpaid','tutor_confirmed_at'=>null,'student_confirmed_at'=>null];return 1;}
  if(str_starts_with($sql,'UPDATE bookings')) {
   if(str_contains($sql,"booking_status='cancelled'")) {$row=$this->bookings[$a[2]];$row->booking_status='cancelled';$row->cancel_reason=$a[0];return 1;}
   $row=$this->bookings[$a[3]];$column=str_contains($sql,'SET tutor_confirmed_at')?'tutor_confirmed_at':'student_confirmed_at';$row->$column=$a[0];$row->booking_status=$a[1];return 1;
  }
  if(str_contains($sql,"SET status='free'")) {
   if($this->failFree) throw new \RuntimeException('Database operation failed');
   foreach($this->slots as $row) if(($row->booking_id??null)===$a[0]) {$row->status='free';$row->booking_id=null;}
   return 1;
  }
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

namespace {
$r=request(21,'cancel',['booking'=>'1','reason'=>'test']);check(!$r->success,'stranger cannot cancel');
$r=request(21,'confirm',['booking'=>'1']);check(!$r->success,'stranger cannot confirm');
$r=request(20,'confirm',['booking'=>'1']);check(!$r->success,'confirmation before end rejected');
$r=request(20,'cancel',['booking'=>'1','reason'=>'']);check(!$r->success,'cancellation requires reason');
$r=request(20,'cancel',['booking'=>'1','reason'=>'Планы изменились']);check($r->success,'student cancels before start');
check($GLOBALS['wpdb']->bookings[1]->booking_status==='cancelled'&&$GLOBALS['wpdb']->slots[1]->status==='free','cancellation frees slot');
$r=request(20,'cancel',['booking'=>'1','reason'=>'Повтор']);check($r->success,'cancel retry safe');
$r=request(20,'confirm',['booking'=>'1']);check(!$r->success,'cancelled lesson cannot complete');
$r=request(20,'book',['slot'=>'1']);check(!$r->success,'stale cancelled request does not report success');
$r=request(20,'book',['slot'=>'1','request'=>'new-booking']);check($r->success&&count($GLOBALS['wpdb']->bookings)===2,'same student can rebook released slot');
$r=request(20,'book',['slot'=>'1','request'=>'new-booking']);check($r->success&&count($GLOBALS['wpdb']->bookings)===2,'new request retry safe');
$GLOBALS['wpdb']->bookings[2]->start_at=gmdate('Y-m-d H:i:s',time()-7200);
$GLOBALS['wpdb']->bookings[2]->end_at=gmdate('Y-m-d H:i:s',time()-3600);
$r=request(20,'cancel',['booking'=>'2','reason'=>'test']);check(!$r->success,'student cannot cancel after start');
$r=request(20,'confirm',['booking'=>'2']);check($r->success,'student confirms ended lesson');
check($GLOBALS['wpdb']->bookings[2]->booking_status==='scheduled','one confirmation does not complete lesson');
$r=request(20,'confirm',['booking'=>'2']);check($r->success,'confirmation retry safe');
$r=request(10,'confirm',['booking'=>'2']);check($r->success,'tutor confirms ended lesson');
check($GLOBALS['wpdb']->bookings[2]->booking_status==='completed','both confirmations complete lesson');
$r=request(10,'cancel',['booking'=>'2','reason'=>'test']);check(!$r->success,'completed lesson cannot cancel');
$r=request(10,'confirm',['booking'=>'2']);check($r->success,'completed confirmation retry safe');
}

namespace {
$db=$GLOBALS['wpdb'];
$db->bookings[3]=clone $db->bookings[2];
$db->bookings[3]->id=3;$db->bookings[3]->booking_status='scheduled';$db->bookings[3]->student_confirmed_at=null;$db->bookings[3]->tutor_confirmed_at=null;
$db->slots[1]->booking_id=3;$db->slots[1]->status='booked';
$db->failFree=true;
$r=request(10,'cancel',['booking'=>'3','reason'=>'Не могу провести']);
check(!$r->success&&$db->bookings[3]->booking_status==='scheduled'&&$db->slots[1]->status==='booked','failed slot release rolls back cancellation');
$db->failFree=false;
$db->bookings[3]->payment_status='held';
$r=request(10,'cancel',['booking'=>'3','reason'=>'test']);check(!$r->success,'paid booking cannot bypass financial processing');
$db->bookings[3]->payment_status='unpaid';
$r=request(10,'cancel',['booking'=>'3','reason'=>'Не могу провести']);check($r->success,'tutor can cancel started unfinished lesson');
check($db->bookings[3]->booking_status==='cancelled','tutor cancellation persisted');
}

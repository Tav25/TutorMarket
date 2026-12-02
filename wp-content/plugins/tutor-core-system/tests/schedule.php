<?php
namespace {
define('ABSPATH','/');
class WP_Post { public $ID=7; public $post_author=10; }
class JsonResult extends \Exception { public function __construct(public bool $success, public array $data) {parent::__construct();} }
function wp_send_json_error($data,$status=400) {throw new JsonResult(false,$data);}
function wp_send_json_success($data) {throw new JsonResult(true,$data);}
function check_ajax_referer(...$args) {return $GLOBALS['nonce_valid']??true;}
function current_user_can($cap) {return get_current_user_id()===99 || (get_current_user_id()===98 && $cap==='tcs_manage');}
function get_current_user_id() {return $GLOBALS['user'];}
function sanitize_textarea_field($value) {return trim(strip_tags($value));}
function absint($value) {return abs((int)$value);}
function get_posts($args) {return [new WP_Post];}
function get_post_meta(...$args) {return $GLOBALS['rate']??'45.00';}
class FakeDB {
 public $wallets=[20=>'200.00',21=>'200.00',10=>'0.00']; public $entries=[]; public $failJournal=false; public $failFree=false; public $prefix='wp_'; public $slots=[]; public $bookings=[]; public $insert_id=0; public $args=[]; public $locks=[];
 function prepare($sql,...$args) {$key='query'.count($this->args);$this->args[$key]=[$sql,$args];return $key;}
 function get_var($key) {
  [$sql,$a]=$this->args[$key];
  if(str_contains($sql,'SELECT balance_byn')) return $this->wallets[$a[0]]??null;
  if(str_contains($sql,'GET_LOCK')) {$this->locks[$a[0]]=true;return 1;}
  if(str_contains($sql,'RELEASE_LOCK')) {unset($this->locks[$a[0]]);return 1;}
  if(str_contains($sql,'request_id')) {foreach($this->bookings as $b) if($b->student_id===$a[0]&&$b->request_id===$a[1])return $b->id;return null;}
  $rows=str_contains($sql,'FROM slots')?$this->slots:$this->bookings;
  foreach($rows as $row) {
   $who=str_contains($sql,'tutor_id=%d')?$row->tutor_id:$row->student_id;
   if(isset($row->booking_status) && !in_array($row->booking_status,['scheduled','disputed'],true)) continue;
   if($who===$a[0]&&$row->start_at<$a[1]&&$row->end_at>$a[2])return $row->id;
  }
  return null;
 }
 function get_row($key) {
  [$sql,$a]=$this->args[$key];
  if(str_contains($sql,'FROM wallet_transactions')) return isset($this->entries[$a[0]])?clone $this->entries[$a[0]]:null;
  if(str_contains($sql,'FROM bookings')) {
   if(str_contains($sql,'request_id')) {foreach($this->bookings as $b) if($b->student_id===$a[0]&&$b->request_id===$a[1])return clone $b;return null;}
   return isset($this->bookings[$a[0]])?clone $this->bookings[$a[0]]:null;
  }
  return isset($this->slots[$a[0]])?clone $this->slots[$a[0]]:null;
 }
 function get_results($key) {
  if(str_contains($key,"WHERE booking_status='disputed'")) return array_values(array_filter($this->bookings,static fn($r)=>$r->booking_status==='disputed'));
  if(str_contains($key,'WHERE resolved_by IS NOT NULL')) return array_values(array_filter($this->bookings,static fn($r)=>$r->resolved_by!==null));
  [$sql,$a]=$this->args[$key];
  if(!str_contains($sql,'AVG(tutor_rating)')) throw new \Exception('Unsupported result query');
  $groups=[];
  foreach($this->bookings as $row) {
   if($row->booking_status!=='completed'||!in_array($row->tutor_id,$a,true)||$row->tutor_rating===null||$row->tutor_rating<1||$row->tutor_rating>5) continue;
   $groups[$row->tutor_id][]=$row->tutor_rating;
  }
  $results=[];
  foreach($groups as $id=>$votes)$results[]=(object)['tutor_id'=>$id,'average'=>array_sum($votes)/count($votes),'votes'=>count($votes)];
  return $results;
 }
 function query($key) {
  [$sql,$a]=$this->args[$key];
  if(str_starts_with($sql,'UPDATE wallets')) {$this->wallets[$a[2]]=$a[0];return 1;}
  if(str_starts_with($sql,'INSERT INTO wallet_transactions')) {
   if($this->failJournal) throw new \RuntimeException('Database operation failed');
   if(isset($this->entries[$a[0]])) throw new \RuntimeException('Duplicate ledger entry');
   $this->entries[$a[0]]=(object)['user_id'=>$a[2],'delta_byn'=>$a[3],'balance_after_byn'=>$a[4],'request_hash'=>$a[6],'entry_type'=>$a[1]];
   return 1;
  }
  if(str_starts_with($sql,'INSERT INTO slots')) {$id=count($this->slots)+1;$this->slots[$id]=(object)['id'=>$id,'tutor_id'=>$a[0],'start_at'=>$a[1],'end_at'=>$a[2],'status'=>'free'];return 1;}
  if(str_starts_with($sql,'INSERT INTO bookings')) {$id=count($this->bookings)+1;$this->insert_id=$id;$this->bookings[$id]=(object)['id'=>$id,'student_id'=>$a[0],'tutor_id'=>$a[1],'start_at'=>$a[2],'end_at'=>$a[3],'request_id'=>$a[6],'request_hash'=>$a[7],'booking_status'=>'scheduled','payment_status'=>'held','package_id'=>null,'total_price_byn'=>$a[5],'tutor_confirmed_at'=>null,'student_confirmed_at'=>null,'tutor_rating'=>null,'student_rating'=>null,'resolved_by'=>null,'resolved_at'=>null];return 1;}
  if(str_contains($sql,'SET tutor_rating=') || str_contains($sql,'SET student_rating=')) {
   $column=str_contains($sql,'SET tutor_rating=')?'tutor_rating':'student_rating';
   $row=$this->bookings[$a[2]];
   if($row->booking_status!=='completed' || $row->$column!==null) return 0;
   $row->$column=$a[0];return 1;
  }
  if(str_contains($sql,"SET booking_status='disputed'")) {$row=$this->bookings[$a[2]];$row->booking_status='disputed';$row->cancel_reason=$a[0];return 1;}
  if(str_contains($sql,'SET booking_status=%s,payment_status=%s,cancel_reason=%s,resolved_by=')) {
   $row=$this->bookings[$a[6]];$row->booking_status=$a[0];$row->payment_status=$a[1];$row->cancel_reason=$a[2];$row->resolved_by=$a[3];$row->resolved_at=$a[4];return 1;
  }
  if(str_starts_with($sql,'UPDATE bookings')) {
   if(str_contains($sql,"booking_status='cancelled'")) {$row=$this->bookings[$a[3]];$row->booking_status='cancelled';$row->payment_status=$a[0];$row->cancel_reason=$a[1];return 1;}
   $row=$this->bookings[$a[4]];$column=str_contains($sql,'SET tutor_confirmed_at')?'tutor_confirmed_at':'student_confirmed_at';$row->$column=$a[0];$row->booking_status=$a[1];$row->payment_status=$a[2];return 1;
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
 static function ensureWallet($user) {if(!isset($GLOBALS['wpdb']->wallets[$user]))$GLOBALS['wpdb']->wallets[$user]='0.00';}
 static function table($name) {return $name;} static function now() {return gmdate('Y-m-d H:i:s');}
 static function query($sql) {return $GLOBALS['wpdb']->query($sql);}
 static function transaction($fn) {$db=$GLOBALS['wpdb'];$snapshot=serialize([$db->slots,$db->bookings,$db->wallets,$db->entries]);try{return $fn();}catch(\Throwable $e){[$db->slots,$db->bookings,$db->wallets,$db->entries]=unserialize($snapshot);throw $e;}}
}
}
namespace {
require __DIR__.'/../includes/Wallet.php';
require __DIR__.'/../includes/Ratings.php';
require __DIR__.'/../includes/AdminPanel.php';
require __DIR__.'/../includes/Disputes.php';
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
$db->bookings[3]->payment_status='released';
$r=request(10,'cancel',['booking'=>'3','reason'=>'test']);check(!$r->success,'invalid payment state cannot change');
$db->bookings[3]->payment_status='unpaid';
$r=request(10,'cancel',['booking'=>'3','reason'=>'Не могу провести']);check($r->success,'tutor can cancel started unfinished lesson');
check($db->bookings[3]->booking_status==='cancelled','tutor cancellation persisted');
}

namespace {
use TutorMarket\Wallet;
use TutorMarket\Database;
check($db->wallets[20]==='155.00','one active booking costs student 45 exactly');
check($db->wallets[10]==='45.00','two confirmations paid tutor once');
check(isset($db->entries['hold:1'],$db->entries['refund:1'],$db->entries['hold:2'],$db->entries['release:2']),'financial operations journaled');
check(!isset($db->entries['refund:3']),'legacy unpaid cancellation gives no money');
check(Wallet::cents('0.01')===1 && Wallet::cents('12,30')===1230 && Wallet::money(-1230)==='-12.30','exact decimal arithmetic');
try {Wallet::cents('1.001');check(false,'bad precision');}catch(\RuntimeException $e){check(true,'extra decimal rejected');}
try {Wallet::cents('-1');check(false,'negative amount');}catch(\RuntimeException $e){check(true,'negative amount rejected');}
$GLOBALS['user']=20;
function top($amount,$key) {Database::transaction(static function() use($amount,$key){Wallet::entry(20,$amount,'test-topup:'.$key,'topup',0,hash('sha256','20|'.$amount),'test');});}
top(1230,'a');check($db->wallets[20]==='167.30','topup exact');
top(1230,'a');check($db->wallets[20]==='167.30','topup retry does not duplicate');
try {top(1231,'a');check(false,'different repeat');}catch(\RuntimeException $e){check($db->wallets[20]==='167.30','changed amount with same request rejected');}
$db->failJournal=true;
try {top(100,'b');check(false,'failed journal');}catch(\RuntimeException $e){check($db->wallets[20]==='167.30'&&!isset($db->entries['test-topup:b']),'journal failure rolls back balance');}
$db->failJournal=false;
$r=request(10,'add',['start'=>substr($future,0,10).'T12:00']);check($r->success,'new paid hour added');
$slotId=max(array_keys($db->slots));
$db->wallets[21]='0.00';
$count=count($db->bookings);
$r=request(21,'book',['slot'=>(string)$slotId,'request'=>'insufficient']);check(!$r->success&&count($db->bookings)===$count&&$db->slots[$slotId]->status==='free','insufficient funds leaves slot free and no booking');
$db->wallets[21]='100.00';
$db->failJournal=true;
$r=request(21,'book',['slot'=>(string)$slotId,'request'=>'fail-hold']);check(!$r->success&&$db->wallets[21]==='100.00'&&$db->slots[$slotId]->status==='free','failed reserve rolls back booking and balance');
$db->failJournal=false;
$r=request(21,'book',['slot'=>(string)$slotId,'request'=>'paid-hour']);check($r->success&&$db->wallets[21]==='55.00','new paid booking holds funds');
$id=max(array_keys($db->bookings));
$db->failFree=true;
$r=request(21,'cancel',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success&&$db->wallets[21]==='55.00'&&!isset($db->entries['refund:'.$id]),'failed slot release rolls back refund');
$db->failFree=false;
$r=request(21,'cancel',['booking'=>(string)$id,'reason'=>'test']);check($r->success&&$db->wallets[21]==='100.00'&&$db->bookings[$id]->payment_status==='refunded','paid cancellation refunds exact price');
$r=request(21,'cancel',['booking'=>(string)$id,'reason'=>'test']);check($r->success&&$db->wallets[21]==='100.00','refund retry does not duplicate');
}

namespace {
$r=request(21,'book',['slot'=>(string)$slotId,'request'=>'completion']);check($r->success,'rebook refunded paid slot');
$id=max(array_keys($db->bookings));
$db->bookings[$id]->start_at=gmdate('Y-m-d H:i:s',time()-7200);$db->bookings[$id]->end_at=gmdate('Y-m-d H:i:s',time()-3600);
$GLOBALS['rate']='999.00'; // Changes after booking must not change settlement.
$r=request(10,'confirm',['booking'=>(string)$id]);check($r->success&&$db->wallets[10]==='45.00','one confirmation keeps funds reserved');
$db->failJournal=true;
$r=request(21,'confirm',['booking'=>(string)$id]);
check(!$r->success&&$db->wallets[10]==='45.00'&&$db->bookings[$id]->booking_status==='scheduled'&&!$db->bookings[$id]->student_confirmed_at,'failed release rolls back completion and second confirmation');
$db->failJournal=false;
$r=request(21,'confirm',['booking'=>(string)$id]);check($r->success&&$db->wallets[10]==='90.00'&&$db->bookings[$id]->payment_status==='released','completion releases stored price, ignoring changed tariff');
$r=request(10,'confirm',['booking'=>(string)$id]);check($r->success&&$db->wallets[10]==='90.00','release retry pays only once');
$r=request(21,'cancel',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success&&$db->wallets[21]==='55.00','released lesson cannot refund');
function topupRequest($user,$amount,$request) {
 $GLOBALS['user']=$user;$_SERVER['REQUEST_METHOD']='POST';$_POST=['amount'=>$amount,'request'=>$request];
 try {\TutorMarket\Wallet::topup();}catch(JsonResult $r){return $r;}
}
$key='12345678-1234-1234-1234-123456789abc';
$before=$db->wallets[20];
$r=topupRequest(10,'100',$key);check(!$r->success&&$db->wallets[20]===$before,'tutor cannot top up');
$r=topupRequest(20,'0',$key);check(!$r->success,'zero topup rejected');
$r=topupRequest(20,'10000.01',$key);check(!$r->success,'topup limit enforced');
$r=topupRequest(20,'12.30',$key);check($r->success&&$db->wallets[20]==='179.60','topup endpoint credits authenticated student');
$r=topupRequest(20,'12.30',$key);check($r->success&&$db->wallets[20]==='179.60','topup endpoint retry idempotent');
$r=topupRequest(20,'12.31',$key);check(!$r->success&&$db->wallets[20]==='179.60','topup endpoint prevents changed retry');
}

namespace {
use TutorMarket\Ratings;
$r=request(21,'rate',['booking'=>'2','rating'=>'5']);check(!$r->success,'stranger cannot rate lesson');
$r=request(20,'rate',['booking'=>'999','rating'=>'5']);check(!$r->success,'nonexistent lesson rejected');
$r=request(20,'rate',['booking'=>'1','rating'=>'5']);check(!$r->success,'cancelled lesson cannot be rated');
foreach(['0','6','3.5','-1','05','bad',''] as $value) {
 $r=request(20,'rate',['booking'=>'2','rating'=>$value]);check(!$r->success,'invalid rating rejected: '.$value);
}
$db->bookings[2]->booking_status='scheduled';
$r=request(20,'rate',['booking'=>'2','rating'=>'5']);check(!$r->success,'uncompleted lesson cannot be rated');
$db->bookings[2]->booking_status='completed';
$end=$db->bookings[2]->end_at;$db->bookings[2]->end_at=gmdate('Y-m-d H:i:s',time()+3600);
$r=request(20,'rate',['booking'=>'2','rating'=>'5']);check(!$r->success,'future lesson cannot be rated');
$db->bookings[2]->end_at=$end;
$confirmed=$db->bookings[2]->tutor_confirmed_at;$db->bookings[2]->tutor_confirmed_at=null;
$r=request(20,'rate',['booking'=>'2','rating'=>'5']);check(!$r->success,'both confirmations required');
$db->bookings[2]->tutor_confirmed_at=$confirmed;
$balances=$db->wallets;$entries=count($db->entries);
$r=request(20,'rate',['booking'=>'2','rating'=>'5']);check($r->success&&$db->bookings[2]->tutor_rating===5,'student rates tutor');
$r=request(20,'rate',['booking'=>'2','rating'=>'1']);check(!$r->success&&$db->bookings[2]->tutor_rating===5,'student cannot change saved rating');
$r=request(10,'rate',['booking'=>'2','rating'=>'4']);check($r->success&&$db->bookings[2]->student_rating===4,'tutor rates student independently');
$r=request(10,'rate',['booking'=>'2','rating'=>'3']);check(!$r->success&&$db->bookings[2]->student_rating===4,'tutor cannot change saved rating');
$r=request(21,'rate',['booking'=>(string)$id,'rating'=>'3']);check($r->success,'another completed lesson can be rated');
$db->bookings[1]->tutor_rating=1; // Even corrupt cancelled scores must not affect public average.
$summary=Ratings::summaries([10,10,999]);
check(count($summary)===1&&$summary[10]['average']===4.0&&$summary[10]['votes']===2,'public average uses only completed tutor ratings');
check(Ratings::summaries([])===[],'empty catalog has no rating queries');
check($db->wallets===$balances&&count($db->entries)===$entries,'ratings never modify wallet or financial journal');
}

namespace {
function esc_html($s) {return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s) {return esc_html($s);}
function esc_url($s) {return esc_html($s);}
function wp_make_link_relative($s) {return $s;}
function admin_url($s) {return '/wp-admin/'.$s;}
function wp_nonce_field(...$args) {return '<input name="nonce" value="test">';}
$row=clone $db->bookings[2];$row->tutor_rating=null;$row->student_rating=null;
$html=\TutorMarket\Ratings::form($row,false);
check(str_contains($html,'name="op" value="rate"')&&str_contains($html,'name="rating" required')&&str_contains($html,'value="5"'),'rating form offers five scores using schedule AJAX');
$row->tutor_rating=5;
$html=\TutorMarket\Ratings::form($row,false);
check(!str_contains($html,'<form')&&str_contains($html,'5 из 5'),'saved score replaces form');
check(str_contains(\TutorMarket\Ratings::summary(['average'=>4.0,'votes'=>2]),'4,0 из 5'),'rating summary displays average');
check(str_contains(\TutorMarket\Ratings::summary(null),'пока нет оценок'),'no votes is not displayed as zero');
}

namespace {
function resolveDispute($user,$booking,$decision,$comment='Проверены обстоятельства') {
 $GLOBALS['user']=$user;$_SERVER['REQUEST_METHOD']='POST';
 $_POST=['booking'=>(string)$booking,'decision'=>$decision,'comment'=>$comment];
 try {\TutorMarket\Disputes::handle();}catch(JsonResult $r){check(!$GLOBALS['wpdb']->locks,'admin locks released');return $r;}
}
$GLOBALS['rate']='45.00';
$r=request(10,'add',['start'=>substr($future,0,10).'T14:00']);check($r->success,'dispute test slot added');
$slotId=max(array_keys($db->slots));
$r=request(20,'book',['slot'=>(string)$slotId,'request'=>'dispute-one']);check($r->success,'dispute test booking paid');
$id=max(array_keys($db->bookings));$heldBalance=$db->wallets[20];$tutorBalance=$db->wallets[10];
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'Не состоялось']);check(!$r->success,'dispute before start rejected');
$db->bookings[$id]->start_at=gmdate('Y-m-d H:i:s',time()-60);
$db->bookings[$id]->end_at=gmdate('Y-m-d H:i:s',time()+3540);
$r=request(10,'dispute',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success,'tutor cannot file student nonattendance claim');
$r=request(21,'dispute',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success,'stranger cannot file dispute');
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'']);check(!$r->success,'dispute reason required');
$GLOBALS['nonce_valid']=false;
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success,'dispute nonce enforced');
$GLOBALS['nonce_valid']=true;
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'Занятие не состоялось']);check($r->success,'student opens dispute after start');
check($db->bookings[$id]->booking_status==='disputed'&&$db->bookings[$id]->payment_status==='held'&&$db->wallets[20]===$heldBalance&&$db->wallets[10]===$tutorBalance,'dispute keeps funds reserved');
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'changed']);check($r->success&&$db->bookings[$id]->cancel_reason==='Занятие не состоялось','repeat dispute preserves original complaint');
$r=request(10,'confirm',['booking'=>(string)$id]);check(!$r->success,'dispute blocks normal confirmation');
$r=request(10,'cancel',['booking'=>(string)$id,'reason'=>'test']);check(!$r->success,'dispute blocks normal cancellation');
$r=resolveDispute(20,$id,'refund');check(!$r->success,'student cannot resolve dispute');
$GLOBALS['nonce_valid']=false;
$r=resolveDispute(99,$id,'refund');check(!$r->success,'admin resolution nonce enforced');
$GLOBALS['nonce_valid']=true;
$r=resolveDispute(99,$id,'refund','');check(!$r->success,'admin explanation required');
$r=resolveDispute(99,$id,'complete');check(!$r->success,'admin cannot complete before end');
$db->failJournal=true;
$r=resolveDispute(99,$id,'refund');check(!$r->success&&$db->bookings[$id]->booking_status==='disputed'&&$db->wallets[20]===$heldBalance,'failed admin refund rolls back resolution');
$db->failJournal=false;
$r=resolveDispute(99,$id,'refund','Занятие не было проведено');check($r->success,'admin resolves by refund');
check($db->bookings[$id]->payment_status==='refunded'&&$db->wallets[20]===\TutorMarket\Wallet::money(\TutorMarket\Wallet::cents($heldBalance)+4500)&&$db->slots[$slotId]->status==='free','resolution refunds original price and frees slot');
check($db->bookings[$id]->resolved_by===99&&$db->bookings[$id]->resolved_at&&str_contains($db->bookings[$id]->cancel_reason,'Занятие не было проведено'),'admin and explanation recorded');
$balance=$db->wallets[20];$count=count($db->entries);
$r=resolveDispute(99,$id,'refund','repeat');check($r->success&&$db->wallets[20]===$balance&&count($db->entries)===$count,'repeat resolution cannot duplicate refund');
$r=resolveDispute(99,$id,'complete');check(!$r->success,'resolved refund cannot become payment');
$r=request(20,'book',['slot'=>(string)$slotId,'request'=>'dispute-two']);check($r->success,'student rebooks after resolved refund');
$id=max(array_keys($db->bookings));
$db->bookings[$id]->start_at=gmdate('Y-m-d H:i:s',time()-7200);$db->bookings[$id]->end_at=gmdate('Y-m-d H:i:s',time()-3600);
$r=request(10,'confirm',['booking'=>(string)$id]);check($r->success,'one side confirms before claim');
$r=request(20,'dispute',['booking'=>(string)$id,'reason'=>'Урок не проведён']);check($r->success,'dispute allowed while waiting second confirmation');
$db->failJournal=true;
$r=resolveDispute(99,$id,'complete');check(!$r->success&&$db->bookings[$id]->booking_status==='disputed'&&$db->wallets[10]===$tutorBalance,'failed admin payment rolls back resolution');
$db->failJournal=false;
$r=resolveDispute(99,$id,'complete','Проведение подтверждено материалами');check($r->success,'admin resolves by completion');
check($db->bookings[$id]->booking_status==='completed'&&$db->bookings[$id]->payment_status==='released'&&$db->wallets[10]===\TutorMarket\Wallet::money(\TutorMarket\Wallet::cents($tutorBalance)+4500),'admin completion pays original price once');
$balance=$db->wallets[10];$count=count($db->entries);
$r=resolveDispute(99,$id,'complete');check($r->success&&$db->wallets[10]===$balance&&count($db->entries)===$count,'repeat admin completion pays once');
$r=resolveDispute(99,$id,'refund');check(!$r->success,'resolved completion cannot refund');
$r=request(20,'rate',['booking'=>(string)$id,'rating'=>'4']);check($r->success,'admin-verified completed lesson can be rated');
}

namespace {
function get_userdata($id) {return (object)['display_name'=>'User '.$id];}
$r=resolveDispute(99,2,'refund');check(!$r->success,'admin cannot resolve an undisputed lesson');
$r=request(20,'dispute',['booking'=>'2','reason'=>'test']);check(!$r->success,'completed lesson cannot reopen as dispute');
$db->bookings[99]=clone $db->bookings[$id];$db->bookings[99]->id=99;$db->bookings[99]->booking_status='disputed';$db->bookings[99]->resolved_by=null;$db->bookings[99]->resolved_at=null;$db->bookings[99]->payment_status='unpaid';$db->bookings[99]->cancel_reason='Legacy claim';
$entries=count($db->entries);$balances=$db->wallets;
$r=resolveDispute(99,99,'refund');check($r->success&&count($db->entries)===$entries&&$db->wallets===$balances,'legacy unpaid dispute creates no refund money');
$db->bookings[100]=clone $db->bookings[99];$db->bookings[100]->id=100;$db->bookings[100]->booking_status='disputed';$db->bookings[100]->resolved_by=null;$db->bookings[100]->resolved_at=null;$db->bookings[100]->cancel_reason='<script>unsafe</script>';
$GLOBALS['user']=99;
ob_start();\TutorMarket\Disputes::page();$html=ob_get_clean();
check(str_contains($html,'name="decision" required')&&str_contains($html,'name="comment" required')&&str_contains($html,'value="refund"')&&str_contains($html,'value="complete"'),'admin queue renders resolution form');
check(str_contains($html,'&lt;script&gt;unsafe&lt;/script&gt;')&&!str_contains($html,'<script>unsafe</script>'),'admin queue escapes complaint text');
$GLOBALS['user']=20;
ob_start();\TutorMarket\Disputes::page();$html=ob_get_clean();check($html==='','admin queue hidden from student');
}

namespace {
$r=resolveDispute(98,100,'refund','Решение администратора маркетплейса');
check($r->success&&$db->bookings[100]->resolved_by===98,'marketplace manager can resolve disputes without WordPress settings capability');
}

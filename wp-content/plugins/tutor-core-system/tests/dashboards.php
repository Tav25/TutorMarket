<?php
// Role isolation, financial buckets and cabinet navigation on WordPress fixtures.
require dirname(__DIR__,3).'/themes/tutor-market-theme/tests/theme.php';
use TutorMarket\Dashboard;
use TutorMarket\StudentDashboard;
use TutorMarket\TutorDashboard;
use TutorMarket\Schedule;
use TutorMarket\Wallet;

class CabinetDB extends FakeDB {
    public int $reads=0;
    public function get_var($key){
        $this->reads++;[$sql,$args]=$this->args[$key]??[$key,[]];
        if (str_contains($sql,'COUNT(*)')) return str_contains($sql,"booking_status='completed'")?'43':'21';
        if (str_contains($sql,'SELECT balance_cents')) return '10000';
        if (str_contains($sql,'SUM(remaining_units*unit_cents)')) return '7600';
        if (str_contains($sql,'SUM(price_cents)')) return str_contains($sql,"booking_status='disputed'")?'1900':'3800';
        return parent::get_var($key);
    }
    public function get_row($key){$this->reads++;return $GLOBALS['cabinet_next']??null;}
    public function get_results($key){
        $this->reads++;[$sql,$args]=$this->args[$key]??[$key,[]];
        if(str_contains($sql,'FROM packages'))return [(object)['id'=>7,'student_id'=>20,'tutor_id'=>10,'remaining_units'=>4,'quantity'=>5,'unit_cents'=>1900,'status'=>'open']];
        return parent::get_results($key);
    }
}
$GLOBALS['wpdb']=new CabinetDB;
$state=serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]);
$GLOBALS['actor']=20;$_GET=[];
$summary=Dashboard::summary(20,'student');
check($summary===['available'=>'100.00','held'=>'38.00','disputed'=>'19.00','packages'=>'76.00'],'free package and reserved money stay separate; dispute is subset');
foreach ([0,10,99] as $actor) {
    $GLOBALS['actor']=$actor;$reads=$GLOBALS['wpdb']->reads;
    check(str_contains(StudentDashboard::render(20),'Нет доступа'),'foreign role cannot read student cabinet: '.$actor);
    check(str_contains(Wallet::dashboard(20),'Нет доступа')&&str_contains(Schedule::dashboard(20),'Нет доступа'),'foreign role cannot read standalone money and lessons: '.$actor);
    check($GLOBALS['wpdb']->reads===$reads,'denied cabinet does not read financial tables: '.$actor);
}
$GLOBALS['actor']=20;$_GET=['student_tab'=>'profile','user_id'=>'10'];
$html=StudentDashboard::render(20);
check(str_contains($html,'user20@example.invalid')&&!str_contains($html,'user10@example.invalid'),'profile shows signed-in student regardless of requested user id');
$_GET=['student_tab'=>'packages'];$html=StudentDashboard::render(20);check(str_contains($html,'4 из 5')&&str_contains($html,'76.00 BYN'),'package section shows owned unused paid remainder');
$_GET=['student_tab'=>'unknown'];check(str_contains(StudentDashboard::render(20),'Следующий шаг к свободной речи'),'unknown student tab falls back to overview');
$GLOBALS['cabinet_next']=(object)['id'=>88,'student_id'=>20,'tutor_id'=>10,'start_at'=>'2030-12-03 12:00:00','end_at'=>'2030-12-03 13:00:00','booking_status'=>'scheduled','price_cents'=>1900,'topic'=>'Разговорная практика'];
update_user_meta(10,'_tcs_meetings',['google_meet'=>'https://meet.google.com/abc-defg-hij']);
$html=StudentDashboard::render(20);check(str_contains($html,'https://meet.google.com/abc-defg-hij'),'student next scheduled lesson exposes meeting contact');
foreach (['cancelled','completed','disputed'] as $status){$GLOBALS['cabinet_next']->booking_status=$status;check(!str_contains(StudentDashboard::render(20),'https://meet.google.com/abc-defg-hij'),'overview hides meeting contact for '.$status);}
$GLOBALS['cabinet_next']->booking_status='scheduled';
foreach (['overview','lessons','packages','finance','profile'] as $tab) renderPreview('student-'.$tab,'page-dashboard.php',get_post(3),20,['student_tab'=>$tab]);
$_GET=['student_tab'=>'lessons','lesson_filter'=>'completed','lesson_page'=>'2'];$html=StudentDashboard::render(20);
check(str_contains($html,'Страницы занятий')&&str_contains($html,'Проведённые'),'lesson filters and pagination render');
$queries=$GLOBALS['wpdb']->args;$selected=array_filter($queries,static fn($q)=>str_contains($q[0],"booking_status='completed'")&&str_contains($q[0],'ORDER BY start_at'));
check((bool)$selected,'status filter is applied to lesson query');
$_GET=['student_tab'=>'finance','operation_type'=>'refund','operation_page'=>'2'];$html=StudentDashboard::render(20);
check(str_contains($html,'Страницы операций')&&str_contains($html,'student_tab=finance')&&str_contains($html,'operation_type=refund')&&str_contains($html,'aria-current="page"'),'operation pagination retains finance route');
$queries=$GLOBALS['wpdb']->args;check((bool)array_filter($queries,static fn($q)=>str_contains($q[0],"entry_type IN ('refund','package_refund','reversal')")),'operation filter reaches query');
$GLOBALS['actor']=10;$_GET=[];$summary=Dashboard::summary(10,'tutor');check($summary['packages']==='0.00','tutor has no student package money bucket');
check(str_contains(TutorDashboard::render(10),'Доступно к выводу, BYN'),'tutor overview distinguishes earnings from expected payments');
$_GET=['tutor_tab'=>'finance','operation_type'=>'refund'];$html=TutorDashboard::render(10);
foreach (['topup','hold','package_buy','package_refund'] as $type) check(!str_contains($html,'<option value="'.$type.'"'),'student operation absent from tutor filter: '.$type);
foreach (['release','refund','withdrawal'] as $type) check(str_contains($html,'<option value="'.$type.'"'),'tutor operation present: '.$type);
check(str_contains($html,'name="action" value="tcs_wallet_withdraw"')&&str_contains($html,'max="100.00"'),'tutor withdrawal form capped by available wallet');
check((bool)array_filter($GLOBALS['wpdb']->args,static fn($q)=>str_contains($q[0],"entry_type IN ('refund','reversal')")&&str_contains($q[0],'tutor_id=%d')),'tutor refund filter combines refunds and reversed earnings for own lessons');
$_GET=['student_tab'=>'finance'];$GLOBALS['actor']=20;$html=StudentDashboard::render(20);
preg_match('~<nav class="mv-lesson-filters mv-wallet-filters"[^>]*>(.*?)</nav>~s',$html,$walletNav);
preg_match_all('~<a [^>]+>(.*?)</a>~s',$walletNav[1]??'',$walletTabs);
check($walletTabs[1]===['Все операции','Пополнения','Оплата и резерв','Возвраты']&&!str_contains($html,'<select name="operation_type">'),'student wallet has exactly four direct-link filters');
foreach (['topup'=>"entry_type='topup' AND LEFT(to_account,8)<>'package:'",'payment'=>"entry_type IN ('hold','package_buy') OR (entry_type='topup' AND LEFT(to_account,8)='package:')",'hold'=>"entry_type IN ('hold','package_buy')",'package_buy'=>"entry_type IN ('hold','package_buy')",'package_refund'=>"entry_type IN ('refund','package_refund','reversal')",'reversal'=>"entry_type IN ('refund','package_refund','reversal')"] as $type=>$sql) {
    $GLOBALS['wpdb']->args=[];$_GET=['student_tab'=>'finance','operation_type'=>$type];$html=StudentDashboard::render(20);
    check((bool)array_filter($GLOBALS['wpdb']->args,static fn($q)=>str_contains($q[0],$sql)),'student wallet grouping: '.$type);
}
check((bool)array_filter($GLOBALS['wpdb']->args,static fn($q)=>str_contains($q[0],"entry_type IN ('topup','hold','package_buy','refund','package_refund','reversal')")),'student history excludes tutor-side releases and withdrawals');
$GLOBALS['actor']=10;$_GET=[];
foreach (['overview','schedule','lessons','finance','profile'] as $tab)renderPreview('cabinet-tutor-'.$tab,'page-dashboard.php',get_post(3),10,['tutor_tab'=>$tab]);
// Remove only the contact fixture introduced by this test, then compare persisted state.
delete_user_meta(10,'_tcs_meetings');
if (empty($GLOBALS['meta'][10])) unset($GLOBALS['meta'][10]);
check($state===serialize([$GLOBALS['posts'],$GLOBALS['postmeta'],$GLOBALS['meta']]),'reading cabinets never mutates profiles or balances');

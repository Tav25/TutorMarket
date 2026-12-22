<?php
/** Standalone pure-plan test; does not need WordPress or a database. */
if (PHP_SAPI!=='cli') exit(2);
$l=__DIR__.'/../includes/DefenseConversation.php';
define('ABSPATH',__DIR__);
require $l;
$now=strtotime('2026-12-21 17:55:00 UTC');
$rows=TutorMarket\DefenseConversation::plan($now);
if(count($rows)!==22||count(array_unique(array_column($rows,'body')))!==22) throw new RuntimeException('Unexpected message count');
$dates=[];$prior=0;
foreach($rows as $i=>$row) {
    $at=strtotime($row['created_at'].' UTC');
    if($at<=$prior||$at>=$now||$row['sender']!==($i%2?'tutor':'student')) throw new RuntimeException('Time or sender invalid');
    if($row['read_at']!==null&&($row['read_at']<$row['created_at']||strtotime($row['read_at'].' UTC')>$now)) throw new RuntimeException('Invalid receipt');
    $dates[]=substr($row['created_at'],0,10);$prior=$at;
}
if(count(array_unique($dates))!==6||$rows[21]['read_at']!==null) throw new RuntimeException('Date grouping or receipt invalid');
echo "PASS: 22 unique messages, 6 dates, alternating roles, chronological receipts\n";

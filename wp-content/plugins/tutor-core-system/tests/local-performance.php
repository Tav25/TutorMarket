<?php
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
define('ABSPATH',__DIR__.'/');
require_once dirname(__DIR__).'/includes/LocalPerformance.php';
use TutorMarket\LocalPerformance;
$cases=[
    [true,'local','POST','/wp-admin/admin-post.php','tcs_login'],
    [true,'local','POST','/wp-admin/admin-post.php','tcs_register'],
    [false,'production','POST','/wp-admin/admin-post.php','tcs_login'],
    [false,'staging','POST','/wp-admin/admin-post.php','tcs_login'],
    [false,'local','GET','/wp-admin/admin-post.php','tcs_login'],
    [false,'local','POST','/wp-admin/admin-ajax.php','tcs_login'],
    [false,'local','POST','/wp-admin/admin-post.php','tcs_profile'],
    [false,'local','POST','/wp-admin/admin-post.php',['tcs_login']],
    [false,'local','POST','/wp-admin/admin-post.php',null],
];
foreach ($cases as $i=>[$expected,$environment,$method,$script,$action]) {
    if (LocalPerformance::matches($environment,$method,$script,$action)!==$expected) {
        fwrite(STDERR,"FAIL case $i\n");exit(1);
    }
}
echo 'PASS local auth request scope: '.count($cases)." cases\n";

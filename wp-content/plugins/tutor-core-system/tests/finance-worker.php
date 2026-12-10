<?php
if(PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||!getenv('MV_TEST_ALLOW_FIXTURES'))exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';if(wp_get_environment_type()!=='local')exit(2);
wp_set_current_user((int)$argv[1]);
try{$r=\TutorMarket\Finance::book((int)$argv[1],(int)$argv[2],1,(int)$argv[3],'Concurrent request',$argv[4]);echo json_encode(['ok'=>true,'result'=>$r]);}
catch(Throwable $e){echo json_encode(['ok'=>false,'message'=>$e->getMessage()]);}

<?php
if (PHP_SAPI !== 'cli') exit(2);
$config=dirname(__DIR__, 2).'/deploy/amvera/config.php';
$cases=[
    [''=>['production',true,null,null]],
    ['https://marlevox.example'=>['production',true,'https://marlevox.example','https://marlevox.example']],
    ['https://marlevox.example/'=>['production',true,'https://marlevox.example','https://marlevox.example']],
    ['https://marlevox.example:8443'=>['production',true,'https://marlevox.example:8443','https://marlevox.example:8443']],
];
function run_config(string $url,string $prefix=''): array {
    global $config;
    $code=$prefix.'require '.var_export($config,true).';echo json_encode([WP_ENVIRONMENT_TYPE,DISALLOW_FILE_EDIT,defined("WP_HOME")?WP_HOME:null,defined("WP_SITEURL")?WP_SITEURL:null]);';
    $process=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,array_merge(getenv(),['MARLEVOX_SITE_URL'=>$url]));
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);
    return [proc_close($process),$stdout,$stderr];
}
foreach($cases as$case)foreach($case as$url=>$expected){[$exit,$out]=run_config($url);if($exit!==0||json_decode($out,true)!==$expected)throw new RuntimeException('FAIL valid URL: '.$url);echo "PASS: valid deployment origin ".($url?:'(unset)')."\n";}
foreach(['http://example.com','https://user:password@example.com','https://user@example.com','https://example.com/path','https://example.com?query=1','https://example.com#fragment','javascript:alert(1)','not a URL']as$url){[$exit,$output,$error]=run_config($url);if($exit===0||!str_contains($output.$error,'MARLEVOX_SITE_URL must be'))throw new RuntimeException('FAIL invalid URL');echo "PASS: invalid deployment origin rejected\n";}
[$exit,$out]=run_config('',"define('WP_ENVIRONMENT_TYPE','staging');define('DISALLOW_FILE_EDIT',false);define('WP_HOME','https://custom.example');define('WP_SITEURL','https://custom.example');");
if($exit!==0||json_decode($out,true)!==['staging',false,'https://custom.example','https://custom.example'])throw new RuntimeException('Explicit configuration overwritten');
echo "PASS: explicitly supplied WordPress constants preserved\nALL DEPLOYMENT CONFIG CHECKS PASSED\n";

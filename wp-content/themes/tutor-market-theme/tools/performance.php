<?php
// Local diagnostic, CLI only. No account data or credentials in output.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$start=hrtime(true);
require_once dirname(__DIR__,4).'/wp-load.php';
$boot=(hrtime(true)-$start)/1e6;
if (wp_get_environment_type() !== 'local' || !is_blog_installed()) {
    fwrite(STDERR,"Local installed WordPress required.\n"); exit(1);
}
global $wpdb;
printf("PHP %s; WP %s; bootstrap %.1f ms; queries %d; peak %.1f MB\n",PHP_VERSION,get_bloginfo('version'),$boot,get_num_queries(),memory_get_peak_usage(true)/1048576);
printf("OPcache configured: %s; CLI enabled: %s (Apache may differ)\n",ini_get('opcache.enable')?'yes':'no',ini_get('opcache.enable_cli')?'yes':'no');
$times=[];
for($i=0;$i<5;$i++){
    $t=hrtime(true);
    if ((string)$wpdb->get_var('SELECT 1')!=='1') {fwrite(STDERR,"DB probe failed\n");exit(1);}
    $times[]=(hrtime(true)-$t)/1e6;
}
printf("DB SELECT 1: min %.1f ms, avg %.1f ms, max %.1f ms\n",min($times),array_sum($times)/count($times),max($times));
$rules=is_readable(ABSPATH.'.htaccess')?file_get_contents(ABSPATH.'.htaccess'):'';
printf("Rewrite file marker: %s\n",is_string($rules)&&str_contains($rules,'# BEGIN WordPress')&&str_contains($rules,'RewriteEngine On')&&str_contains($rules,'index.php [L]')?'present':'missing or nonstandard');
printf("Coursework seed: %s; error recorded: %s; cron disabled: %s\n",get_option('tcs_coursework_installed_v1')?'installed':'not marked installed',get_option('tcs_coursework_error_v1')?'yes':'no',defined('DISABLE_WP_CRON')&&DISABLE_WP_CRON?'yes':'no');
$parts=wp_parse_url(home_url('/'));
$host=$parts['host']??'localhost';
if(isset($parts['port'])) $host.=':'.$parts['port'];
$prefix=rtrim($parts['path']??'','/');
if(!function_exists('curl_init')) {fwrite(STDERR,"PHP curl unavailable.\n");exit(1);}
foreach(['/','/login/','/tutors/'] as $path){
    $ch=curl_init('http://127.0.0.1'.$prefix.$path);
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Host: '.$host],CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_PROXY=>'']);
    $body=curl_exec($ch);
    $i=curl_getinfo($ch);
    printf("%s: HTTP %d connect=%.3fs TTFB=%.3fs total=%.3fs bytes=%d%s\n",$path,$i['http_code'],$i['connect_time'],$i['starttransfer_time'],$i['total_time'],is_string($body)?strlen($body):0,$body===false?' request failed':'');
    curl_close($ch);
}

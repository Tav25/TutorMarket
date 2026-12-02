<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Local-only latency guard for the public authentication form handlers. */
final class LocalPerformance {
    private static int $adminStart=0;
    private static int $adminEnd=0;
    private static int $handlerStart=0;

    public static function matches(string $environment,string $method,string $script,mixed $action): bool {
        return $environment==='local' && $method==='POST'
            && basename($script)==='admin-post.php'
            && in_array($action,['tcs_login','tcs_register'],true);
    }

    public static function hooks(): void {
        if (!self::matches(wp_get_environment_type(),$_SERVER['REQUEST_METHOD']??'',
            $_SERVER['SCRIPT_NAME']??'',$_POST['action']??null)) return;

        add_action('admin_init',[self::class,'beginAdmin'],-1000);
        add_action('admin_init',[self::class,'endAdmin'],PHP_INT_MAX);
        foreach (['tcs_login','tcs_register'] as $action) {
            add_action('admin_post_nopriv_'.$action,[self::class,'beginHandler'],-1000);
            add_action('admin_post_'.$action,[self::class,'beginHandler'],-1000);
        }
        add_filter('wp_redirect',[self::class,'timing'],PHP_INT_MAX);
    }

    public static function beginAdmin(): void {
        self::$adminStart=hrtime(true);
        // Only this local login/registration request; leave normal admin and cron updates intact.
        foreach (['_maybe_update_core','_maybe_update_plugins','_maybe_update_themes'] as $callback) {
            $priority=has_action('admin_init',$callback);
            if ($priority!==false) remove_action('admin_init',$callback,$priority);
        }
    }

    public static function endAdmin(): void { self::$adminEnd=hrtime(true); }
    public static function beginHandler(): void { self::$handlerStart=hrtime(true); }

    public static function timing(string $location): string {
        if (!headers_sent()) {
            $now=hrtime(true);
            $timings=[];
            if (self::$adminStart && self::$adminEnd>=self::$adminStart) {
                $timings[]='admin_init;dur='.number_format((self::$adminEnd-self::$adminStart)/1e6,2,'.','');
            }
            if (self::$handlerStart) {
                $timings[]='auth_handler;dur='.number_format(($now-self::$handlerStart)/1e6,2,'.','');
            }
            if (isset($_SERVER['REQUEST_TIME_FLOAT'])) {
                $timings[]='request;dur='.number_format(max(0,(microtime(true)-(float)$_SERVER['REQUEST_TIME_FLOAT'])*1000),2,'.','');
            }
            if ($timings) header('Server-Timing: '.implode(', ',$timings),false);
        }
        return $location;
    }
}

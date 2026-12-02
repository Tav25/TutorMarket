<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Local-only latency guard for the public authentication form handlers. */
final class LocalPerformance {
    private static int $adminStart=0;
    private static int $adminEnd=0;
    private static int $handlerStart=0;
    private static int $redirectAt=0;
    private static int $shutdownAt=0;
    private static int $cronRemoved=0;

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
        // WP 6.9+ may spawn its loopback HTTP request during shutdown.
        // Leave scheduled events untouched; ordinary page requests still spawn cron.
        add_action('shutdown',[self::class,'beginShutdown'],-1000);
        add_action('shutdown',[self::class,'endShutdown'],PHP_INT_MAX);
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

    public static function beginShutdown(): void {
        self::$shutdownAt=hrtime(true);
        foreach (['_wp_cron','wp_cron'] as $callback) {
            while (($priority=has_action('shutdown',$callback))!==false) {
                if (!remove_action('shutdown',$callback,$priority)) break;
                self::$cronRemoved++;
            }
        }
        // This is a response header only when Apache has not sent the response yet.
        if (!headers_sent() && self::$redirectAt) {
            header('Server-Timing: redirect_to_shutdown;dur='.number_format((self::$shutdownAt-self::$redirectAt)/1e6,2,'.',''),false);
        }
    }

    public static function endShutdown(): void {
        $now=hrtime(true);
        $duration=isset($_SERVER['REQUEST_TIME_FLOAT'])?max(0,(microtime(true)-(float)$_SERVER['REQUEST_TIME_FLOAT'])*1000):0;
        $shutdown=self::$shutdownAt?($now-self::$shutdownAt)/1e6:0;
        $tail=self::$redirectAt?($now-self::$redirectAt)/1e6:0;
        if (!headers_sent()) {
            header('Server-Timing: shutdown;dur='.number_format($shutdown,2,'.','').', php_end;dur='.number_format($duration,2,'.',''),false);
        }
        // No usernames, passwords, cookies, request bodies, or URLs in diagnostics.
        error_log(sprintf('[TutorMarket perf] php_end=%.2fms shutdown=%.2fms redirect_tail=%.2fms cron_callbacks_removed=%d', $duration,$shutdown,$tail,self::$cronRemoved));
    }

    public static function timing(string $location): string {
        self::$redirectAt=hrtime(true);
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

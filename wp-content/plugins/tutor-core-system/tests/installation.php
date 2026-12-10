<?php
// Local CLI only. Never callable over HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once (getenv('MV_TEST_WP_ROOT')?:dirname(__DIR__,4)).'/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (wp_get_environment_type() !== 'local' || !is_blog_installed() || is_multisite()) {
    fwrite(STDERR, "An installed, single-site local WordPress is required.\n");
    exit(1);
}
$plugin = 'tutor-core-system/tutor-core-system.php';
$failed = 0;
function check_install(bool $pass, string $label): void {
    global $failed;
    if (!$pass) $failed++;
    echo ($pass ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
}
try {
    if (in_array('--activate', $argv, true)) {
        if (!is_plugin_active($plugin)) {
            $admins = get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
            if (!$admins) throw new RuntimeException('Administrator not found');
            wp_set_current_user((int)$admins[0]);
            $result = activate_plugin($plugin);
            if (is_wp_error($result)) throw new RuntimeException('Activation failed: '.$result->get_error_code());
        }
        echo "[PASS] Plugin active; start a fresh PHP process for runtime checks.".PHP_EOL;
        exit(0);
    }
    if (!is_plugin_active($plugin)) throw new RuntimeException('Plugin inactive. Run with --activate first.');
    if (!class_exists(\TutorMarket\Core::class)) throw new RuntimeException('Plugin bootstrap missing');
    if (in_array('--repair-pages', $argv, true)) {
        $admins = get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
        if (!$admins) throw new RuntimeException('Administrator not found');
        wp_set_current_user((int)$admins[0]);
        // Only create missing pages; never overwrite existing page content.
        \TutorMarket\Core::pages();
    }
    check_install(is_plugin_active($plugin), 'Plugin active');
    check_install(class_exists(\TutorMarket\Database::class), 'Database class loaded');
    check_install((int)get_option('marlevox_schema_version') === \TutorMarket\Database::VERSION, 'Schema version');
    global $wpdb;
    $unique = [
        'wallets'=>['PRIMARY'=>'user_id'],
        'slots'=>['tutor_start'=>'tutor_id,start_at'],
        'bookings'=>['student_request'=>'student_id,request_id'],
        'wallet_transactions'=>['operation_key'=>'operation_key'],
        'packages'=>[],
        'requests'=>['user_action_request'=>'user_id,action,request_key'],
    ];
    foreach (\TutorMarket\Database::TABLES as $suffix) {
        $table=\TutorMarket\Database::table($suffix);
        $engine=$wpdb->get_var($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
        check_install(strtoupper((string)$engine)==='INNODB', $table.' (InnoDB)');
        foreach ($unique[$suffix] as $index=>$columns) {
            $actual=$wpdb->get_var($wpdb->prepare(
                "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND INDEX_NAME=%s AND NON_UNIQUE=0",
                $table,$index));
            check_install($actual===$columns, $table.' unique '.$index);
        }
    }
    foreach (['student','tutor'] as $name) {
        $role=get_role('tcs_'.$name);
        check_install($role && $role->has_cap('tcs_'.$name) && !$role->has_cap('manage_options'), 'Role '.$name);
    }
    foreach (['login'=>'tcs_login','register'=>'tcs_register','dashboard'=>'tcs_dashboard','tutors'=>'tcs_catalog'] as $slug=>$shortcode) {
        $page=get_page_by_path($slug,OBJECT,'page');
        check_install(shortcode_exists($shortcode), 'Shortcode '.$shortcode.' registered');
        $valid=$page && $page->post_status==='publish' && has_shortcode($page->post_content,$shortcode);
        check_install((bool)$valid, 'Page /'.$slug.'/');
        if (!$valid) {
            echo '  Detail: '.(!$page ? 'page not found' : 'ID='.$page->ID.' status='.$page->post_status.'; expected shortcode ['.$shortcode.']').PHP_EOL;
        }
    }
    check_install((bool)get_option('permalink_structure'),'Pretty permalinks enabled');
    echo 'WordPress: '.get_bloginfo('version').'; TutorMarket: '.\TutorMarket\VERSION.PHP_EOL;
    echo 'Failed checks: '.$failed.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Installation check failed: '.$e->getMessage().PHP_EOL);
    exit(1);
}
exit($failed ? 1 : 0);

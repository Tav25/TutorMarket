<?php
// Loaded by WORDPRESS_CONFIG_EXTRA in the official WordPress image.
if (!defined('WP_ENVIRONMENT_TYPE')) define('WP_ENVIRONMENT_TYPE', 'production');
if (!defined('DISALLOW_FILE_EDIT')) define('DISALLOW_FILE_EDIT', true);
if (getenv('MARLEVOX_BACKGROUND_CRON') === '1' && !defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);

// Optional canonical HTTPS address. Do not derive it from an untrusted Host header.
$marlevoxUrl = getenv('MARLEVOX_SITE_URL');
if (is_string($marlevoxUrl) && $marlevoxUrl !== '') {
    $marlevoxUrl = rtrim($marlevoxUrl, '/');
    $marlevoxParts = parse_url($marlevoxUrl);
    if (filter_var($marlevoxUrl, FILTER_VALIDATE_URL) === false
        || ($marlevoxParts['scheme'] ?? '') !== 'https'
        || isset($marlevoxParts['user']) || isset($marlevoxParts['pass'])
        || isset($marlevoxParts['query']) || isset($marlevoxParts['fragment'])
        || !empty($marlevoxParts['path'])) {
        throw new RuntimeException('MARLEVOX_SITE_URL must be an HTTPS origin without credentials, path, query or fragment.');
    }
    if (!defined('WP_HOME')) define('WP_HOME', $marlevoxUrl);
    if (!defined('WP_SITEURL')) define('WP_SITEURL', $marlevoxUrl);
}
unset($marlevoxUrl, $marlevoxParts);

// On-demand timing probe for public pages. The response exposes durations and counts only.
if (PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && ($_SERVER['HTTP_X_MARLEVOX_TIMING'] ?? '') === '1') {
    if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
    $mvStart = microtime(true);
    $mvCpu = static function(): float {
        $usage = getrusage();
        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
    };
    $mvStartCpu = $mvCpu();
    $mvPhase = [];
    foreach (['muplugins_loaded', 'plugins_loaded', 'init', 'wp_loaded', 'template_redirect', 'wp_head', 'wp_footer'] as $mvHook) {
        $GLOBALS['wp_filter'][$mvHook][PHP_INT_MAX][] = [
            'function' => static function() use (&$mvPhase, $mvHook, $mvStart): void {
                $mvPhase[$mvHook] = (microtime(true) - $mvStart) * 1000;
            },
            'accepted_args' => 0,
        ];
    }
    ob_start(static function(string $body) use (&$mvPhase, $mvStart, $mvCpu, $mvStartCpu): string {
        if (headers_sent()) return $body;
        global $wpdb;
        $queryTimes = array_column($wpdb->queries ?? [], 1);
        $timings = [
            'before_config' => ($mvStart - ($_SERVER['REQUEST_TIME_FLOAT'] ?? $mvStart)) * 1000,
            'php' => (microtime(true) - $mvStart) * 1000,
            'cpu' => $mvCpu() - $mvStartCpu,
            'sql' => array_sum($queryTimes) * 1000,
            'sql_max' => $queryTimes ? max($queryTimes) * 1000 : 0,
        ] + $mvPhase;
        $metrics = ['queries;desc="' . count($queryTimes) . '"'];
        foreach ($timings as $label => $ms) {
            $metrics[] = $label . ';dur=' . number_format($ms, 1, '.', '');
        }
        header('Server-Timing: ' . implode(', ', $metrics), false);
        return $body;
    });
}

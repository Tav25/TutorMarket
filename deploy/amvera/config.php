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

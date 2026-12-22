#!/bin/sh
set -eu

if [ "${1:-}" = 'apache2-marlevox' ] || [ "${1:-}" = 'apache2-foreground' ]; then
    # Only the two Git-managed directories are replaced. Uploads and other plugins stay intact.
    source_root=/usr/src/wordpress/wp-content
    web_root=/var/www/html/wp-content
    test -f "$source_root/plugins/tutor-core-system/tutor-core-system.php"
    test -f "$source_root/themes/tutor-market-theme/style.css"
    mkdir -p "$web_root/plugins" "$web_root/themes" "$web_root/uploads"
    for managed in plugins/tutor-core-system themes/tutor-market-theme; do
        rm -rf "$web_root/$managed"
        cp -a "$source_root/$managed" "$web_root/$managed"
    done
    chown www-data:www-data "$web_root/uploads"
fi

# One-time authenticated import. This runs before Apache, never via an HTTP endpoint.
if [ "${1:-}" = 'apache2-marlevox' ] && [ -n "${MARLEVOX_MIGRATION_KEY:-}" ] && [ -f /var/www/html/wp-content/uploads/marlevox-migration-645fb463.bin ]; then
    if ! php <<'MARLEVOX_MIGRATION_PHP'
<?php
ini_set('display_errors', '0');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$phase = 'authenticate archive';
$path = '/var/www/html/wp-content/uploads/marlevox-migration-645fb463.bin';
$db = null;
try {
    $hex = getenv('MARLEVOX_MIGRATION_KEY');
    if (!is_string($hex) || !preg_match('/^[0-9a-f]{64}$/D', $hex)) {
        throw new RuntimeException('Invalid key');
    }
    $blob = file_get_contents($path);
    if ($blob === false || strlen($blob) < 29 || strlen($blob) > 4000000) {
        throw new RuntimeException('Invalid archive size');
    }
    $plain = openssl_decrypt(substr($blob, 12, -16), 'aes-256-gcm', hex2bin($hex),
        OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, -16), 'MarleVox-645fb463');
    if ($plain === false) {
        throw new RuntimeException('Authentication failed');
    }
    $data = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
    unset($plain, $blob, $hex);
    $expected = [
        'wp_commentmeta'=>0,'wp_comments'=>1,'wp_links'=>0,
        'wp_marlevox_bookings'=>369,'wp_marlevox_conversations'=>4,
        'wp_marlevox_messages'=>28,'wp_marlevox_packages'=>2,'wp_marlevox_requests'=>14,
        'wp_marlevox_slots'=>507,'wp_marlevox_wallet_transactions'=>774,'wp_marlevox_wallets'=>64,
        'wp_options'=>158,'wp_postmeta'=>158,'wp_posts'=>24,'wp_term_relationships'=>19,
        'wp_term_taxonomy'=>12,'wp_termmeta'=>0,'wp_terms'=>12,'wp_usermeta'=>1043,'wp_users'=>65
    ];
    if (array_keys($data) !== array_keys($expected)) {
        throw new RuntimeException('Unexpected snapshot tables');
    }
    $stage = 'mvst_645fb463_';
    $backup = 'mvbak_645fb463_';
    $q = static fn(string $name): string => chr(96) . $name . chr(96);
    $phase = 'connect to configured database';
    if (getenv('WORDPRESS_DB_HOST') !== 'run-marlevox-db:3306' ||
        getenv('WORDPRESS_DB_NAME') !== 'marlevox' ||
        getenv('WORDPRESS_DB_USER') !== 'marlevox') {
        throw new RuntimeException('Unexpected database destination');
    }
    $db = new mysqli('run-marlevox-db', getenv('WORDPRESS_DB_USER'), getenv('WORDPRESS_DB_PASSWORD'),
        getenv('WORDPRESS_DB_NAME'), 3306);
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION time_zone='+00:00', sql_mode='NO_AUTO_VALUE_ON_ZERO'");
    if ((int)$db->query("SELECT GET_LOCK('marlevox_migration_645fb463', 1)")->fetch_row()[0] !== 1) {
        throw new RuntimeException('Migration already running');
    }
    $phase = 'inspect cloud schema';
    $existing = [];
    foreach ($db->query('SHOW FULL TABLES') as $row) {
        $values = array_values($row);
        $existing[$values[0]] = $values[1];
    }
    foreach (array_keys($existing) as $table) {
        if (str_starts_with($table, $stage) || str_starts_with($table, $backup)) {
            throw new RuntimeException('Previous migration objects present; refusing to overwrite');
        }
        if (str_starts_with($table, 'wp_') && ($existing[$table] !== 'BASE TABLE' || !preg_match('/^wp_[a-z0-9_]+$/D', $table))) {
            throw new RuntimeException('Unexpected WordPress object; preserve current database');
        }
    }
    $originals = array_filter(array_keys($existing), static fn($t) => str_starts_with($t, 'wp_'));
    foreach (['wp_users','wp_options','wp_posts'] as $required) {
        if (($existing[$required] ?? null) !== 'BASE TABLE') {
            echo '[marlevox-migration] cloud schema lacks required '.$required.PHP_EOL;
            throw new RuntimeException('Missing core original table');
        }
    }
    echo '[marlevox-migration] original tables: '.implode(', ', $originals).PHP_EOL;
    if ((int)$db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()")->fetch_row()[0] !== 0 ||
        (int)$db->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")->fetch_row()[0] !== 0) {
        echo '[marlevox-migration] cloud schema contains triggers or foreign keys; manual review required'.PHP_EOL;
        throw new RuntimeException('Unexpected triggers or foreign keys');
    }
    $phase = 'create and validate staging tables';
    foreach ($expected as $name => $count) {
        $table = $data[$name];
        if ($table['count'] !== $count || !str_starts_with($table['ddl'], 'CREATE TABLE '.$q($name).' (')) {
            throw new RuntimeException('Manifest mismatch');
        }
        $db->query('CREATE TABLE '.$q($stage.$name).substr($table['ddl'], strlen('CREATE TABLE '.$q($name))));
        foreach ($table['inserts'] as $sql) {
            $head = 'INSERT INTO '.$q($name).' VALUES ';
            if (!str_starts_with($sql, $head)) {
                throw new RuntimeException('Unexpected insert');
            }
            $db->query('INSERT INTO '.$q($stage.$name).' VALUES '.substr($sql, strlen($head)));
        }
        if ((int)$db->query('SELECT COUNT(*) FROM '.$q($stage.$name))->fetch_row()[0] !== $count) {
            throw new RuntimeException('Staging count mismatch');
        }
    }
    $phase = 'atomically swap tables, retaining originals';
    $rename = [];
    $oldCounts = [];
    foreach ($originals as $name) {
        $oldCounts[$name] = (int)$db->query('SELECT COUNT(*) FROM '.$q($name))->fetch_row()[0];
        $rename[] = $q($name).' TO '.$q($backup.$name);
    }
    foreach ($expected as $name => $count) {
        $rename[] = $q($stage.$name).' TO '.$q($name);
    }
    $db->query('RENAME TABLE '.implode(', ', $rename));
    $phase = 'verify migrated and backup tables';
    foreach ($expected as $name => $count) {
        if ((int)$db->query('SELECT COUNT(*) FROM '.$q($name))->fetch_row()[0] !== $count) {
            throw new RuntimeException('Post-swap count mismatch; originals retained');
        }
    }
    foreach ($oldCounts as $name => $count) {
        if ((int)$db->query('SELECT COUNT(*) FROM '.$q($backup.$name))->fetch_row()[0] !== $count) {
            throw new RuntimeException('Backup count changed; originals retained');
        }
    }
    echo '[marlevox-migration] SUCCESS; '.count($originals).' original tables retained under '.$backup.PHP_EOL;
    echo '[marlevox-migration] verified counts: '.json_encode($expected).PHP_EOL;
    if (!unlink($path)) {
        echo '[marlevox-migration] encrypted payload cleanup pending'.PHP_EOL;
    }
} catch (Throwable $e) {
    // Never log SQL text, passwords, payload or exception messages.
    echo '[marlevox-migration] STOP at '.$phase.'; error code '.(int)$e->getCode().'; no original tables dropped'.PHP_EOL;
    exit(1);
} finally {
    if ($db instanceof mysqli) {
        $db->close();
    }
}
MARLEVOX_MIGRATION_PHP
    then
        echo '[marlevox-migration] Import requires review; starting normal application without retrying in this process.' >&2
    fi
fi

# Retain the official image's database configuration, initial core copy and Apache setup.
if [ "${1:-}" = 'apache2-marlevox' ]; then
    export MARLEVOX_BACKGROUND_CRON=1
fi
exec docker-entrypoint.sh "$@"

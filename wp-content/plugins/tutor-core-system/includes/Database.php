<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Database {
    public const VERSION=3;
    public const TABLES=['wallets','slots','bookings','wallet_transactions','packages','requests'];
    public static function table(string $suffix): string {
        global $wpdb;
        if (!in_array($suffix,self::TABLES,true)) throw new \InvalidArgumentException('Unknown table');
        return $wpdb->prefix.'marlevox_'.$suffix;
    }
    public static function now(): string {return gmdate('Y-m-d H:i:s');}
    public static function query(string $sql): int {
        global $wpdb;$result=$wpdb->query($sql);
        if ($result===false) throw new \RuntimeException('Database operation failed');
        return $result;
    }
    public static function ensureWallet(int $user): void {
        global $wpdb;$w=self::table('wallets');$now=self::now();
        self::query($wpdb->prepare("INSERT INTO $w (user_id,balance_cents,created_at,updated_at) VALUES (%d,0,%s,%s) ON DUPLICATE KEY UPDATE user_id=user_id",$user,$now,$now));
    }
    public static function transaction(callable $work): mixed {
        global $wpdb;self::query('START TRANSACTION');
        try {$result=$work();self::query('COMMIT');return $result;}
        catch (\Throwable $e) {$wpdb->query('ROLLBACK');throw $e;}
    }
    public static function migrate(): void {
        global $wpdb;$version=(int)get_option('marlevox_schema_version',0);
        if ($version>self::VERSION) throw new \RuntimeException('Database schema is newer than plugin');
        if ($version===self::VERSION) return;
        $lock='mv_schema_'.md5($wpdb->prefix);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,30)',$lock))!==1) throw new \RuntimeException('Database migration busy');
        try {
            wp_cache_delete('marlevox_schema_version','options');
            $current=(int)get_option('marlevox_schema_version',0);
            if ($current===self::VERSION) return;
            if ($current===2) {CurrencyMigration::run();return;}
            require_once ABSPATH.'wp-admin/includes/upgrade.php';$charset=$wpdb->get_charset_collate();
            $w=self::table('wallets');$s=self::table('slots');$b=self::table('bookings');$j=self::table('wallet_transactions');$p=self::table('packages');$r=self::table('requests');
            $sql=[
"CREATE TABLE $w (
 user_id bigint unsigned NOT NULL,
 balance_cents bigint NOT NULL DEFAULT 0,
 created_at datetime NOT NULL,
 updated_at datetime NOT NULL,
 PRIMARY KEY  (user_id)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $s (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 tutor_id bigint unsigned NOT NULL,
 start_at datetime NOT NULL,
 end_at datetime NOT NULL,
 status varchar(16) NOT NULL DEFAULT 'free',
 booking_id bigint unsigned DEFAULT NULL,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY tutor_start (tutor_id,start_at),
 KEY availability (tutor_id,status,start_at),
 KEY booking_id (booking_id)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $b (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 student_id bigint unsigned NOT NULL,
 tutor_id bigint unsigned NOT NULL,
 start_at datetime NOT NULL,
 end_at datetime NOT NULL,
 duration_minutes smallint unsigned NOT NULL DEFAULT 60,
 rate_cents bigint NOT NULL,
 price_cents bigint NOT NULL,
 package_id bigint unsigned DEFAULT NULL,
 booking_status varchar(16) NOT NULL DEFAULT 'scheduled',
 payment_status varchar(16) NOT NULL DEFAULT 'held',
 topic varchar(500) NOT NULL DEFAULT '',
 tutor_confirmed_at datetime DEFAULT NULL,
 student_confirmed_at datetime DEFAULT NULL,
 completed_at datetime DEFAULT NULL,
 tutor_rating tinyint unsigned DEFAULT NULL,
 student_rating tinyint unsigned DEFAULT NULL,
 review_text text,
 cancel_reason text,
 request_id varchar(64) NOT NULL,
 request_hash char(64) NOT NULL,
 created_at datetime NOT NULL,
 updated_at datetime NOT NULL,
 resolved_by bigint unsigned DEFAULT NULL,
 resolved_at datetime DEFAULT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY student_request (student_id,request_id),
 KEY tutor_start (tutor_id,start_at),
 KEY student_start (student_id,start_at),
 KEY package_id (package_id),
 KEY state (booking_status,payment_status)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $j (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 operation_key varchar(160) NOT NULL,
 entry_type varchar(32) NOT NULL,
 user_id bigint unsigned NOT NULL,
 booking_id bigint unsigned DEFAULT NULL,
 package_id bigint unsigned DEFAULT NULL,
 from_account varchar(80) NOT NULL,
 to_account varchar(80) NOT NULL,
 amount_cents bigint NOT NULL,
 delta_cents bigint NOT NULL DEFAULT 0,
 balance_after_cents bigint DEFAULT NULL,
 actor_id bigint unsigned NOT NULL,
 request_hash char(64) DEFAULT NULL,
 reason text,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY operation_key (operation_key),
 KEY user_history (user_id,id),
 KEY booking_id (booking_id)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $p (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 student_id bigint unsigned NOT NULL,
 tutor_id bigint unsigned NOT NULL,
 rate_cents bigint NOT NULL,
 unit_cents bigint NOT NULL,
 quantity smallint unsigned NOT NULL,
 discount_percent tinyint unsigned NOT NULL,
 remaining_units smallint unsigned NOT NULL,
 status varchar(16) NOT NULL DEFAULT 'open',
 created_at datetime NOT NULL,
 updated_at datetime NOT NULL,
 PRIMARY KEY  (id),
 KEY package_lookup (student_id,tutor_id,status)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $r (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 user_id bigint unsigned NOT NULL,
 action varchar(32) NOT NULL,
 request_key varchar(64) NOT NULL,
 request_hash char(64) NOT NULL,
 result_json longtext NOT NULL,
 created_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY user_action_request (user_id,action,request_key)
) ENGINE=InnoDB $charset;"
            ];
            foreach ($sql as $statement) {dbDelta($statement);if ($wpdb->last_error) throw new \RuntimeException('Schema migration failed');}
            foreach (self::TABLES as $suffix) {
                $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',self::table($suffix)));
                if (strtoupper((string)$engine)!=='INNODB') throw new \RuntimeException('Required InnoDB table missing');
            }
            // A v2 installation already imported its historical TutorMarket data.
            if ((int)get_option('marlevox_schema_version',0)<2) LegacyImport::run();
            CurrencyMigration::run();
        } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    }
}

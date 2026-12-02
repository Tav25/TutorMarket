<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Database {
    public const VERSION = 1;
    public const TABLES = ['wallets','slots','bookings','wallet_transactions','packages'];

    public static function table(string $suffix): string {
        global $wpdb;
        if (!in_array($suffix, self::TABLES, true)) {
            throw new \InvalidArgumentException('Unknown table');
        }
        return $wpdb->prefix . 'tutor_' . $suffix;
    }

    public static function migrate(): void {
        global $wpdb;
        if ((int) get_option('tcs_schema_version', 0) > self::VERSION) {
            throw new \RuntimeException('Database schema is newer than plugin');
        }
        if ((int) get_option('tcs_schema_version', 0) === self::VERSION) return;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $w=self::table('wallets'); $s=self::table('slots'); $b=self::table('bookings');
        $j=self::table('wallet_transactions'); $p=self::table('packages');
        $sql = [
"CREATE TABLE $w (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 user_id bigint unsigned NOT NULL,
 balance_byn decimal(12,2) NOT NULL DEFAULT 0.00,
 created_at datetime NOT NULL,
 updated_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY user_id (user_id)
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
 duration_minutes smallint unsigned NOT NULL,
 hourly_rate_byn decimal(12,2) NOT NULL,
 total_price_byn decimal(12,2) NOT NULL,
 package_id bigint unsigned DEFAULT NULL,
 package_unit_no smallint unsigned DEFAULT NULL,
 booking_status varchar(16) NOT NULL DEFAULT 'scheduled',
 payment_status varchar(16) NOT NULL DEFAULT 'held',
 tutor_confirmed_at datetime DEFAULT NULL,
 student_confirmed_at datetime DEFAULT NULL,
 tutor_rating tinyint unsigned DEFAULT NULL,
 student_rating tinyint unsigned DEFAULT NULL,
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
 KEY package_unit (package_id,package_unit_no),
 KEY state (booking_status,payment_status)
) ENGINE=InnoDB $charset;",
"CREATE TABLE $j (
 id bigint unsigned NOT NULL AUTO_INCREMENT,
 operation_key varchar(160) NOT NULL,
 entry_type varchar(32) NOT NULL,
 user_id bigint unsigned NOT NULL,
 booking_id bigint unsigned DEFAULT NULL,
 package_id bigint unsigned DEFAULT NULL,
 delta_byn decimal(12,2) NOT NULL,
 balance_after_byn decimal(12,2) NOT NULL,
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
 duration_minutes smallint unsigned NOT NULL,
 original_units smallint unsigned NOT NULL,
 total_price_byn decimal(12,2) NOT NULL,
 hourly_rate_byn decimal(12,2) NOT NULL,
 discount_percent tinyint unsigned NOT NULL,
 remaining_units smallint unsigned NOT NULL,
 remaining_byn decimal(12,2) NOT NULL,
 topup_request_id varchar(64) NOT NULL,
 created_at datetime NOT NULL,
 updated_at datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY student_request (student_id,topup_request_id),
 KEY package_lookup (student_id,tutor_id,duration_minutes)
) ENGINE=InnoDB $charset;"
        ];
        foreach ($sql as $statement) {
            dbDelta($statement);
            if ($wpdb->last_error) throw new \RuntimeException('Schema migration failed');
        }
        foreach (self::TABLES as $suffix) {
            $name = self::table($suffix);
            $engine = $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $name
            ));
            if (strtoupper((string)$engine) !== 'INNODB') throw new \RuntimeException('Required InnoDB table missing: '.$suffix);
        }
        update_option('tcs_schema_version', self::VERSION, false);
    }

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }

    public static function ensureWallet(int $userId): void {
        global $wpdb;
        $table = self::table('wallets');
        $now = self::now();
        self::query($wpdb->prepare("INSERT INTO $table (user_id,balance_byn,created_at,updated_at) VALUES (%d,0,%s,%s) ON DUPLICATE KEY UPDATE user_id=user_id", $userId,$now,$now));
    }

    public static function query(string $sql): int {
        global $wpdb;
        $result=$wpdb->query($sql);
        if ($result === false) throw new \RuntimeException('Database operation failed');
        return $result;
    }

    public static function transaction(callable $work): mixed {
        global $wpdb;
        self::query('START TRANSACTION');
        try {
            $result=$work();
            self::query('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }
}

<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** One-time redenomination of the active USD ledger to BYN at 1:3. */
final class CurrencyMigration {
    private const FACTOR=3;
    private const FIELDS=[
        'wallets'=>['balance_cents'],
        'bookings'=>['rate_cents','price_cents'],
        'packages'=>['rate_cents','unit_cents'],
        'wallet_transactions'=>['amount_cents','delta_cents','balance_after_cents'],
    ];

    private static function save(string $table,array $data,array $where): void {
        global $wpdb;
        if ($wpdb->update($table,$data,$where)===false) throw new \RuntimeException('Currency migration write failed');
    }

    private static function rows(string $sql): array {
        global $wpdb;$rows=$wpdb->get_results($sql);
        if ($wpdb->last_error || !is_array($rows)) throw new \RuntimeException('Currency migration read failed');
        return $rows;
    }

    private static function decimal(string $value): string {
        if ($value==='') return '';
        return Wallet::money(Wallet::cents($value)*self::FACTOR);
    }

    private static function option(string $name,mixed $value): void {
        global $wpdb;
        Database::query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",$name,maybe_serialize($value)));
    }

    /** Caller holds the schema lock. All writes, including the version, commit together. */
    public static function run(): void {
        global $wpdb;
        foreach (array_merge([$wpdb->options,$wpdb->posts,$wpdb->postmeta,$wpdb->usermeta],array_map([Database::class,'table'],Database::TABLES)) as $table) {
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
            if (strtoupper((string)$engine)!=='INNODB') throw new \RuntimeException('Currency migration requires InnoDB');
        }
        try {
            Database::transaction(static function() use ($wpdb) {
                $version=(int)$wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='marlevox_schema_version' FOR UPDATE");
                if ($version>=3) return;
                $currency=$wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='marlevox_currency' FOR UPDATE");
                if ($version===2 && $currency!=='USD') throw new \RuntimeException('Unexpected currency before migration');
                $before=Finance::reconcile();
                if (!$before['ok']) throw new \RuntimeException('Ledger does not reconcile before BYN migration');
                foreach (self::FIELDS as $suffix=>$columns) {
                    $assign=implode(',',array_map(static fn($field)=>"$field=$field*".self::FACTOR,$columns));
                    Database::query("UPDATE ".Database::table($suffix)." SET $assign");
                }
                // Only canonical active rates; obsolete TutorMarket tables remain archival.
                Database::query("UPDATE {$wpdb->postmeta} SET meta_value=CAST(meta_value AS UNSIGNED)*3 WHERE meta_key='_mv_rate_cents' AND meta_value REGEXP '^[0-9]+$'");
                $drafts=self::rows("SELECT umeta_id,meta_value FROM {$wpdb->usermeta} WHERE meta_key='_tcs_profile_draft'");
                foreach ($drafts as $row) {
                    $draft=maybe_unserialize($row->meta_value);
                    if (!is_array($draft)||empty($draft['values']['rate'])) continue;
                    $draft['values']['rate']=self::decimal((string)$draft['values']['rate']);
                    $draft['version']=wp_generate_uuid4();
                    self::save($wpdb->usermeta,['meta_value'=>maybe_serialize($draft)],['umeta_id'=>$row->umeta_id]);
                }
                // Retain original request hashes/keys to prevent replay; convert cached monetary results.
                $requests=Database::table('requests');
                foreach (self::rows("SELECT id,result_json FROM $requests") as $row) {
                    $result=json_decode($row->result_json,true,512,JSON_THROW_ON_ERROR);
                    foreach (['amount','rate','unit','total','price'] as $field) if (isset($result[$field])) $result[$field]=(int)$result[$field]*self::FACTOR;
                    self::save($requests,['result_json'=>wp_json_encode($result)],['id'=>$row->id]);
                }
                foreach (self::rows("SELECT ID,post_content FROM {$wpdb->posts} WHERE post_type='mv_admin_event'") as $row) {
                    $event=json_decode($row->post_content,true,512,JSON_THROW_ON_ERROR);
                    if (!isset($event['data']['amount'])) continue;
                    $event['data']['amount']=self::decimal((string)$event['data']['amount']);
                    self::save($wpdb->posts,['post_content'=>wp_json_encode($event)],['ID'=>$row->ID]);
                }
                $manifest=maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='tcs_demo_dataset_v1'"));
                if (is_array($manifest)&&isset($manifest['summary'])) {
                    foreach (['topups','held','balances'] as $key) {
                        $old=$key.'_usd';$new=$key.'_byn';
                        if (isset($manifest['summary'][$old])||isset($manifest['summary'][$new])) {
                            $manifest['summary'][$new]=self::decimal((string)($manifest['summary'][$old]??$manifest['summary'][$new]));
                            unset($manifest['summary'][$old]);
                        }
                    }
                    self::option('tcs_demo_dataset_v1',$manifest);
                    // Do not reset custom demo prices on the next admin visit.
                    self::option(DemoData::RATE_MIGRATION_OPTION,hash('sha256',implode(',',DemoData::HOURLY_RATES)));
                }
                $after=Finance::reconcile();
                if (!$after['ok']) throw new \RuntimeException('Ledger does not reconcile after BYN migration');
                foreach (['wallets','packages','reserves','topups','withdrawals'] as $key) if ($after[$key]!==$before[$key]*self::FACTOR) throw new \RuntimeException('Incorrect converted total');
                self::option('marlevox_currency','BYN');
                self::option('marlevox_byn_migration_note','Учебные суммы переведены в белорусские рубли по фиксированному коэффициенту 1:3. Архив исходных таблиц сохранён.');
                self::option('marlevox_schema_version',3);
            });
        } finally {
            // Direct SQL avoids stale option/meta caches during the transaction.
            wp_cache_flush();
        }
    }
}

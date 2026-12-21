<?php
/** Destructive fixture test: run exclusively on a disposable reconciled local database. */
if (PHP_SAPI!=='cli'||!getenv('MV_TEST_WP_ROOT')||getenv('MV_TEST_ALLOW_FIXTURES')!=='1'||getenv('MV_TEST_CURRENCY_MIGRATION')!=='1') exit(2);
require rtrim(getenv('MV_TEST_WP_ROOT'),'/').'/wp-load.php';
if (wp_get_environment_type()!=='local') exit(2);
use TutorMarket\Database;
use TutorMarket\Finance;
function currency_check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
$before=Finance::reconcile();
currency_check($before['ok'] && $before['topups']>0,'nonempty reconciled disposable dataset required');
$fields=['wallets'=>['balance_cents'],'bookings'=>['rate_cents','price_cents'],'packages'=>['rate_cents','unit_cents'],'wallet_transactions'=>['amount_cents','delta_cents','balance_after_cents']];
$snapshot=static function()use($wpdb,$fields): array {
    $out=[];
    foreach ($fields as $table=>$columns) $out[$table]=$wpdb->get_results('SELECT * FROM '.Database::table($table).' ORDER BY 1',ARRAY_A);
    return $out;
};
$rows=$snapshot();
update_option('marlevox_currency','USD');
update_option('marlevox_schema_version',2);
Database::migrate();
currency_check(get_option('marlevox_currency')==='BYN'&&(int)get_option('marlevox_schema_version')===3,'migration currency and version');
$converted=$snapshot();
foreach ($fields as $table=>$columns) {
    $expected=$rows[$table];
    foreach ($expected as &$row) foreach ($columns as $column) if ($row[$column]!==null) $row[$column]=(string)((int)$row[$column]*3);
    unset($row);
    currency_check($expected===$converted[$table],$table.' amounts tripled, other fields unchanged');
}
$after=Finance::reconcile();
currency_check($after['ok']&&$after['topups']===$before['topups']*3,'ledger reconciliation after conversion');
Database::migrate();
currency_check($snapshot()===$converted,'repeated migration leaves all rows unchanged');
currency_check(Finance::quote(6000,5)['total']===28500,'five lessons at 60 BYN, 5% discount');

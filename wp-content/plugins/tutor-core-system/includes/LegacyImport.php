<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class LegacyImport {
    public static function run(): void {
        global $wpdb;$old=$wpdb->prefix.'tutor_';
        $exists=$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$old.'wallets'));
        Database::transaction(static function() use ($wpdb,$old,$exists) {
            // A schema retry sees either the entire committed import or an empty new database.
            if ($wpdb->get_var('SELECT COUNT(*) FROM '.Database::table('wallets'))) return;
            if ($exists) {
                if ((int)$wpdb->get_var("SELECT COUNT(*) FROM {$old}packages")>0) throw new \RuntimeException('Для старых абонементов BYN нужен отдельный перенос. Исходные таблицы сохранены.');
                foreach ($wpdb->get_results("SELECT * FROM {$old}wallets ORDER BY user_id") as $row) Finance::insert(Database::table('wallets'),['user_id'=>$row->user_id,'balance_cents'=>Wallet::cents((string)$row->balance_byn),'created_at'=>$row->created_at,'updated_at'=>$row->updated_at]);
                foreach ($wpdb->get_results("SELECT * FROM {$old}bookings ORDER BY id") as $row) {
                    $data=(array)$row;unset($data['hourly_rate_byn'],$data['total_price_byn'],$data['package_unit_no']);
                    $data['rate_cents']=Wallet::cents((string)$row->hourly_rate_byn);$data['price_cents']=Wallet::cents((string)$row->total_price_byn);
                    $data['topic']='Учебное занятие, перенесённое из TutorMarket';$data['completed_at']=$row->booking_status==='completed'?$row->updated_at:null;
                    Finance::insert(Database::table('bookings'),$data);
                }
                foreach ($wpdb->get_results("SELECT * FROM {$old}slots ORDER BY id") as $row) {
                    $data=(array)$row;if ($row->status==='free' && $row->start_at<=Database::now()) $data['status']='elapsed';
                    Finance::insert(Database::table('slots'),$data);
                }
                foreach ($wpdb->get_results("SELECT * FROM {$old}wallet_transactions ORDER BY id") as $row) {
                    $amount=Wallet::cents(ltrim((string)$row->delta_byn,'-'));$type=$row->entry_type;$wallet='wallet:'.$row->user_id;$reserve='reserve:'.$row->booking_id;
                    if (!in_array($type,['topup','hold','refund','release'],true)) throw new \RuntimeException('Неизвестная операция в архиве BYN.');
                    $from=match($type){'topup'=>'external:legacy-training','hold'=>$wallet,default=>$reserve};$to=$type==='hold'?$reserve:$wallet;
                    Finance::insert(Database::table('wallet_transactions'),['id'=>$row->id,'operation_key'=>'legacy:'.$row->id,'entry_type'=>$type,'user_id'=>$row->user_id,'booking_id'=>$row->booking_id,'package_id'=>null,'from_account'=>$from,'to_account'=>$to,'amount_cents'=>$amount,'delta_cents'=>$type==='hold'?-$amount:$amount,'balance_after_cents'=>Wallet::cents((string)$row->balance_after_byn),'actor_id'=>$row->actor_id,'request_hash'=>hash('sha256',$from.'|'.$to.'|'.$amount),'reason'=>'Учебный перенос BYN → USD 1:1, не обмен валют. '.(string)$row->reason,'created_at'=>$row->created_at]);
                }
                if (!Finance::reconcile()['ok']) throw new \RuntimeException('Финансовая сверка переноса не сошлась. Исходные таблицы BYN не изменены.');
            }
        });
        foreach (get_posts(['post_type'=>'tutor_profile','post_status'=>['publish','draft','pending','private'],'numberposts'=>-1]) as $post) {
            if (get_post_meta($post->ID,'_mv_rate_cents',true)==='') {
                $rate=(string)get_post_meta($post->ID,'_tcs_rate',true);
                if ($rate!=='') update_post_meta($post->ID,'_mv_rate_cents',Wallet::cents($rate));
            }
        }
        update_option('marlevox_usd_migration_note','Учебные значения перенесены из BYN в USD 1:1 без валютного обмена. Исходные wp_tutor_* сохранены как архив.',false);
    }
}

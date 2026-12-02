<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Core {
    public static function activate(): void {
        try {
            Database::migrate();
            Auth::roles();
            Profiles::register();
            self::pages();
            // Fresh local installs need working pretty links for the built-in pages.
            if (wp_get_environment_type() === 'local' && !get_option('permalink_structure')) {
                update_option('permalink_structure', '/%postname%/');
            }
            flush_rewrite_rules(false);
        } catch (\Throwable $e) {
            wp_die(esc_html('TutorMarket: установка не завершена. Проверьте конфигурацию БД.'), '', ['back_link'=>true]);
        }
    }

    public static function deactivate(): void { flush_rewrite_rules(false); }

    public static function boot(): void {
        try { Database::migrate(); }
        catch (\Throwable $e) {
            add_action('admin_notices', static function() {
                if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p>TutorMarket: ошибка миграции БД. Функции плагина отключены.</p></div>';
            });
            return;
        }
        add_action('init', [Profiles::class,'register']);
        Auth::hooks();
        Profiles::hooks();
        add_shortcode('tcs_dashboard', [self::class,'dashboard']);
        add_action('admin_menu', [self::class,'adminMenu']);
        add_action('phpmailer_init', static function($mailer) {
            if (wp_get_environment_type() !== 'local' || !defined('TCS_LOCAL_SMTP_HOST')) return;
            $mailer->isSMTP();
            $mailer->Host=TCS_LOCAL_SMTP_HOST;
            $mailer->Port=1025;
            $mailer->SMTPAuth=false;
            $mailer->SMTPAutoTLS=false;
        });
    }

    public static function pages(): void {
        $pages=['login'=>['Вход','[tcs_login]'],'register'=>['Регистрация','[tcs_register]'],
            'dashboard'=>['Личный кабинет','[tcs_dashboard]'],'tutors'=>['Репетиторы','[tcs_catalog]']];
        foreach ($pages as $slug=>[$title,$content]) {
            if (get_page_by_path($slug, OBJECT, 'page')) continue;
            $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>$title,'post_content'=>$content],true);
            if (is_wp_error($id)) throw new \RuntimeException('Page creation failed');
        }
    }

    public static function dashboard(): string {
        if (!is_user_logged_in()) return '<p>Войдите в аккаунт: <a href="'.esc_url(home_url('/login/')).'">Вход</a>.</p>';
        $id=get_current_user_id();
        if (!Auth::role($id,'student') && !Auth::role($id,'tutor')) return '<p>Личный кабинет предназначен для учеников и репетиторов.</p>';
        if (!Auth::verified($id)) return Auth::verificationNotice();
        try { Database::ensureWallet($id); } catch (\Throwable $e) { return '<p>Кошелёк временно недоступен.</p>'; }
        global $wpdb;
        $balance=$wpdb->get_var($wpdb->prepare('SELECT balance_byn FROM '.Database::table('wallets').' WHERE user_id=%d',$id));
        $out='<p>Вы вошли как '.esc_html(Auth::role($id,'tutor')?'репетитор':'ученик').'.</p>';
        $out.='<p>Баланс (демо): '.esc_html($balance ?? '—').' BYN</p>';
        if (Auth::role($id,'tutor')) $out.=Profiles::editForm();
        $out.='<p><a href="'.esc_url(home_url('/tutors/')).'">Каталог</a> | <a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">Выйти</a></p>';
        return $out.'<small>TutorMarket '.esc_html(VERSION).'</small>';
    }

    public static function adminMenu(): void {
        add_menu_page('TutorMarket','TutorMarket','manage_options','tcs-admin',[self::class,'adminPage'],'dashicons-welcome-learn-more');
    }

    public static function adminPage(): void {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        echo '<div class="wrap"><h1>TutorMarket</h1><p>Версия '.esc_html(VERSION).' / схема '.esc_html((string)get_option('tcs_schema_version')).'</p><table class="widefat"><thead><tr><th>Таблица</th><th>Записей</th></tr></thead><tbody>';
        foreach (Database::TABLES as $suffix) {
            $table=Database::table($suffix);
            $count=$wpdb->get_var("SELECT COUNT(*) FROM $table");
            echo '<tr><td>'.esc_html($table).'</td><td>'.esc_html($count ?? 'Ошибка').'</td></tr>';
        }
        echo '</tbody></table><p><a href="'.esc_url(admin_url('edit.php?post_type=tutor_profile')).'">Анкеты и модерация</a></p></div>';
    }
}

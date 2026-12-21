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
            self::repairLocalRewriteRules();
            flush_rewrite_rules(true);
        } catch (\Throwable $e) {
            wp_die(esc_html('MarleVox: установка не завершена. Проверьте конфигурацию БД.'), '', ['back_link'=>true]);
        }
    }

    public static function deactivate(): void { flush_rewrite_rules(false); }

    public static function boot(): void {
        try { Database::migrate(); }
        catch (\Throwable $e) {
            add_action('admin_notices', static function() {
                if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p>MarleVox: ошибка миграции БД. Функции плагина отключены.</p></div>';
            });
            return;
        }
        add_action('wp_loaded', [self::class, 'repairLocalRewriteRules']);
        add_action('init', [Profiles::class,'register']);
        Auth::roles();
        DemoData::hooks();
        DefenseData::hooks();
        DefenseConversation::hooks();
        Packages::hooks();
        Planner::hooks();
        Messenger::hooks();
        foreach (['wp_enqueue_scripts','admin_enqueue_scripts'] as $hook) add_action($hook,static function(){wp_enqueue_script('marlevox-calendar',plugins_url('assets/calendar.js',FILE),[],VERSION,true);});
        Auth::hooks();
        Profiles::hooks();
        TutorPhotos::hooks();
        Schedule::hooks();
        Wallet::hooks();
        Disputes::hooks();
        AdminPanel::hooks();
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

    // A soft flush only updates the database; Apache also needs .htaccess.
    // Run after a plugin update, including on an existing local installation.
    public static function repairLocalRewriteRules(): void {
        if (wp_get_environment_type() !== 'local' || !get_option('permalink_structure')) return;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        $path = get_home_path() . '.htaccess';
        $rules = is_readable($path) ? file_get_contents($path) : '';
        if (is_string($rules) && strpos($rules, '# BEGIN WordPress') !== false
            && strpos($rules, 'RewriteEngine On') !== false
            && strpos($rules, 'index.php [L]') !== false) return;
        // WordPress preserves directives outside its own managed block.
        flush_rewrite_rules(true);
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
        if (AdminPanel::allowed()) return '<p><a href="'.esc_url(home_url('/market-admin/')).'">Открыть кабинет администратора маркетплейса</a></p>';
        if (!Auth::role($id,'student') && !Auth::role($id,'tutor')) return '<p>Личный кабинет предназначен для учеников и репетиторов.</p>';
        if (!Auth::verified($id)) return Auth::verificationNotice();
        try { Database::ensureWallet($id); } catch (\Throwable $e) { return '<p>Кошелёк временно недоступен.</p>'; }
        try {Finance::autoComplete($id);} catch (\Throwable $e) {return '<p>Не удалось проверить ожидаемые начисления. Обновите кабинет.</p>';}
        if (Auth::role($id,'tutor')) return TutorDashboard::render($id);
        return StudentDashboard::render($id);
    }

    public static function adminMenu(): void {
        add_menu_page('MarleVox','MarleVox','manage_options','tcs-admin',[self::class,'adminPage'],'dashicons-welcome-learn-more');
    }

    public static function adminPage(): void {
        if (!current_user_can('manage_options')) return;
        global $wpdb;
        echo '<div class="wrap"><h1>MarleVox</h1><p>Версия '.esc_html(VERSION).' / схема '.esc_html((string)get_option('marlevox_schema_version')).'</p><table class="widefat"><thead><tr><th>Таблица</th><th>Записей</th></tr></thead><tbody>';
        foreach (Database::TABLES as $suffix) {
            $table=Database::table($suffix);
            $count=$wpdb->get_var("SELECT COUNT(*) FROM $table");
            echo '<tr><td>'.esc_html($table).'</td><td>'.esc_html($count ?? 'Ошибка').'</td></tr>';
        }
        echo '</tbody></table><p><a href="'.esc_url(admin_url('edit.php?post_type=tutor_profile')).'">Анкеты и модерация</a></p></div>';
    }
}

<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Auth {
    public static function roles(): void {
        add_role('tcs_student','Ученик',['read'=>true,'tcs_student'=>true]);
        add_role('tcs_tutor','Репетитор',['read'=>true,'tcs_tutor'=>true]);
        $admin=get_role('administrator');
        if ($admin) $admin->add_cap('tcs_manage');
    }

    public static function role(int $id,string $role): bool {
        $u=get_userdata($id);
        return $u && in_array('tcs_'.$role,(array)$u->roles,true);
    }
    public static function verified(int $id): bool { return (bool)get_user_meta($id,'_tcs_verified',true); }

    public static function hooks(): void {
        add_shortcode('tcs_login',[self::class,'loginForm']);
        add_shortcode('tcs_register',[self::class,'registerForm']);
        add_action('init',[self::class,'guestCookie'],1);
        foreach (['login','register','verify','resend'] as $action) {
            add_action('admin_post_nopriv_tcs_'.$action,[self::class,$action]);
            add_action('admin_post_tcs_'.$action,[self::class,$action]);
        }
        add_action('admin_init',static function(){
            if (wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON) || basename($_SERVER['PHP_SELF'] ?? '')==='admin-post.php') return;
            if (is_user_logged_in() && !current_user_can('manage_options') && (self::role(get_current_user_id(),'student') || self::role(get_current_user_id(),'tutor'))) {
                wp_safe_redirect(home_url('/dashboard/')); exit;
            }
        });
        add_filter('show_admin_bar',static fn($show)=>current_user_can('manage_options')?$show:false);
        add_filter('login_redirect',static function($redirect,$requested,$user){
            if ($user instanceof \WP_User && (self::role($user->ID,'student') || self::role($user->ID,'tutor'))) return home_url('/dashboard/');
            return $redirect;
        },10,3);
    }

    public static function guestCookie(): void {
        if (is_user_logged_in() || isset($_COOKIE['tcs_csrf']) || headers_sent()) return;
        $token=bin2hex(random_bytes(32));
        setcookie('tcs_csrf',$token,['expires'=>time()+86400,'path'=>'/','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
        $_COOKIE['tcs_csrf']=$token;
    }

    private static function fields(string $action): string {
        $cookie=(string)($_COOKIE['tcs_csrf'] ?? '');
        return '<input type="hidden" name="action" value="tcs_'.esc_attr($action).'">'.wp_nonce_field('tcs_'.$action,'_wpnonce',true,false).
            '<input type="hidden" name="csrf" value="'.esc_attr($cookie).'">';
    }

    private static function check(string $action): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') wp_die('Метод недопустим','',['response'=>405]);
        check_admin_referer('tcs_'.$action);
        if (!is_user_logged_in()) {
            $cookie=(string)($_COOKIE['tcs_csrf'] ?? '');
            $token=isset($_POST['csrf']) && is_string($_POST['csrf']) ? wp_unslash($_POST['csrf']):'';
            if (!preg_match('/^[a-f0-9]{64}$/D',$cookie) || !hash_equals($cookie,$token)) wp_die('Проверка формы не пройдена','',['response'=>403]);
        }
    }

    public static function value(string $key): string {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]):'';
    }

    public static function go(string $path,string $message=''): never {
        $url=home_url($path);
        if ($message!=='') $url=add_query_arg('tcs_msg',$message,$url);
        wp_safe_redirect($url); exit;
    }

    private static function notice(): string {
        $messages=['invalid'=>'Проверьте введённые данные.','login_failed'=>'Неверные данные для входа.','registered'=>'Аккаунт создан. Проверьте почту.','verified'=>'Email подтверждён. Войдите в аккаунт.','expired'=>'Ссылка недействительна или истекла.','sent'=>'Если аккаунт существует, письмо будет отправлено.','limited'=>'Слишком много попыток. Попробуйте позже.'];
        $key=isset($_GET['tcs_msg']) && is_string($_GET['tcs_msg'])?sanitize_key($_GET['tcs_msg']):'';
        return isset($messages[$key])?'<p role="status">'.esc_html($messages[$key]).'</p>':'';
    }

    private static function limit(string $action,int $max=10): bool {
        $key='tcs_rl_'.substr(hash_hmac('sha256',$action.'|'.($_SERVER['REMOTE_ADDR'] ?? ''),wp_salt('nonce')),0,40);
        $n=(int)get_transient($key);
        if ($n >= $max) return false;
        set_transient($key,$n+1,15*MINUTE_IN_SECONDS);
        return true;
    }

    public static function loginForm(): string {
        if (is_user_logged_in()) return '<p><a href="'.esc_url(home_url('/dashboard/')).'">Личный кабинет</a></p>';
        return self::notice().'<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.self::fields('login').
            '<p><label>Email или логин <input name="login" required autocomplete="username"></label></p><p><label>Пароль <input type="password" name="password" required autocomplete="current-password"></label></p><button>Войти</button></form><p><a href="'.esc_url(wp_lostpassword_url()).'">Забыли пароль?</a> | <a href="'.esc_url(home_url('/register/')).'">Регистрация</a></p>';
    }

    public static function registerForm(): string {
        if (is_user_logged_in()) return '<p>Вы уже авторизованы.</p>';
        return self::notice().'<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.self::fields('register').
            '<p><label>Имя <input name="name" required maxlength="100" autocomplete="name"></label></p><p><label>Email <input type="email" name="email" required autocomplete="email"></label></p><p><label>Пароль (от 1 до 6 символов) <input type="password" name="password" minlength="1" maxlength="6" required autocomplete="new-password"></label></p><p><label>Роль <select name="role"><option value="student">Ученик</option><option value="tutor">Репетитор</option></select></label></p><button>Зарегистрироваться</button></form>';
    }

    public static function login(): void {
        self::check('login');
        if (is_user_logged_in()) self::go('/dashboard/');
        if (!self::limit('login')) self::go('/login/','limited');
        $u=wp_signon(['user_login'=>sanitize_text_field(self::value('login')),'user_password'=>self::value('password'),'remember'=>false],is_ssl());
        if (is_wp_error($u)) self::go('/login/','login_failed');
        if (user_can($u,'manage_options')) { wp_safe_redirect(admin_url()); exit; }
        self::go('/dashboard/');
    }

    public static function register(): void {
        self::check('register');
        if (is_user_logged_in()) self::go('/dashboard/');
        if (!self::limit('register',5)) self::go('/register/','limited');
        $email=sanitize_email(self::value('email')); $name=sanitize_text_field(self::value('name'));
        $password=self::value('password'); $role=self::value('role');
        if (!is_email($email) || !$name || strlen($name)>300 || mb_strlen($password, 'UTF-8')<1 || mb_strlen($password, 'UTF-8')>6 || !in_array($role,['student','tutor'],true)) self::go('/register/','invalid');
        if (email_exists($email)) self::go('/register/','registered');
        $id=wp_insert_user(['user_login'=>'tcs_'.bin2hex(random_bytes(12)),'user_email'=>$email,'user_pass'=>$password,'display_name'=>$name,'role'=>'tcs_'.$role]);
        if (is_wp_error($id)) self::go('/register/','invalid');
        try { Database::ensureWallet($id); } catch (\Throwable $e) { /* retried on verified dashboard */ }
        self::sendVerification($id);
        self::go('/login/','registered');
    }

    private static function sendVerification(int $id): void {
        $u=get_userdata($id);
        if (!$u || self::verified($id)) return;
        $token=bin2hex(random_bytes(32));
        update_user_meta($id,'_tcs_verify',['hash'=>hash('sha256',$token),'expires'=>time()+DAY_IN_SECONDS]);
        $url=add_query_arg(['action'=>'tcs_verify','uid'=>$id,'token'=>$token],admin_url('admin-post.php'));
        wp_mail($u->user_email,'TutorMarket — подтверждение email',"Подтвердите email по ссылке:\n".$url);
    }

    public static function verify(): void {
        $id=isset($_GET['uid']) && is_scalar($_GET['uid'])?absint($_GET['uid']):0;
        $token=isset($_GET['token']) && is_string($_GET['token'])?wp_unslash($_GET['token']):'';
        $stored=get_user_meta($id,'_tcs_verify',true);
        if (!is_array($stored) || !preg_match('/^[a-f0-9]{64}$/D',$token) || $stored['expires']<time() || !hash_equals($stored['hash'],hash('sha256',$token))) self::go('/login/','expired');
        update_user_meta($id,'_tcs_verified',1);
        delete_user_meta($id,'_tcs_verify',$stored);
        self::go('/login/','verified');
    }

    public static function verificationNotice(): string {
        return '<p>'.self::notice().'Подтвердите email, чтобы пользоваться кабинетом.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.self::fields('resend').'<button>Отправить письмо повторно</button></form><p><a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">Выйти</a></p>';
    }

    public static function resend(): void {
        self::check('resend');
        if (!is_user_logged_in()) self::go('/login/');
        if (!self::limit('resend',3)) self::go('/dashboard/','limited');
        self::sendVerification(get_current_user_id());
        self::go('/dashboard/','sent');
    }
}

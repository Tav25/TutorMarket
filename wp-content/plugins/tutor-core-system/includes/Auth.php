<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Auth {
    public static function roles(): void {
        add_role('tcs_student','Ученик',['read'=>true,'tcs_student'=>true]);
        add_role('tcs_tutor','Репетитор',['read'=>true,'tcs_tutor'=>true]);
        add_role('tcs_manager','Администратор маркетплейса',['read'=>true,'tcs_manage'=>true]);
        foreach (['student','tutor'] as $name) {
            $role=get_role('tcs_'.$name);
            if ($role && !$role->has_cap('tcs_'.$name)) $role->add_cap('tcs_'.$name);
        }
        $admin=get_role('administrator');
        if ($admin && !$admin->has_cap('tcs_manage')) $admin->add_cap('tcs_manage');
    }

    public static function role(int $id,string $role): bool {
        $u=get_userdata($id);
        return $u && !get_user_meta($id,'_tcs_suspended',true) && in_array('tcs_'.$role,(array)$u->roles,true);
    }
    // Email confirmation is not required in the coursework registration flow.
    public static function verified(int $id): bool { return (bool)get_userdata($id); }

    public static function destination(int $id): string {
        return user_can($id,'tcs_manage') || user_can($id,'manage_options')?'/market-admin/':'/dashboard/';
    }

    public static function hooks(): void {
        add_shortcode('tcs_login',[self::class,'loginForm']);
        add_shortcode('tcs_register',[self::class,'registerForm']);
        add_action('init',[self::class,'guestCookie'],1);
        foreach (['login','register'] as $action) {
            add_action('admin_post_nopriv_tcs_'.$action,[self::class,$action]);
            add_action('admin_post_tcs_'.$action,[self::class,$action]);
        }
        add_action('admin_init',static function(){
            if (wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON) || basename($_SERVER['PHP_SELF'] ?? '')==='admin-post.php') return;
            if (is_user_logged_in() && !current_user_can('manage_options') && current_user_can('tcs_manage')) {wp_safe_redirect(home_url('/market-admin/'));exit;}
            if (is_user_logged_in() && !current_user_can('manage_options') && (self::role(get_current_user_id(),'student') || self::role(get_current_user_id(),'tutor'))) {
                wp_safe_redirect(home_url('/dashboard/')); exit;
            }
        });
        add_filter('show_admin_bar',static fn($show)=>current_user_can('manage_options')?$show:false);
        add_filter('login_redirect',static function($redirect,$requested,$user){
            if ($user instanceof \WP_User && (user_can($user,'tcs_manage') || user_can($user,'manage_options'))) return home_url('/market-admin/');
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

    private static function message(string $key): string {
        $messages=['invalid'=>'Проверьте введённые данные.','register_error'=>'Не удалось зарегистрироваться. Проверьте поля и повторите попытку.','login_failed'=>'Неверные данные для входа.','suspended'=>'Аккаунт приостановлен администратором маркетплейса.','exists'=>'Этот логин, email или ник Telegram уже используется.','limited'=>'Слишком много попыток. Попробуйте позже.'];
        return $messages[$key]??'';
    }

    private static function notice(): string {
        $key=isset($_GET['tcs_msg']) && is_string($_GET['tcs_msg'])?sanitize_key($_GET['tcs_msg']):'';
        return self::message($key)!==''?'<p role="status">'.esc_html(self::message($key)).'</p>':'';
    }

    private static function limit(string $action,int $max=10): bool {
        $key='tcs_rl_'.substr(hash_hmac('sha256',$action.'|'.($_SERVER['REMOTE_ADDR'] ?? ''),wp_salt('nonce')),0,40);
        $n=(int)get_transient($key);
        if ($n >= $max) return false;
        set_transient($key,$n+1,15*MINUTE_IN_SECONDS);
        return true;
    }

    public static function loginForm(): string {
        if (is_user_logged_in()) return '<p><a href="'.esc_url(home_url(self::destination(get_current_user_id()))).'">Личный кабинет</a></p>';
        $login='';
        if (($_GET['tcs_msg']??'')==='login_failed' && ($key=self::formStateKey('login'))!=='') {
            $login=(string)get_transient($key);
            delete_transient($key);
        }
        return '<div data-login-notice role="alert">'.self::notice().'</div><form id="tcs-login-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.self::fields('login').
            '<p><label>Email или логин <input name="login" required autocomplete="username" value="'.esc_attr($login).'"></label></p><p><label>Пароль <input type="password" name="password" required autocomplete="current-password"></label></p><button type="submit">Войти</button></form><p><a href="'.esc_url(wp_lostpassword_url()).'">Забыли пароль?</a> | <a href="'.esc_url(home_url('/register/')).'">Регистрация</a></p>';
    }

    public static function registerForm(): string {
        if (is_user_logged_in()) return '<p>Вы уже авторизованы.</p>';
        $state=[];
        if (($_GET['tcs_msg']??'')==='register_error' && ($key=self::formStateKey('registration'))!=='') {
            $state=get_transient($key);delete_transient($key);
        }
        $values=array_replace(['login'=>'','email'=>'','role'=>'student','telegram_nick'=>''],is_array($state)?($state['values']??[]):[]);
        $errors=is_array($state)?($state['errors']??[]):[];
        $summary='';
        if ($errors) {
            $summary='<div class="tcs-register-errors" role="alert" tabindex="-1"><strong>Не удалось зарегистрироваться:</strong><ul>';
            foreach ($errors as $message) $summary.='<li>'.esc_html($message).'</li>';
            $summary.='</ul></div>';
        } else $summary=self::notice();
        $error=static fn($name)=>isset($errors[$name])?'<span class="tcs-register-error" id="tcs-register-'.$name.'-error">'.esc_html($errors[$name]).'</span>':'';
        $aria=static fn($name)=>isset($errors[$name])?' aria-invalid="true" aria-describedby="tcs-register-'.$name.'-error"':'';
        $tutor=$values['role']==='tutor';
        return $summary.'<form id="tcs-register-form" method="post" novalidate action="'.esc_url(admin_url('admin-post.php')).'">'.self::fields('register').
            '<p><label>Логин <input name="login" required maxlength="60" autocomplete="username" value="'.esc_attr($values['login']).'"'.$aria('login').'></label>'.$error('login').'</p>'
            .'<p><label>Email <input type="email" name="email" required autocomplete="email" value="'.esc_attr($values['email']).'"'.$aria('email').'></label>'.$error('email').'</p>'
            .'<p><label>Пароль (от 6 до 12 символов) <input type="password" name="password" minlength="6" maxlength="12" required autocomplete="new-password"'.$aria('password').'></label>'.$error('password').'</p>'
            .'<p><label>Роль <select name="role"'.$aria('role').'><option value="student" '.selected($values['role'],'student',false).'>Ученик</option><option value="tutor" '.selected($values['role'],'tutor',false).'>Репетитор</option></select></label>'.$error('role').'</p>'
            .'<p data-tutor-telegram '.(!$tutor?'hidden':'').'><label>Ник Telegram репетитора — необязательно <input name="telegram_nick" maxlength="33" placeholder="@username" autocomplete="off" value="'.esc_attr($values['telegram_nick']).'" '.(!$tutor?'disabled':'').$aria('telegram_nick').'></label>'.$error('telegram_nick').'</p><button>Зарегистрироваться</button></form>'
            .'<script>'.file_get_contents(dirname(__DIR__).'/assets/register.js').'</script>';
    }

    private static function formStateKey(string $form): string {
        $cookie=(string)($_COOKIE['tcs_csrf']??'');
        return preg_match('/^[a-f0-9]{64}$/D',$cookie)?'tcs_'.$form.'_'.hash_hmac('sha256',$cookie,wp_salt('nonce')):'';
    }

    /** Preserve only non-password input, privately tied to this browser's form cookie. */
    private static function registerError(array $errors,array $values): never {
        $key=self::formStateKey('registration');
        if ($key!=='') set_transient($key,['errors'=>$errors,'values'=>array_intersect_key($values,array_flip(['login','email','role','telegram_nick']))],10*MINUTE_IN_SECONDS);
        self::go('/register/','register_error');
    }

    public static function registrationErrors(array $values,string $password): array {
        $errors=[];$login=$values['login'];$email=$values['email'];
        if ($login==='' || strlen($login)>60 || sanitize_user($login,true)!==$login || !validate_username($login)) $errors['login']='Укажите корректный логин длиной до 60 символов.';
        elseif (username_exists($login)) $errors['login']='Этот логин уже занят.';
        if (!is_email($email)) $errors['email']='Некорректный формат Email.';
        elseif (email_exists($email)) $errors['email']='Этот Email уже зарегистрирован.';
        if (mb_strlen($password,'UTF-8')<6 || mb_strlen($password,'UTF-8')>12) $errors['password']='Пароль должен содержать от 6 до 12 символов.';
        if (!in_array($values['role'],['student','tutor'],true)) $errors['role']='Выберите роль: ученик или репетитор.';
        if ($values['role']==='tutor' && $values['telegram_nick']!=='' && LanguageProfiles::nickname($values['telegram_nick'])==='') $errors['telegram_nick']='Укажите корректный ник Telegram в формате @username.';
        return $errors;
    }

    private static function loginResponse(string $path,string $error=''): never {
        if (self::value('inline_login')==='1') {
            if ($error!=='') wp_send_json_error(self::message($error));
            wp_send_json_success(home_url($path));
        }
        if ($error==='login_failed' && ($key=self::formStateKey('login'))!=='') {
            set_transient($key,sanitize_text_field(self::value('login')),5*MINUTE_IN_SECONDS);
        }
        self::go($path,$error);
    }

    public static function login(): void {
        self::check('login');
        if (is_user_logged_in()) self::loginResponse(self::destination(get_current_user_id()));
        if (!self::limit('login')) self::loginResponse('/login/','limited');
        $u=wp_signon(['user_login'=>sanitize_text_field(self::value('login')),'user_password'=>self::value('password'),'remember'=>false],is_ssl());
        if (is_wp_error($u)) self::loginResponse('/login/',$u->get_error_code()==='tcs_suspended'?'suspended':'login_failed');
        self::loginResponse(self::destination($u->ID));
    }

    public static function register(): void {
        self::check('register');
        if (is_user_logged_in()) self::go(self::destination(get_current_user_id()));
        $values=['login'=>trim(self::value('login')),'email'=>trim(self::value('email')),'role'=>self::value('role'),'telegram_nick'=>trim(self::value('telegram_nick'))];
        if ($values['role']!=='tutor') $values['telegram_nick']='';
        $password=self::value('password');$errors=self::registrationErrors($values,$password);
        if ($errors) self::registerError($errors,$values);
        ['login'=>$login,'email'=>$email,'role'=>$role]=$values;
        $nick=LanguageProfiles::nickname($values['telegram_nick']);
        global $wpdb;$lock=null;$failure=[];$id=0;
        try {
            if ($nick!=='') {
                $key='mv_nickname_'.md5($wpdb->prefix.'|'.$nick);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$key))!==1) throw new \RuntimeException('Ник Telegram сейчас проверяется. Повторите попытку.');
                $lock=$key;LanguageProfiles::assertNickname($nick,0);
            }
            $id=wp_insert_user(['user_login'=>$login,'user_email'=>$email,'user_pass'=>$password,'display_name'=>$login,'role'=>'tcs_'.$role]);
            if (is_wp_error($id)) $failure=match($id->get_error_code()) {
                'existing_user_login'=>['login'=>'Этот логин уже занят.'],
                'existing_user_email'=>['email'=>'Этот Email уже зарегистрирован.'],
                'invalid_email'=>['email'=>'Некорректный формат Email.'],
                'empty_user_login','invalid_username'=>['login'=>'Укажите корректный логин длиной до 60 символов.'],
                default=>['_form'=>'Регистрация временно недоступна. Попробуйте ещё раз.'],
            };
            elseif ($nick!=='') update_user_meta($id,'_tcs_meetings',['telegram'=>'https://t.me/'.$nick]);
        } catch (\RuntimeException $error) { $failure=['telegram_nick'=>$error->getMessage()]; }
        catch (\Throwable $error) { $failure=['_form'=>'Регистрация временно недоступна. Попробуйте ещё раз.']; }
        finally {if ($lock!==null) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        if ($failure) self::registerError($failure,$values);
        if (($key=self::formStateKey('registration'))!=='') delete_transient($key);
        try { Database::ensureWallet($id); } catch (\Throwable $e) { /* retried on dashboard */ }
        wp_set_current_user($id);
        wp_set_auth_cookie($id,false,is_ssl());
        do_action('wp_login',$login,get_userdata($id));
        self::go('/dashboard/');
    }

    // Compatibility for callers loaded before this update; no confirmation UI.
    public static function verificationNotice(): string { return ''; }
}

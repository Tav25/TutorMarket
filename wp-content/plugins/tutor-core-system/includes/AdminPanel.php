<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class AdminPanel {
    public static function allowed(): bool {
        return current_user_can('tcs_manage') || current_user_can('manage_options');
    }

    public static function hooks(): void {
        add_action('init',[self::class,'install'],5);
        AdminHistory::hooks();
        add_action('wp_ajax_tcs_market_admin',[self::class,'handle']);
        add_action('wp_ajax_nopriv_tcs_market_admin',static function() {wp_send_json_error(['message'=>'Войдите под аккаунтом администратора.'],401);});
        add_action('template_redirect',static function() {
            if (!is_page('market-admin')) return;
            nocache_headers();
            if (!is_user_logged_in()) {wp_safe_redirect(home_url('/login/'));exit;}
            status_header(self::allowed()?200:403);
            echo self::document();
            exit;
        });
        add_filter('authenticate',static function($user) {
            if ($user instanceof \WP_User && get_user_meta($user->ID,'_tcs_suspended',true)) {
                return new \WP_Error('tcs_suspended','Аккаунт приостановлен администратором маркетплейса.');
            }
            return $user;
        },99);
    }

    public static function install(): void {
        if ((int)get_option('tcs_admin_panel_version')===1 && get_role('tcs_manager') && get_page_by_path('market-admin',OBJECT,'page')) return;
        Auth::roles();
        if (!get_page_by_path('market-admin',OBJECT,'page')) {
            $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>'market-admin','post_title'=>'Кабинет администратора','post_content'=>''],true);
            if (is_wp_error($id)) return;
        }
        update_option('tcs_admin_panel_version',1,false);
        $user=wp_get_current_user();
        if ($user->ID) $user->get_role_caps();
    }

    public static function handle(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму кабинета.'],405);
        if (!self::allowed() || !check_ajax_referer('tcs_market_admin','nonce',false)) wp_send_json_error(['message'=>'Нет доступа. Обновите страницу или войдите администратором.'],403);
        global $wpdb;
        $lock=null;
        try {
            $op=Auth::value('op');
            if (in_array($op,['approve','reject'],true)) {
                global $wpdb;
                $id=absint(Auth::value('profile'));
                $post=get_post($id);
                if (!$post || $post->post_type!=='tutor_profile') throw new \RuntimeException('Анкета не найдена.');
                $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$post->post_author);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) {$lock=null;throw new \RuntimeException('Анкета сейчас изменяется. Повторите попытку.');}
                clean_post_cache($id);
                $post=get_post($id);
                if (!$post || $post->post_type!=='tutor_profile') throw new \RuntimeException('Анкета не найдена.');
                if (!in_array($post->post_status,['pending','draft','publish'],true)) throw new \RuntimeException('Анкета недоступна для модерации.');
                if (Auth::value('expected')!==$post->post_status || !hash_equals(self::revision($post),Auth::value('revision'))) throw new \RuntimeException('Статус анкеты изменился. Обновите страницу.');
                $reason=sanitize_textarea_field(Auth::value('reason'));
                if ($op==='reject' && ($reason==='' || preg_match_all('/./us',$reason)>500)) throw new \RuntimeException('Укажите причину отклонения (до 500 символов).');
                if ($op==='approve' && (!Auth::role((int)$post->post_author,'tutor') || get_user_meta((int)$post->post_author,'_tcs_suspended',true))) throw new \RuntimeException('Нельзя одобрить анкету приостановленного пользователя или пользователя без роли репетитора.');
                if ($op==='approve' && self::profileProblems($post)) throw new \RuntimeException('Заполните обязательные поля анкеты перед публикацией.');
                $beforeStatus=$post->post_status;
                $result=wp_update_post(['ID'=>$id,'post_status'=>$op==='approve'?'publish':'draft'],true);
                if (is_wp_error($result)) throw new \RuntimeException('Не удалось изменить анкету.');
                update_post_meta($id,'_tcs_moderation_reason',$op==='reject'?$reason:'');
                update_post_meta($id,'_tcs_moderated_by',get_current_user_id());
                update_post_meta($id,'_tcs_moderated_at',Database::now());
                $message=$op==='approve'?'Анкета опубликована.':'Анкета отклонена. Причина доступна репетитору.';
                AdminHistory::record($op,'profile',$id,$reason?:$message,['status_before'=>$beforeStatus,'status_after'=>$op==='approve'?'publish':'draft','user'=>(int)$post->post_author]);
            } elseif (in_array($op,['grant_manager','revoke_manager','suspend','restore'],true)) {
                $id=absint(Auth::value('user'));
                $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$id);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) {$lock=null;throw new \RuntimeException('Пользователь сейчас изменяется. Повторите попытку.');}
                clean_user_cache($id);
                $target=get_userdata($id);
                if (!$target) throw new \RuntimeException('Пользователь не найден.');
                if ($id===get_current_user_id() || user_can($target,'manage_options')) throw new \RuntimeException('Эту учётную запись нельзя изменить из кабинета маркетплейса.');
                $beforeRoles=$target->roles;$beforeSuspended=(bool)get_user_meta($id,'_tcs_suspended',true);
                if (in_array($op,['grant_manager','revoke_manager'],true)) {
                    if (!current_user_can('manage_options')) throw new \RuntimeException('Назначать администраторов может только владелец сайта.');
                    if ($op==='grant_manager') {
                        if (get_user_meta($id,'_tcs_suspended',true)) throw new \RuntimeException('Сначала возобновите доступ пользователя.');
                        $target->add_role('tcs_manager');
                    } else $target->remove_role('tcs_manager');
                    \WP_Session_Tokens::get_instance($id)->destroy_all();
                    $message=$op==='grant_manager'?'Администратор маркетплейса назначен. Пользователю нужно войти заново.':'Права администратора маркетплейса сняты.';
                } else {
                    if (user_can($target,'tcs_manage')) throw new \RuntimeException('Сначала владелец должен снять права администратора маркетплейса.');
                    if (!in_array('tcs_student',(array)$target->roles,true) && !in_array('tcs_tutor',(array)$target->roles,true)) throw new \RuntimeException('Можно изменить доступ только ученика или репетитора.');
                    if ($op==='suspend') {
                        $reason=sanitize_textarea_field(Auth::value('reason'));
                        if ($reason==='' || preg_match_all('/./us',$reason)>500) throw new \RuntimeException('Укажите причину приостановки (до 500 символов).');
                        update_user_meta($id,'_tcs_suspended',1);
                        update_user_meta($id,'_tcs_suspension_reason',$reason);
                        \WP_Session_Tokens::get_instance($id)->destroy_all();
                        // Withdrawal affects new bookings, while existing lessons and funds stay intact.
                        $profiles=get_posts(['post_type'=>'tutor_profile','post_status'=>'publish','author'=>$id,'numberposts'=>-1]);
                        foreach ($profiles as $profile) {
                            $result=wp_update_post(['ID'=>$profile->ID,'post_status'=>'pending'],true);
                            if (is_wp_error($result)) throw new \RuntimeException('Доступ приостановлен, но снять анкету с публикации не удалось. Повторите действие.');
                        }
                        $message='Доступ приостановлен. Опубликованные анкеты сняты с публикации.';
                    } else {
                        delete_user_meta($id,'_tcs_suspended');
                        delete_user_meta($id,'_tcs_suspension_reason');
                        $message='Доступ возобновлён. Анкету можно одобрить в разделе модерации.';
                    }
                }
                add_user_meta($id,'_tcs_admin_audit',['action'=>$op,'actor'=>get_current_user_id(),'at'=>Database::now()],false);
                AdminHistory::record($op,'user',$id,Auth::value('reason')?:$message,['roles_before'=>$beforeRoles,'roles_after'=>$target->roles,'suspended_before'=>$beforeSuspended?'Да':'Нет','suspended_after'=>get_user_meta($id,'_tcs_suspended',true)?'Да':'Нет']);
            } else throw new \RuntimeException('Неизвестное действие.');
        } catch (\Throwable $e) {
            $failed=true;
            $message=$e instanceof \RuntimeException?$e->getMessage():'Не удалось сохранить изменения. Повторите попытку.';
        } finally {
            if ($lock) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
        if (!empty($failed)) wp_send_json_error(['message'=>$message],422);
        wp_send_json_success(['message'=>$message]);
    }

    private static function revision(object $post): string {
        return hash('sha256',$post->post_status.'|'.$post->post_modified_gmt.'|'.$post->post_title.'|'.$post->post_content.'|'.Profiles::rate((int)$post->ID).'|'.get_post_meta($post->ID,'_tcs_profile_revision',true));
    }

    private static function form(string $op,string $body): string {
        return '<form class="tm-admin-form" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_market_admin"><input type="hidden" name="op" value="'.esc_attr($op).'">'
            .wp_nonce_field('tcs_market_admin','nonce',false,false).$body.'<p role="status" aria-live="polite"></p></form>';
    }

    public static function queryValue(string $key): string {
        return isset($_GET[$key]) && is_string($_GET[$key])?sanitize_text_field(wp_unslash($_GET[$key])):'';
    }

    private static function pageNumber(): int { return max(1,min(100000,absint(self::queryValue('mp_page')))); }

    private static function pager(int $total,int $size=20): string {
        $page=self::pageNumber(); $last=max(1,(int)ceil($total/$size));
        if ($last===1) return '';
        $out='<nav class="tm-pager" aria-label="Страницы">';
        if ($page>1) $out.='<a href="'.esc_url(add_query_arg('mp_page',$page-1)).'">← Назад</a>';
        $out.='<span>Страница '.$page.' из '.$last.'</span>';
        if ($page<$last) $out.='<a href="'.esc_url(add_query_arg('mp_page',$page+1)).'">Далее →</a>';
        return $out.'</nav>';
    }

    private static function name(int $id): string {
        $user=get_userdata($id);
        return esc_html($user?$user->display_name:'Удалённый пользователь').' <small>#'.$id.'</small>';
    }

    private static function date(string $value): string {
        return Calendar::time($value);
    }

    private static function state(string $value): string {
        return esc_html(['pending'=>'На модерации','publish'=>'Опубликована','draft'=>'Черновик / отклонена','scheduled'=>'Запланировано','completed'=>'Проведено','cancelled'=>'Отменено','disputed'=>'Спор','held'=>'В резерве','released'=>'Начислено','refunded'=>'Возвращено','unpaid'=>'Без оплаты','topup'=>'Демопополнение','hold'=>'Резервирование','refund'=>'Возврат','release'=>'Начисление','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат остатка','reversal'=>'Исправление начисления','withdrawal'=>'Учебный вывод','active'=>'Активен','suspended'=>'Доступ приостановлен','open'=>'Открыт','closed'=>'Закрыт','missing'=>'Анкеты нет','private'=>'Скрыта'][$value]??$value);
    }

    public static function url(string $tab,array $args=[]): string {
        return add_query_arg(array_merge(['tab'=>$tab],$args),home_url('/market-admin/'));
    }
    public static function link(string $tab,string $label,array $args=[],string $class=''): string {
        return '<a class="'.esc_attr($class).'" href="'.esc_url(self::url($tab,$args)).'">'.esc_html($label).'</a>';
    }
    public static function person(int $id): string {
        $user=get_userdata($id);
        return self::link('users',$user?$user->display_name:'Удалённый пользователь',['id'=>$id]).'<small class="aw-id">#'.$id.'</small>';
    }
    public static function badge(string $state,string $label=''): string {
        return '<span class="aw-badge aw-state-'.esc_attr(sanitize_key($state)).'">'.($label!==''?esc_html($label):self::state($state)).'</span>';
    }
    public static function empty(string $text): string {return '<div class="aw-empty"><h2>Ничего не найдено</h2><p>'.esc_html($text).'</p></div>';}
    public static function countLine(int $total): string {return '<p class="aw-count">Найдено: <strong>'.$total.'</strong></p>';}
    public static function filter(string $tab,string $body): string {
        return '<form class="tm-filter" method="get" action="'.esc_url(home_url('/market-admin/')).'"><input type="hidden" name="tab" value="'.$tab.'"><input type="hidden" name="tz" value="'.esc_attr(self::queryValue('tz')?:'UTC').'">'.$body.'<button>Применить</button>'.self::link($tab,'Сбросить',[],'aw-reset').'</form>';
    }
    public static function input(string $name,string $label,string $type='text',string $placeholder=''): string {
        return '<label>'.esc_html($label).'<input type="'.$type.'" name="'.$name.'" value="'.esc_attr(self::queryValue($name)).'" placeholder="'.esc_attr($placeholder).'"></label>';
    }
    public static function select(string $name,string $label,array $options): string {
        $out='<label>'.esc_html($label).'<select name="'.$name.'">';foreach($options as $value=>$text)$out.='<option value="'.esc_attr($value).'" '.selected(self::queryValue($name),(string)$value,false).'>'.esc_html($text).'</option>';return $out.'</select></label>';
    }
    public static function dates(): string {return self::input('from','С даты','date').self::input('until','По дату','date');}
    public static function dateWhere(string $column): string {
        global $wpdb;$where='';
        try {$zone=new \DateTimeZone(self::queryValue('tz')?:'UTC');}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        foreach(['from','until']as$key){$value=self::queryValue($key);if($value==='')continue;
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,$zone);
            if(!$date||$date->format('Y-m-d')!==$value)throw new \RuntimeException('Укажите корректные даты фильтра.');
            if($key==='until')$date=$date->modify('+1 day');
            $where.=$wpdb->prepare(' AND '.$column.($key==='from'?'>=%s':'<%s'),$date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }
        if(self::queryValue('from')!==''&&self::queryValue('until')!==''&&self::queryValue('from')>self::queryValue('until'))throw new \RuntimeException('Начальная дата должна быть не позже конечной.');
        return $where;
    }
    private static function foundUsers(string $search): array {
        if($search==='')return [];
        if(ctype_digit($search))return (int)$search>0?[(int)$search]:[];
        $query=new \WP_User_Query(['number'=>-1,'fields'=>'ID','search'=>'*'.$search.'*','search_columns'=>['display_name','user_login','user_email'],'count_total'=>false]);
        $ids=array_map('intval',$query->get_results());if(ctype_digit($search))$ids[]=(int)$search;return array_values(array_unique(array_filter($ids)));
    }
    private static function participantWhere(string $column='both'): string {
        global $wpdb;$user=absint(self::queryValue('user'));$q=self::queryValue('q');
        if(!$user&&$q==='')return '';$ids=$user?[$user]:self::foundUsers($q);if(!$ids)return ' AND 1=0';$in=implode(',',$ids);
        return $column==='both'?" AND (student_id IN ($in) OR tutor_id IN ($in))":" AND $column IN ($in)";
    }
    public static function stat(string $label,string $value,string $hint='',string $href=''): string {
        $body='<span>'.esc_html($label).'</span><strong>'.esc_html($value).'</strong><small>'.esc_html($hint).'</small>';
        return $href!==''?'<a class="aw-stat" href="'.esc_url($href).'">'.$body.'</a>':'<div class="aw-stat">'.$body.'</div>';
    }
    private static function overview(): string {return AdminTeaching::overview();}
    public static function moneySummary(): string {
        $audit=Finance::reconcile();$out='<div class="aw-section-heading"><h2>Учебные средства · BYN</h2>'.self::link('finance','Открыть операции',[],'aw-text-link').'</div><p class="aw-muted">Сводка по всем данным. Кошельки включают свободные средства учеников и заработок преподавателей.</p><div class="aw-stats aw-money">';
        $out.=self::stat('Кошельки участников',Wallet::money($audit['wallets']),'Свободные средства и заработок');
        $out.=self::stat('Остатки абонементов',Wallet::money($audit['packages']),'Оплаченные неиспользованные уроки');
        $out.=self::stat('В резерве занятий',Wallet::money($audit['reserves']),'Включая спорные занятия');
        $out.=self::stat('Учебные пополнения',Wallet::money($audit['topups']),'Внешний ввод учебных средств');
        $out.=self::stat('Учебные выводы',Wallet::money($audit['withdrawals']??0),'Внешний вывод учебных средств');
        return $out.'</div><p class="aw-reconciliation '.($audit['ok']?'is-ok':'is-error').'">'.($audit['ok']?'Сверка сошлась: кошельки + абонементы + резервы = пополнения − выводы.':'Сверка обнаружила расхождение. Проверьте журнал операций.').'</p>';
    }
    private static function profileProblems(object $post): array {
        $missing=[];if(trim($post->post_title)==='')$missing[]='Имя';if(trim(wp_strip_all_tags($post->post_content))==='')$missing[]='Формат занятий';
        if((float)Profiles::rate((int)$post->ID)<=0)$missing[]='Ставка';
        if(class_exists(LanguageProfiles::class)){$terms=wp_get_object_terms($post->ID,'tutor_subject',['fields'=>'names']);if(is_wp_error($terms)||!array_intersect($terms,LanguageProfiles::LANGUAGES))$missing[]='Языки';$values=LanguageProfiles::values((int)$post->ID);if(!LanguageProfiles::complete($values))$missing[]='Уровни для каждого языка';if(!$values['goals'])$missing[]='Цели';}
        return $missing;
    }
    private static function profiles(): string {
        $status=self::queryValue('status');if(!in_array($status,['pending','publish','draft','rejected','all'],true))$status='pending';
        $args=['post_type'=>'tutor_profile','post_status'=>$status==='all'?['pending','publish','draft']:($status==='rejected'?'draft':$status),'posts_per_page'=>20,'paged'=>self::pageNumber(),'s'=>self::queryValue('q'),'orderby'=>'modified','order'=>'DESC'];
        if(absint(self::queryValue('id')))$args['p']=absint(self::queryValue('id'));
        if($status==='rejected')$args['meta_query']=[['key'=>'_tcs_moderation_reason','value'=>'','compare'=>'!=']];
        $query=new \WP_Query($args);
        $out=self::filter('profiles',self::input('q','Преподаватель или описание','text','Имя, текст анкеты').self::select('status','Состояние',['pending'=>'На модерации','publish'=>'Опубликованы','draft'=>'Черновики / отклонены','rejected'=>'Отклонены','all'=>'Все']));
        $out.=self::countLine((int)$query->found_posts);if(!$query->posts)return $out.self::empty('Попробуйте другой статус или измените поисковый запрос.');
        $out.='<div class="aw-list">';foreach($query->posts as$post){
            $terms=wp_get_object_terms($post->ID,'tutor_subject',['fields'=>'names']);$languages=is_wp_error($terms)?'—':implode(', ',$terms);$problems=self::profileProblems($post);$suspended=(bool)get_user_meta($post->post_author,'_tcs_suspended',true);$reason=(string)get_post_meta($post->ID,'_tcs_moderation_reason',true);
            $out.='<details class="aw-record" id="aw-profile-'.(int)$post->ID.'" '.(absint(self::queryValue('id'))?'open':'').'><summary class="aw-row aw-profile-row"><span class="aw-person-title"><strong>'.esc_html($post->post_title).'</strong><small>'.esc_html($languages?:'Язык не указан').'</small></span><span data-label="Ставка">'.esc_html(Profiles::rate((int)$post->ID)).' BYN / час</span><span>'.self::badge($post->post_status,$post->post_status==='draft'&&$reason!==''?'Отклонена':'').'</span><span class="aw-open-label">Посмотреть</span></summary><div class="aw-detail">';
            $out.='<div class="aw-section-heading"><h2>Анкета преподавателя</h2>'.self::person((int)$post->post_author).'</div>';
            if($problems)$out.='<p class="aw-alert">Не заполнено: '.esc_html(implode(', ',$problems)).'. Одобрение станет доступно после заполнения.</p>';
            if($suspended)$out.='<p class="aw-alert">Доступ преподавателя приостановлен. Сначала восстановите его в карточке пользователя.</p>';
            if($reason!=='')$out.='<p class="aw-muted">Последняя причина отклонения: '.esc_html($reason).'</p>';
            $about=(string)get_post_meta($post->ID,'_tcs_about',true);
            if(trim($about)!=='')$out.='<h3>О себе</h3><p class="aw-description">'.nl2br(esc_html($about)).'</p>';
            $out.='<h3>Формат занятий</h3><p class="aw-description">'.nl2br(esc_html($post->post_content)).'</p>'.Profiles::photoHtml((int)$post->ID);
            if(class_exists(LanguageProfiles::class))$out.=LanguageProfiles::details((int)$post->ID,true);
            $out.='<dl class="aw-facts"><div><dt>Образование</dt><dd>'.esc_html((string)get_post_meta($post->ID,'_tcs_education',true)?:'Не указано').'</dd></div><div><dt>Опыт</dt><dd>'.(int)get_post_meta($post->ID,'_tcs_experience',true).' лет</dd></div><div><dt>Обновлено</dt><dd>'.Calendar::time($post->post_modified_gmt).'</dd></div></dl>';
            $body='<input type="hidden" name="profile" value="'.(int)$post->ID.'"><input type="hidden" name="expected" value="'.esc_attr($post->post_status).'"><input type="hidden" name="revision" value="'.esc_attr(self::revision($post)).'">';
            $out.='<div class="aw-actions">';if($post->post_status!=='publish')$out.=self::form('approve',$body.'<button '.($problems||$suspended?'disabled':'').'>Одобрить и опубликовать</button>');
            $out.='<details class="aw-action"><summary>'.($post->post_status==='publish'?'Снять с публикации':'Отклонить').'</summary>'.self::form('reject',$body.'<label>Причина<textarea name="reason" required maxlength="500" rows="3"></textarea></label><button class="tm-secondary">Подтвердить решение</button>').'</details></div></div></details>';
        }return $out.'</div>'.self::pager((int)$query->found_posts);
    }
    private static function userRoles(object $user): string {
        $labels=[];foreach(['tcs_student'=>'Ученик','tcs_tutor'=>'Преподаватель','tcs_manager'=>'Администратор','administrator'=>'Владелец']as$key=>$label)if(in_array($key,$user->roles,true))$labels[]=$label;return implode(' · ',$labels);
    }
    private static function users(): string {
        $id=absint(self::queryValue('id'));if($id)return self::userDetail($id);
        $role=self::queryValue('role');$access=self::queryValue('access');$args=['number'=>20,'paged'=>self::pageNumber(),'orderby'=>'registered','order'=>'DESC','role__in'=>['tcs_student','tcs_tutor','tcs_manager','administrator'],'count_total'=>true];
        if(in_array($role,['tcs_student','tcs_tutor','tcs_manager'],true))$args['role__in']=[$role];
        if(self::queryValue('q')!==''){$args['search']='*'.self::queryValue('q').'*';$args['search_columns']=['display_name','user_login','user_email'];}
        if($access==='suspended')$args['meta_query']=[['key'=>'_tcs_suspended','value'=>'1']];
        if($access==='active')$args['meta_query']=['relation'=>'OR',['key'=>'_tcs_suspended','compare'=>'NOT EXISTS'],['key'=>'_tcs_suspended','value'=>'0']];
        if($role==='tcs_tutor'&&class_exists(LanguageProfiles::class)){
            $args['include']=AdminTeaching::teacherIds()?:[0];unset($args['search'],$args['search_columns']);
            if(absint(self::queryValue('student')))$args['include']=array_values(array_intersect($args['include'],AdminTeaching::tutorIdsForStudent(absint(self::queryValue('student')))))?:[0];
        }
        if($role==='tcs_student'&&(self::queryValue('activity')==='learning'||absint(self::queryValue('teacher'))))$args['include']=AdminTeaching::studentIds(absint(self::queryValue('teacher')))?:[0];
        $query=new \WP_User_Query($args);
        $extra='';if($role==='tcs_tutor'&&class_exists(LanguageProfiles::class))$extra=self::select('language','Язык',[''=>'Все языки']+array_combine(LanguageProfiles::LANGUAGES,LanguageProfiles::LANGUAGES)).self::select('level','Уровень',[''=>'Все уровни']+array_combine(LanguageProfiles::LEVELS,LanguageProfiles::LEVELS)).self::select('publication','Анкета',[''=>'Все состояния','publish'=>'Опубликована','pending'=>'На модерации','draft'=>'Черновик','private'=>'Скрыта','missing'=>'Не создана']);
        $contextFields='';foreach(['teacher','student','activity','period','from','until']as$key)if(self::queryValue($key)!=='')$contextFields.='<input type="hidden" name="'.$key.'" value="'.esc_attr(self::queryValue($key)).'">';
        $out=self::filter('users',self::input('q','Пользователь','text','Имя, логин или email').self::select('role','Роль',[''=>'Все роли','tcs_student'=>'Ученики','tcs_tutor'=>'Преподаватели','tcs_manager'=>'Администраторы']).self::select('access','Доступ',[''=>'Все','active'=>'Активен','suspended'=>'Приостановлен']).$extra.$contextFields);
        $out.=self::countLine((int)$query->get_total());if(!$query->get_results())return $out.self::empty('Пользователи с такими условиями не найдены.');
        $teacherStats=class_exists(LanguageProfiles::class)?AdminTeaching::listStats(array_map(static fn($user)=>(int)$user->ID,$query->get_results())):[];
        $out.='<div class="aw-list">';foreach($query->get_results()as$user){if(in_array('tcs_tutor',$user->roles,true)&&class_exists(LanguageProfiles::class)){$out.=AdminTeaching::teacherRow($user,$teacherStats);continue;}$suspended=(bool)get_user_meta($user->ID,'_tcs_suspended',true);
            $out.='<a class="aw-record aw-row aw-user-row aw-user-link" id="aw-user-'.(int)$user->ID.'" href="'.esc_url(self::url('users',['id'=>(int)$user->ID]+self::userListContext())).'"><span class="aw-person-title"><strong>'.esc_html($user->display_name).'</strong><small>'.esc_html($user->user_email).'</small></span><span data-label="Роль">'.esc_html(self::userRoles($user)).'</span><span class="aw-user-state">'.self::badge($suspended?'suspended':'active',$suspended?'Доступ приостановлен':'Активен').'</span><span class="aw-open-label">Открыть →</span></a>';
        }return $out.'</div>'.self::pager((int)$query->get_total());
    }
    public static function userListContext(): array {
        return array_filter(['role'=>self::queryValue('role'),'q'=>self::queryValue('q'),'access'=>self::queryValue('access'),'language'=>self::queryValue('language'),'level'=>self::queryValue('level'),'publication'=>self::queryValue('publication'),'teacher'=>self::queryValue('teacher'),'student'=>self::queryValue('student'),'activity'=>self::queryValue('activity'),'period'=>self::queryValue('period'),'tz'=>self::queryValue('tz'),'from'=>self::queryValue('from'),'until'=>self::queryValue('until'),'mp_page'=>self::pageNumber()>1?self::pageNumber():null],static fn($value)=>$value!==null&&$value!=='');
    }
    private static function userActions(object $user): string {
        $suspended=(bool)get_user_meta($user->ID,'_tcs_suspended',true);$out='';if($suspended)$out.='<p class="aw-alert">Причина приостановки: '.esc_html((string)get_user_meta($user->ID,'_tcs_suspension_reason',true)).'</p>';
        if($user->ID===get_current_user_id()||user_can($user,'manage_options'))return $out.'<p class="aw-muted">Эта учётная запись не изменяется из кабинета маркетплейса.</p>';
        $body='<input type="hidden" name="user" value="'.(int)$user->ID.'">';$out.='<div class="aw-actions">';
        if(current_user_can('manage_options')){$manager=in_array('tcs_manager',$user->roles,true);$out.='<details class="aw-action"><summary>Права администратора</summary><p class="aw-muted">Изменение касается '.esc_html($user->display_name).'. Текущие сессии будут завершены.</p>'.self::form($manager?'revoke_manager':'grant_manager',$body.'<button class="tm-secondary">'.($manager?'Снять права администратора маркетплейса':'Назначить администратором маркетплейса').'</button>').'</details>';}
        if(!user_can($user,'tcs_manage'))$out.='<details class="aw-action"><summary>'.($suspended?'Возобновить доступ':'Приостановить доступ').'</summary><p class="aw-muted">Пользователь: '.esc_html($user->display_name).'. Занятия и финансовая история сохранятся.</p>'.self::form($suspended?'restore':'suspend',$body.($suspended?'':'<label>Причина<textarea name="reason" required maxlength="500" rows="3"></textarea></label>').'<button class="tm-secondary">'.($suspended?'Возобновить доступ':'Приостановить доступ').'</button>').'</details>';
        return $out.'</div>';
    }
    private static function userDetail(int $id): string {
        $user=get_userdata($id);if(!$user)return self::empty('Пользователь не найден.');global $wpdb;$w=Database::table('wallets');$b=Database::table('bookings');$p=Database::table('packages');
        $teacher=in_array('tcs_tutor',$user->roles,true);$student=in_array('tcs_student',$user->roles,true);
        $out='<p>'.self::link('users','← К списку пользователей',self::userListContext()).'</p>';
        if(($teacher||$student)&&class_exists(LanguageProfiles::class))$out.=AdminTeaching::card($user);
        else $out.='<section class="aw-panel"><h2>'.esc_html($user->display_name).'</h2><p>'.esc_html($user->user_email).' · #'.$id.'</p><p>'.esc_html(self::userRoles($user)).'</p></section>';
        if($teacher||$student){
            $wallet=(int)$wpdb->get_var($wpdb->prepare("SELECT balance_cents FROM $w WHERE user_id=%d",$id));$reserve=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE (student_id=%d OR tutor_id=%d) AND payment_status='held'",$id,$id));
            $out.='<details class="aw-section-disclosure aw-user-finance"><summary>'.($teacher?'Заработок и расчёты':'Кошелёк и абонементы').'</summary><div class="aw-stats">'.self::stat($teacher?'Начисленный заработок / кошелёк':'Свободный кошелёк',Wallet::money($wallet),'BYN',self::url('finance',['user'=>$id])).self::stat('В резерве занятий',Wallet::money($reserve),'BYN',self::url('lessons',['user'=>$id,'payment'=>'held']));
            if($student){$packs=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(remaining_units*unit_cents),0) FROM $p WHERE student_id=%d",$id));$out.=self::stat('Остаток абонементов',Wallet::money($packs),'BYN',self::url('packages',['user'=>$id]));}
            $out.='</div><div class="aw-actions">'.self::link('finance','Операции',['user'=>$id],'aw-button').($student?self::link('packages','Абонементы',['user'=>$id],'aw-button'):'').'</div></details>';
        }
        return $out.'<section class="aw-panel"><h2>Управление пользователем</h2><p class="aw-muted">'.esc_html($user->user_login).(!empty($user->user_registered)?' · регистрация '.Calendar::time($user->user_registered):'').'</p>'.self::userActions($user).'<div class="aw-actions">'.self::link('history','Журнал действий',['object'=>'user','object_id'=>$id],'aw-button').'</div></section>';
    }
    private static function lessonState(object $row): string {
        if($row->booking_status==='scheduled'&&$row->end_at<=Database::now())return empty($row->tutor_confirmed_at)?'Ждёт преподавателя':(empty($row->student_confirmed_at)?'Ждёт ученика':'Ждёт начисления');return '';
    }
    private static function lessons(): string {
        global $wpdb;$table=Database::table('bookings');$status=self::queryValue('status');$where='1=1';$id=absint(self::queryValue('id'));$now=Database::now();
        if($id)$where.=$wpdb->prepare(' AND id=%d',$id);
        if($status==='upcoming')$where.=$wpdb->prepare(" AND booking_status='scheduled' AND end_at>%s",$now);
        if(self::queryValue('window')==='week')$where.=$wpdb->prepare(' AND start_at<%s',gmdate('Y-m-d H:i:s',time()+7*86400));
        if(self::queryValue('age')==='overdue')$where.=$wpdb->prepare(' AND end_at<=%s',gmdate('Y-m-d H:i:s',time()-7*86400));
        if(in_array($status,['scheduled','completed','cancelled','disputed'],true))$where.=$wpdb->prepare(' AND booking_status=%s',$status);
        if(in_array($status,['waiting_tutor','waiting_student'],true))$where.=$wpdb->prepare(" AND booking_status='scheduled' AND end_at<=%s AND ".($status==='waiting_tutor'?'tutor_confirmed_at IS NULL':'tutor_confirmed_at IS NOT NULL AND student_confirmed_at IS NULL'),$now);
        if(in_array(self::queryValue('payment'),['held','released','refunded','unpaid'],true))$where.=$wpdb->prepare(' AND payment_status=%s',self::queryValue('payment'));
        if(absint(self::queryValue('package')))$where.=$wpdb->prepare(' AND package_id=%d',absint(self::queryValue('package')));
        $participant=['tutor'=>'tutor_id','student'=>'student_id'][self::queryValue('participant')]??'both';$where.=self::participantWhere($participant).self::dateWhere('start_at');$total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY start_at DESC,id DESC LIMIT 20 OFFSET %d",(self::pageNumber()-1)*20));
        $out=self::filter('lessons',self::input('q','Участник','text','Имя, логин, email или ID').self::select('status','Состояние',[''=>'Все','upcoming'=>'Текущие и ближайшие','scheduled'=>'Запланированы','waiting_tutor'=>'Ждут преподавателя','waiting_student'=>'Ждут ученика','completed'=>'Проведены','cancelled'=>'Отменены','disputed'=>'Споры']).self::select('payment','Оплата',[''=>'Все','held'=>'В резерве','released'=>'Начислено','refunded'=>'Возвращено','unpaid'=>'Без оплаты']).self::dates().(in_array(self::queryValue('participant'),['tutor','student'],true)?'<input type="hidden" name="participant" value="'.esc_attr(self::queryValue('participant')).'">':'').(self::queryValue('window')==='week'?'<input type="hidden" name="window" value="week">':'').(self::queryValue('age')==='overdue'?'<input type="hidden" name="age" value="overdue">':'').(absint(self::queryValue('package'))?'<input type="hidden" name="package" value="'.absint(self::queryValue('package')).'">':'').($id?'<input type="hidden" name="id" value="'.$id.'">':'').(absint(self::queryValue('user'))?'<input type="hidden" name="user" value="'.absint(self::queryValue('user')).'">':''));
        if(absint(self::queryValue('user')))$out.='<p class="aw-context">Участник: '.self::person(absint(self::queryValue('user'))).'</p>';
        $out.=self::countLine($total);if(!$rows)return $out.self::empty('Измените период, участника или состояние занятия.');$out.='<div class="aw-list">';
        foreach($rows as$row)$out.='<details class="aw-record" id="aw-lesson-'.(int)$row->id.'" '.($id?'open':'').'><summary class="aw-row aw-lesson-row"><span class="aw-person-title"><strong>Занятие #'.(int)$row->id.'</strong><small>'.Calendar::time($row->start_at).'</small></span><span data-label="Ученик">'.self::person((int)$row->student_id).'</span><span data-label="Преподаватель">'.self::person((int)$row->tutor_id).'</span><span>'.self::badge($row->booking_status,self::lessonState($row)).'</span><strong data-label="Стоимость">'.Wallet::money((int)$row->price_cents).' BYN</strong></summary><div class="aw-detail">'.self::lessonDetail($row).'</div></details>';
        return $out.'</div>'.self::pager($total);
    }
    private static function lessonDetail(object $row): string {
        $out='<div class="aw-section-heading"><h2>Занятие #'.(int)$row->id.'</h2>'.self::badge($row->payment_status).'</div><dl class="aw-facts"><div><dt>Начало</dt><dd>'.Calendar::time($row->start_at).'</dd></div><div><dt>Окончание</dt><dd>'.Calendar::time($row->end_at).'</dd></div><div><dt>Длительность</dt><dd>'.(int)($row->duration_minutes??60).' мин</dd></div><div><dt>Ученик</dt><dd>'.self::person((int)$row->student_id).'</dd></div><div><dt>Преподаватель</dt><dd>'.self::person((int)$row->tutor_id).'</dd></div><div><dt>Источник оплаты</dt><dd>'.(!empty($row->package_id)?self::link('packages','Абонемент #'.(int)$row->package_id,['id'=>(int)$row->package_id]):($row->payment_status==='unpaid'?'Ранняя демозапись':'Кошелёк ученика')).'</dd></div></dl><p><strong>Тема:</strong> '.esc_html((string)($row->topic??'Не указана')).'</p>';
        if($row->booking_status==='scheduled'&&$row->end_at<=Database::now()){
            $hours=max(1,(int)ceil((time()-strtotime($row->end_at.' UTC'))/3600));$age=$hours>=24?(int)floor($hours/24).' дн.':$hours.' ч.';
            $out.='<p class="aw-note"><strong>Ожидание после окончания: '.esc_html($age).'.</strong> '.esc_html(self::lessonState($row)).'. '.($row->payment_status==='held'?'Оплата остаётся в резерве.':($row->payment_status==='unpaid'?'Ранняя демозапись без оплаты; денежных средств в резерве нет.':'Состояние оплаты указано выше.')).'</p>';
        }
        $out.='<ol class="aw-timeline">';foreach(['created_at'=>'Запись создана','tutor_confirmed_at'=>'Преподаватель подтвердил','student_confirmed_at'=>'Ученик подтвердил','completed_at'=>'Занятие завершено','resolved_at'=>'Решение администратора']as$field=>$label)if(!empty($row->$field))$out.='<li><strong>'.esc_html($label).'</strong>'.Calendar::time($row->$field).'</li>';$out.='</ol>';
        if(!empty($row->cancel_reason))$out.='<p class="aw-note"><strong>Причина / решение:</strong> '.nl2br(esc_html($row->cancel_reason)).'</p>';
        $out.=self::correction($row);
        return $out.'<div class="aw-actions">'.self::link('finance','Операции занятия',['booking'=>(int)$row->id],'aw-button').($row->booking_status==='disputed'?self::link('disputes','Рассмотреть спор',['id'=>(int)$row->id],'aw-button'):'').'</div>';
    }
    private static function account(string $account): string {
        if(str_starts_with($account,'wallet:'))return self::person((int)substr($account,7)).'<small class="aw-account-type">Кошелёк</small>';
        if(str_starts_with($account,'package:'))return self::link('packages','Абонемент #'.(int)substr($account,8),['id'=>(int)substr($account,8)]);
        if(str_starts_with($account,'reserve:'))return self::link('lessons','Резерв занятия #'.(int)substr($account,8),['id'=>(int)substr($account,8)]);
        if($account==='external:withdrawal')return 'Учебный вывод средств';
        return str_starts_with($account,'external:')?'Учебное пополнение':'—';
    }
    private static function finance(): string {
        global $wpdb;$table=Database::table('wallet_transactions');$b=Database::table('bookings');$p=Database::table('packages');$where='1=1';$type=self::queryValue('type');
        if(in_array($type,['topup','hold','release','refund','package_buy','package_refund','reversal','withdrawal'],true))$where.=$wpdb->prepare(' AND entry_type=%s',$type);
        foreach(['booking'=>'booking_id','package'=>'package_id']as$key=>$column)if(absint(self::queryValue($key)))$where.=$wpdb->prepare(" AND $column=%d",absint(self::queryValue($key)));
        $user=absint(self::queryValue('user'));$q=self::queryValue('q');if($user||$q!==''){$ids=$user?[$user]:self::foundUsers($q);$parts=[];foreach($ids as$id){$parts[]=$wpdb->prepare("(user_id=%d OR from_account=%s OR to_account=%s OR booking_id IN (SELECT id FROM $b WHERE student_id=%d OR tutor_id=%d) OR package_id IN (SELECT id FROM $p WHERE student_id=%d OR tutor_id=%d))",$id,'wallet:'.$id,'wallet:'.$id,$id,$id,$id,$id);}$where.=$parts?' AND ('.implode(' OR ',$parts).')':' AND 1=0';}
        $where.=self::dateWhere('created_at');$total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");$rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",(self::pageNumber()-1)*20));
        $out=self::moneySummary();$out.='<h2 class="aw-section-title">Возвраты по видам · за всё время</h2><div class="aw-stats">';foreach(['refund'=>'Возврат из резерва','package_refund'=>'Возврат остатка пакета','reversal'=>'Исправление начисления']as$key=>$label){$sum=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM $table WHERE entry_type=%s",$key));$out.=self::stat($label,Wallet::money($sum),'BYN · отдельный вид перевода',self::url('finance',['type'=>$key]));}$out.='</div><p class="aw-muted">Эти переводы не складываются в общий возврат: одни и те же средства могут пройти через резерв, пакет и кошелёк.</p><h2 class="aw-section-title">Журнал переводов</h2>';
        $out.=self::filter('finance',self::input('q','Участник','text','Имя, email или ID').self::select('type','Операция',[''=>'Все операции','topup'=>'Пополнения','hold'=>'Резервирование','release'=>'Начисления','refund'=>'Возвраты за занятия','package_buy'=>'Покупка пакета','package_refund'=>'Закрытие пакета','reversal'=>'Исправление начисления','withdrawal'=>'Вывод средств']).self::dates().($user?'<input type="hidden" name="user" value="'.$user.'">':'').(absint(self::queryValue('booking'))?'<input type="hidden" name="booking" value="'.absint(self::queryValue('booking')).'">':'').(absint(self::queryValue('package'))?'<input type="hidden" name="package" value="'.absint(self::queryValue('package')).'">':''));
        if($user)$out.='<p class="aw-context">Участник: '.self::person($user).'. Включены его занятия, пакеты и кошелёк.</p>';
        $out.=self::countLine($total);if(!$rows)return $out.self::empty('Переводы с такими условиями не найдены.');$out.='<div class="aw-list">';
        foreach($rows as$row){$out.='<details class="aw-record" id="aw-transfer-'.(int)$row->id.'"><summary class="aw-row aw-transfer-row"><span class="aw-person-title"><strong>'.self::state($row->entry_type).'</strong><small>'.Calendar::time($row->created_at).'</small></span><span data-label="Откуда">'.self::account((string)($row->from_account??'')).'</span><span class="aw-transfer-arrow" aria-hidden="true">→</span><span data-label="Куда">'.self::account((string)($row->to_account??'')).'</span><strong data-label="Сумма">'.Wallet::money((int)$row->amount_cents).' BYN</strong></summary><div class="aw-detail"><h2>Операция #'.(int)$row->id.'</h2><p>'.esc_html((string)($row->reason??'')).'</p><dl class="aw-facts"><div><dt>Кто выполнил</dt><dd>'.self::person((int)($row->actor_id??0)).'</dd></div><div><dt>Свободный остаток кошелька #'.(int)$row->user_id.'</dt><dd>'.($row->balance_after_cents===null?'Кошелёк не изменялся':Wallet::money((int)$row->balance_after_cents).' BYN').'</dd></div></dl><div class="aw-actions">';if($row->booking_id)$out.=self::link('lessons','Открыть занятие',['id'=>(int)$row->booking_id],'aw-button');if(!empty($row->package_id))$out.=self::link('finance','Переводы пакета',['package'=>(int)$row->package_id],'aw-button');$out.='</div></div></details>';}
        return $out.'</div>'.self::pager($total);
    }
    private static function packages(): string {
        global $wpdb;$p=Database::table('packages');$b=Database::table('bookings');$where='1=1';$id=absint(self::queryValue('id'));
        if($id)$where.=$wpdb->prepare(' AND id=%d',$id);
        if(in_array(self::queryValue('status'),['open','closed'],true))$where.=$wpdb->prepare(' AND status=%s',self::queryValue('status'));
        if(in_array(absint(self::queryValue('quantity')),[1,5,10,15],true))$where.=$wpdb->prepare(' AND quantity=%d',absint(self::queryValue('quantity')));
        if(self::queryValue('balance')==='unused')$where.=' AND remaining_units>0';if(self::queryValue('balance')==='exhausted')$where.=' AND remaining_units=0';
        $where.=self::participantWhere().self::dateWhere('created_at');$total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $p WHERE $where");$rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $p WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",(self::pageNumber()-1)*20));
        $out=self::filter('packages',self::input('q','Участник','text','Имя, email или ID').self::select('status','Состояние',[''=>'Все','open'=>'Открыт','closed'=>'Закрыт']).self::select('quantity','Пакет',[''=>'Все','1'=>'1 урок','5'=>'5 уроков','10'=>'10 уроков','15'=>'15 уроков']).self::select('balance','Остаток',[''=>'Любой','unused'=>'Есть уроки','exhausted'=>'Исчерпан']).self::dates().(absint(self::queryValue('user'))?'<input type="hidden" name="user" value="'.absint(self::queryValue('user')).'">':'').($id?'<input type="hidden" name="id" value="'.$id.'">':''));
        if(absint(self::queryValue('user')))$out.='<p class="aw-context">Участник: '.self::person(absint(self::queryValue('user'))).'</p>';
        $out.=self::countLine($total);if(!$rows)return $out.self::empty('Абонементы с такими условиями не найдены.');$out.='<div class="aw-list">';
        foreach($rows as$row){$held=(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE package_id=%d AND payment_status='held'",$row->id));$left=(int)$row->remaining_units*(int)$row->unit_cents;
            $out.='<details class="aw-record" id="aw-package-'.(int)$row->id.'" '.($id?'open':'').'><summary class="aw-row aw-package-row"><span class="aw-person-title"><strong>Абонемент #'.(int)$row->id.'</strong><small>'.(int)$row->quantity.' уроков · скидка '.(int)$row->discount_percent.'%</small></span><span data-label="Ученик">'.self::person((int)$row->student_id).'</span><span data-label="Преподаватель">'.self::person((int)$row->tutor_id).'</span><span data-label="Осталось">'.(int)$row->remaining_units.' из '.(int)$row->quantity.' · '.Wallet::money($left).' BYN</span><span>'.self::badge($row->status).'</span></summary><div class="aw-detail"><h2>Фиксированная стоимость пакета</h2><dl class="aw-facts"><div><dt>Ставка при покупке</dt><dd>'.Wallet::money((int)$row->rate_cents).' BYN / час</dd></div><div><dt>Оплачено за урок</dt><dd>'.Wallet::money((int)$row->unit_cents).' BYN</dd></div><div><dt>Стоимость пакета</dt><dd>'.Wallet::money((int)$row->quantity*(int)$row->unit_cents).' BYN</dd></div><div><dt>Неиспользованный остаток</dt><dd>'.Wallet::money($left).' BYN</dd></div><div><dt>В резерве занятий</dt><dd>'.Wallet::money($held).' BYN</dd></div><div><dt>Куплен</dt><dd>'.Calendar::time($row->created_at).'</dd></div></dl><p class="aw-muted">Резерв учитывается в занятиях, отдельно от оставшихся уроков. При закрытии ученик возвращает неиспользованный остаток по оплаченной цене; активные и спорные занятия сначала должны быть завершены или отменены.</p><div class="aw-actions">'.self::link('lessons','Занятия пакета',['package'=>(int)$row->id],'aw-button').self::link('finance','Переводы пакета',['package'=>(int)$row->id],'aw-button').'</div></div></details>';
        }return $out.'</div>'.self::pager($total);
    }
    private static function refundDestination(object $row): string {
        global $wpdb;$p=Database::table('packages');
        if(!empty($row->package_id)&&$wpdb->get_var($wpdb->prepare("SELECT status FROM $p WHERE id=%d",$row->package_id))==='open')return 'в исходный абонемент #'.(int)$row->package_id;
        $student=get_userdata((int)$row->student_id);return 'в свободный кошелёк ученика '.($student?$student->display_name:'#'.$row->student_id);
    }
    private static function correction(object $row): string {
        if($row->booking_status!=='completed'||$row->payment_status!=='released')return '';
        global $wpdb;$wallet=Database::table('wallets');$available=(int)$wpdb->get_var($wpdb->prepare("SELECT balance_cents FROM $wallet WHERE user_id=%d",$row->tutor_id));$amount=Wallet::money((int)$row->price_cents).' BYN';$destination=self::refundDestination($row);
        $preview='Вернуть '.$amount.' из заработка преподавателя '.$destination.'.';
        $out='<details class="aw-action aw-correction"><summary>Исправить начисление</summary><p>'.esc_html($preview).'</p>';
        if($available<(int)$row->price_cents)$out.='<p class="aw-alert">Недостаточно заработка: доступно '.Wallet::money($available).' BYN. Обратный перевод сейчас невозможен.</p>';
        $out.='<form class="tcs-dispute" data-confirm-text="'.esc_attr($preview).'" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_resolve_dispute"><input type="hidden" name="booking" value="'.(int)$row->id.'"><input type="hidden" name="decision" value="refund"><input type="hidden" name="reverse" value="1">'.wp_nonce_field('tcs_resolve_dispute','nonce',false,false).'<label>Причина исправления<textarea name="comment" required maxlength="1000" rows="3"></textarea></label><button class="tm-secondary" '.($available<(int)$row->price_cents?'disabled':'').'>Вернуть начисление ученику</button><p role="status" aria-live="polite"></p></form></details>';
        return $out;
    }
    private static function disputes(): string {
        global $wpdb;$table=Database::table('bookings');$resolved=self::queryValue('status')==='resolved';$where=$resolved?'resolved_by IS NOT NULL':"booking_status='disputed'";$id=absint(self::queryValue('id'));if($id)$where.=$wpdb->prepare(' AND id=%d',$id);$where.=self::participantWhere().self::dateWhere('start_at');
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");$rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY ".($resolved?'resolved_at DESC':'start_at ASC')." LIMIT 20 OFFSET %d",(self::pageNumber()-1)*20));
        $out='<p class="aw-muted">Откройте спор, проверьте участников, подтверждения и источник оплаты. До решения выплата заморожена.</p>'.self::filter('disputes',self::select('status','Показать',[''=>'Открытые споры','resolved'=>'Решения и исправления']).self::input('q','Участник','text','Имя, email или ID').self::dates().($id?'<input type="hidden" name="id" value="'.$id.'">':''));
        $out.=self::countLine($total);if(!$rows)return $out.self::empty($resolved?'Решений с такими условиями пока нет.':'Открытых споров с такими условиями нет.');$out.='<div class="aw-list">';
        foreach($rows as$row){$amount=Wallet::money((int)$row->price_cents).' BYN';$out.='<details class="aw-record" id="aw-dispute-'.(int)$row->id.'" '.($id?'open':'').'><summary class="aw-row aw-lesson-row"><span class="aw-person-title"><strong>Занятие #'.(int)$row->id.'</strong><small>'.Calendar::time($row->start_at).'</small></span><span data-label="Ученик">'.self::person((int)$row->student_id).'</span><span data-label="Преподаватель">'.self::person((int)$row->tutor_id).'</span><span>'.self::badge($row->booking_status).'</span><strong>'.$amount.'</strong></summary><div class="aw-detail">'.self::lessonDetail($row);
            if($row->booking_status==='disputed'){$refund='Вернуть '.$amount.' '.self::refundDestination($row).'.';$tutor=get_userdata((int)$row->tutor_id);$complete='Начислить '.$amount.' в заработок преподавателя '.($tutor?$tutor->display_name:'#'.$row->tutor_id).'.';if($row->payment_status==='unpaid'){$refund='Ранняя демозапись без оплаты: отменить занятие. Денежного перевода нет.';$complete='Ранняя демозапись без оплаты: признать проведённым. Денежного перевода нет.';}$out.='<section class="aw-decision"><h2>Решение по спору</h2><form class="tcs-dispute" data-refund-text="'.esc_attr($refund).'" data-complete-text="'.esc_attr($complete).'" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'"><input type="hidden" name="action" value="tcs_resolve_dispute"><input type="hidden" name="booking" value="'.(int)$row->id.'">'.wp_nonce_field('tcs_resolve_dispute','nonce',false,false).'<label>Решение<select name="decision" required><option value="">Выберите решение</option><option value="refund">Вернуть ученику</option><option value="complete" '.($row->end_at>Database::now()?'disabled':'').'>Признать проведённым и начислить преподавателю</option></select></label><p class="aw-decision-preview" data-decision-preview>После выбора здесь появится результат перевода.</p><label>Обоснование<textarea name="comment" required maxlength="1000" rows="3"></textarea></label><button>Сохранить решение</button><p role="status" aria-live="polite"></p></form></section>';}
            elseif(!empty($row->resolved_by))$out.='<p class="aw-note">Решение принял: '.self::person((int)$row->resolved_by).'</p>';
            $out.='</div></details>';
        }return $out.'</div>'.self::pager($total);
    }
    private static function history(): string {
        $args=['post_type'=>AdminHistory::TYPE,'post_status'=>'private','posts_per_page'=>20,'paged'=>self::pageNumber(),'orderby'=>'ID','order'=>'DESC'];$meta=[];
        if(isset(AdminHistory::ACTIONS[self::queryValue('action_type')]))$meta[]=['key'=>'_mv_admin_action','value'=>self::queryValue('action_type')];
        if(in_array(self::queryValue('object'),['user','profile','booking'],true))$meta[]=['key'=>'_mv_admin_object','value'=>self::queryValue('object')];if($meta)$args['meta_query']=$meta;
        if(absint(self::queryValue('object_id')))$args['meta_query'][]=['key'=>'_mv_admin_object_id','value'=>absint(self::queryValue('object_id'))];
        if(self::queryValue('q')!=='')$args['s']=self::queryValue('q');
        if(self::queryValue('actor')!==''){$ids=self::foundUsers(self::queryValue('actor'));$args['author__in']=$ids?:[-1];}
        // Reuse validated UTC bounds from the local date filters for WP_Query.
        self::dateWhere('post_date_gmt');$dateQuery=['column'=>'post_date_gmt','inclusive'=>true];
        try{$zone=new \DateTimeZone(self::queryValue('tz')?:'UTC');}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        if(self::queryValue('from')!=='')$dateQuery['after']=(new \DateTimeImmutable(self::queryValue('from'),$zone))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if(self::queryValue('until')!==''){$dateQuery['before']=(new \DateTimeImmutable(self::queryValue('until'),$zone))->modify('+1 day -1 second')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
        if(isset($dateQuery['after'])||isset($dateQuery['before']))$args['date_query']=[$dateQuery];$query=new \WP_Query($args);
        $options=[''=>'Все действия']+AdminHistory::ACTIONS;$out='<p class="aw-muted">Новые действия администратора с момента обновления. Прошлая финансовая история сохранена в операциях и карточках занятий.</p>'.self::filter('history',self::input('q','Поиск','text','Объект или причина').self::input('actor','Кто выполнил','text','Имя, email или ID').self::select('action_type','Действие',$options).self::select('object','Объект',[''=>'Все','user'=>'Пользователь','profile'=>'Анкета','booking'=>'Занятие']).self::dates().(absint(self::queryValue('object_id'))?'<input type="hidden" name="object_id" value="'.absint(self::queryValue('object_id')).'">':''));
        $out.=self::countLine((int)$query->found_posts);if(!$query->posts)return $out.self::empty('Административные действия с такими условиями не найдены.');$out.='<div class="aw-list">';
        foreach($query->posts as$post){$event=json_decode($post->post_content,true);if(!is_array($event))continue;$object=$event['object']??'';$id=(int)($event['id']??0);$href=match($object){'user'=>self::url('users',['id'=>$id]),'profile'=>self::url('profiles',['id'=>$id,'status'=>'all']),'booking'=>self::url('lessons',['id'=>$id]),default=>self::url('overview')};
            $out.='<details class="aw-record" id="aw-event-'.(int)$post->ID.'"><summary class="aw-row aw-history-row"><span class="aw-person-title"><strong>'.esc_html(AdminHistory::ACTIONS[$event['action']]??'Административное действие').'</strong><small>'.Calendar::time($post->post_date_gmt).'</small></span><span data-label="Кто">'.self::person((int)$post->post_author).'</span><a href="'.esc_url($href).'">'.esc_html(['user'=>'Пользователь','profile'=>'Анкета','booking'=>'Занятие'][$object]??'Объект').' #'.$id.'</a></summary><div class="aw-detail"><p>'.nl2br(esc_html((string)($event['reason']??''))).'</p><dl class="aw-facts">';
            foreach(($event['data']??[])as$key=>$value){if($value==='')continue;$label=['status_before'=>'Прежний статус','status_after'=>'Новый статус','amount'=>'Сумма, BYN','from'=>'Источник','to'=>'Получатель','reason_before'=>'Предыдущая причина / спор','roles_before'=>'Прежние роли','roles_after'=>'Новые роли','suspended_before'=>'Был приостановлен','suspended_after'=>'Приостановлен после действия','user'=>'Пользователь','payment_status'=>'Оплата'][$key]??$key;
                if(in_array($key,['from','to'],true))$text=self::account((string)$value);elseif(in_array($key,['status_before','status_after','payment_status'],true))$text=self::state((string)$value);else {if(is_array($value)&&in_array($key,['roles_before','roles_after'],true))$value=array_map(static fn($role)=>['tcs_student'=>'Ученик','tcs_tutor'=>'Преподаватель','tcs_manager'=>'Администратор','administrator'=>'Владелец'][$role]??$role,$value);$text=esc_html(is_array($value)?implode(', ',$value):(string)$value);}$out.='<div><dt>'.esc_html($label).'</dt><dd>'.$text.'</dd></div>';}
            $out.='</dl></div></details>';
        }return $out.'</div>'.self::pager((int)$query->found_posts);
    }
    public static function document(): string {
        if(!self::allowed())return '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Нет доступа</title><h1>Нет доступа</h1><p>Этот кабинет доступен только администраторам маркетплейса.</p></html>';
        $tabs=['overview'=>'Обзор','profiles'=>'Модерация анкет','users'=>'Пользователи','lessons'=>'Занятия','finance'=>'Финансы','packages'=>'Абонементы','disputes'=>'Споры','history'=>'Журнал действий'];
        $tab=self::queryValue('tab');if($tab==='demo'&&current_user_can('manage_options'))$tabs['demo']='Демоданные';if(!isset($tabs[$tab]))$tab='overview';
        try{$content=match($tab){'profiles'=>self::profiles(),'users'=>self::users(),'lessons'=>self::lessons(),'finance'=>self::finance(),'packages'=>self::packages(),'disputes'=>self::disputes(),'history'=>self::history(),'demo'=>DemoData::page(),default=>self::overview()};}catch(\Throwable $error){$content='<div class="aw-alert" role="alert">'.esc_html($error instanceof \RuntimeException?$error->getMessage():'Не удалось загрузить раздел. Обновите страницу.').'</div>'.self::link($tab,'Сбросить фильтры',[],'aw-button');}
        $counts=wp_count_posts('tutor_profile');global $wpdb;$b=Database::table('bookings');$disputes=(int)$wpdb->get_var("SELECT COUNT(*) FROM $b WHERE booking_status='disputed'");
        $out='<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.esc_html($tabs[$tab]).' — ЛингВокс</title><link rel="stylesheet" href="'.esc_url(get_theme_file_uri('/assets/fonts/fonts.css')).'"><style>'.file_get_contents(dirname(__DIR__).'/assets/admin.css').'</style></head><body><a class="aw-skip" href="#aw-content">Перейти к содержимому</a><div class="aw-shell"><aside class="aw-sidebar"><a class="aw-brand" href="'.esc_url(self::url('overview')).'"><img src="'.esc_url(plugins_url('assets/icon-brand.png',dirname(__DIR__).'/tutor-core-system.php')).'" width="25" height="25" alt="">ЛингВокс</a><span class="aw-workspace-label">Управление платформой</span><nav aria-label="Разделы управления">';
        foreach($tabs as$key=>$label){if($key==='demo')continue;$icon=['overview'=>'overview','profiles'=>'profile','users'=>'profile','lessons'=>'lessons','finance'=>'finance','packages'=>'lessons','disputes'=>'lessons','history'=>'overview'][$key]??'overview';$count=$key==='profiles'?(int)($counts->pending??0):($key==='disputes'?$disputes:0);$out.='<a href="'.esc_url(self::url($key)).'" '.($key===$tab?'aria-current="page"':'').'><img src="'.esc_url(plugins_url('assets/icon-'.$icon.'.png',dirname(__DIR__).'/tutor-core-system.php')).'" width="19" height="19" alt=""><span>'.esc_html($label).'</span>'.($count?'<small>'.$count.'</small>':'').'</a>';}
        $out.='</nav><div class="aw-sidebar-bottom">'.self::link('overview','На главный экран').'<a href="'.esc_url(home_url('/tutors/')).'">Открыть каталог</a>';
        if(current_user_can('manage_options'))$out.=self::link('demo','Демоданные').'<a href="'.esc_url(admin_url()).'">Технические настройки WordPress</a>';
        $out.='<small>ЛингВокс '.esc_html(VERSION).'</small></div></aside><main><header class="aw-header"><div><p class="aw-eyebrow">КАБИНЕТ АДМИНИСТРАТОРА</p><h1>'.esc_html($tabs[$tab]).'</h1></div><div class="aw-account"><strong>'.esc_html(wp_get_current_user()->display_name).'</strong><span>'.(current_user_can('manage_options')?'Владелец сайта':'Администратор').'</span><a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">Выйти</a></div></header><div class="aw-content" id="aw-content"><div class="aw-topline"><span data-local-zone>Время UTC</span><span>Учебный проект · BYN</span></div>';
        $installError=(string)get_option('tcs_coursework_error_v1');if($installError!=='')$out.='<p class="aw-alert">'.esc_html($installError).'</p>';
        return $out.$content.'</div></main></div><div id="aw-toast" role="status" aria-live="polite" hidden></div><dialog id="aw-confirm"><h2>Подтвердите действие</h2><p></p><div class="aw-actions"><button data-confirm-yes>Подтвердить</button><button data-confirm-no class="tm-secondary">Назад</button></div></dialog>'.Calendar::script().'<script src="'.esc_url(plugins_url('assets/admin.js',dirname(__DIR__).'/tutor-core-system.php')).'?v='.VERSION.'" defer></script></body></html>';
    }
}

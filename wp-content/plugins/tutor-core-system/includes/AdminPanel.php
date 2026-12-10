<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class AdminPanel {
    public static function allowed(): bool {
        return current_user_can('tcs_manage') || current_user_can('manage_options');
    }

    public static function hooks(): void {
        add_action('init',[self::class,'install'],5);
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
                $result=wp_update_post(['ID'=>$id,'post_status'=>$op==='approve'?'publish':'draft'],true);
                if (is_wp_error($result)) throw new \RuntimeException('Не удалось изменить анкету.');
                update_post_meta($id,'_tcs_moderation_reason',$op==='reject'?$reason:'');
                update_post_meta($id,'_tcs_moderated_by',get_current_user_id());
                update_post_meta($id,'_tcs_moderated_at',Database::now());
                $message=$op==='approve'?'Анкета опубликована.':'Анкета отклонена. Причина доступна репетитору.';
            } elseif (in_array($op,['grant_manager','revoke_manager','suspend','restore'],true)) {
                $id=absint(Auth::value('user'));
                $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$id);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) {$lock=null;throw new \RuntimeException('Пользователь сейчас изменяется. Повторите попытку.');}
                clean_user_cache($id);
                $target=get_userdata($id);
                if (!$target) throw new \RuntimeException('Пользователь не найден.');
                if ($id===get_current_user_id() || user_can($target,'manage_options')) throw new \RuntimeException('Эту учётную запись нельзя изменить из кабинета маркетплейса.');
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

    private static function queryValue(string $key): string {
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
        return esc_html(['pending'=>'На модерации','publish'=>'Опубликована','draft'=>'Черновик / отклонена','scheduled'=>'Запланировано','completed'=>'Проведено','cancelled'=>'Отменено','disputed'=>'Спор','held'=>'В резерве','released'=>'Начислено','refunded'=>'Возвращено','unpaid'=>'Без оплаты','topup'=>'Демопополнение','hold'=>'Резервирование','refund'=>'Возврат','release'=>'Начисление','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат остатка','reversal'=>'Обратное начисление'][$value]??$value);
    }

    private static function overview(): string {
        global $wpdb;
        $b=Database::table('bookings'); $j=Database::table('wallet_transactions');
        $users=count_users();
        $roleCounts=$users['avail_roles']??[];
        $counts=wp_count_posts('tutor_profile');
        $items=[
            'Ученики'=>(string)($roleCounts['tcs_student']??0),
            'Репетиторы'=>(string)($roleCounts['tcs_tutor']??0),
            'Анкеты на модерации'=>(string)($counts->pending??0),
            'Всего занятий'=>(string)$wpdb->get_var("SELECT COUNT(*) FROM $b"),
            'Открытые споры'=>(string)$wpdb->get_var("SELECT COUNT(*) FROM $b WHERE booking_status='disputed'"),
            'В резерве, USD'=>Wallet::money((int)$wpdb->get_var("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE payment_status='held'")),
            'Начислено репетиторам, USD'=>Wallet::money((int)$wpdb->get_var("SELECT COALESCE(SUM(CASE WHEN entry_type='release' THEN amount_cents ELSE -amount_cents END),0) FROM $j WHERE entry_type IN ('release','reversal')")),
            'Возвращено ученикам, USD'=>Wallet::money((int)$wpdb->get_var("SELECT COALESCE(SUM(amount_cents),0) FROM $j WHERE entry_type='refund'")),
        ];
        $out='<div class="tm-cards">';
        foreach ($items as $label=>$value) $out.='<article class="tm-card"><p>'.esc_html($label).'</p><strong>'.esc_html($value).'</strong></article>';
        return $out.'</div><section class="tm-card"><h2>Работа маркетплейса</h2><p>Начните с анкет на модерации и открытых споров. Все суммы относятся к учебному демобалансу.</p><p><a class="tm-link" href="'.esc_url(add_query_arg('tab','profiles',home_url('/market-admin/'))).'">Перейти к модерации →</a></p></section>';
    }

    private static function profiles(): string {
        $status=self::queryValue('status');
        if (!in_array($status,['pending','publish','draft','all'],true)) $status='pending';
        $query=new \WP_Query(['post_type'=>'tutor_profile','post_status'=>$status==='all'?['pending','publish','draft']:$status,
            'posts_per_page'=>20,'paged'=>self::pageNumber(),'s'=>self::queryValue('q'),'orderby'=>'modified','order'=>'DESC']);
        $out='<form class="tm-filter" method="get"><input type="hidden" name="tab" value="profiles"><label>Статус <select name="status">';
        foreach (['pending'=>'На модерации','publish'=>'Опубликованы','draft'=>'Черновики / отклонены','all'=>'Все'] as $key=>$label) $out.='<option value="'.$key.'" '.selected($status,$key,false).'>'.$label.'</option>';
        $out.='</select></label><label>Поиск <input name="q" value="'.esc_attr(self::queryValue('q')).'" placeholder="Имя или описание"></label><button>Показать</button></form>';
        if (!$query->posts) $out.='<p class="tm-empty">Анкет с такими условиями нет.</p>';
        foreach ($query->posts as $post) {
            $terms=wp_get_object_terms($post->ID,'tutor_subject',['fields'=>'names']);
            $out.='<article class="tm-card"><div class="tm-row"><h2>'.esc_html($post->post_title).'</h2><span class="tm-badge">'.self::state($post->post_status).'</span></div><p>'.self::name((int)$post->post_author).' · '.esc_html(Profiles::rate((int)$post->ID)).' USD/час</p><p>'.nl2br(esc_html($post->post_content)).'</p><p>Языки: '.esc_html(is_wp_error($terms)?'—':implode(', ',$terms)).'</p>';
            if (class_exists(Profiles::class)) $out.=Profiles::photoHtml((int)$post->ID);
            if (class_exists(LanguageProfiles::class)) $out.=LanguageProfiles::details((int)$post->ID,true);
            $education=(string)get_post_meta($post->ID,'_tcs_education',true);
            $experience=(string)get_post_meta($post->ID,'_tcs_experience',true);
            if ($education!=='') $out.='<p><strong>Образование:</strong> '.nl2br(esc_html($education)).'</p>';
            if ($experience!=='') $out.='<p><strong>Опыт:</strong> '.(int)$experience.' полных лет</p>';
            $body='<input type="hidden" name="profile" value="'.(int)$post->ID.'"><input type="hidden" name="expected" value="'.esc_attr($post->post_status).'"><input type="hidden" name="revision" value="'.esc_attr(self::revision($post)).'">';
            if ($post->post_status!=='publish') $out.=self::form('approve',$body.'<button>Одобрить и опубликовать</button>');
            $out.=self::form('reject',$body.'<label>Причина отклонения <textarea name="reason" required maxlength="500" rows="2"></textarea></label><button class="tm-secondary">'.($post->post_status==='publish'?'Снять с публикации':'Отклонить анкету').'</button>');
            $out.='</article>';
        }
        return $out.self::pager((int)$query->found_posts);
    }

    private static function users(): string {
        $search=self::queryValue('q');
        $role=self::queryValue('role');
        $args=['number'=>20,'paged'=>self::pageNumber(),'orderby'=>'registered','order'=>'DESC',
            'role__in'=>['tcs_student','tcs_tutor','tcs_manager','administrator'],'count_total'=>true];
        if (in_array($role,['tcs_student','tcs_tutor','tcs_manager'],true)) $args['role__in']=[$role];
        if ($search!=='') {$args['search']='*'.$search.'*';$args['search_columns']=['user_login','user_email','display_name'];}
        $query=new \WP_User_Query($args);
        $out='<form class="tm-filter" method="get"><input type="hidden" name="tab" value="users"><label>Поиск <input name="q" placeholder="Логин, имя или email" value="'.esc_attr($search).'"></label><label>Роль <select name="role">';
        foreach ([''=>'Все','tcs_student'=>'Ученики','tcs_tutor'=>'Репетиторы','tcs_manager'=>'Администраторы маркетплейса'] as $key=>$label) $out.='<option value="'.$key.'" '.selected($role,$key,false).'>'.$label.'</option>';
        $out.='</select></label><button>Найти</button></form>';
        if (!$query->get_results()) $out.='<p class="tm-empty">Пользователи не найдены.</p>';
        foreach ($query->get_results() as $user) {
            $roles=[];
            foreach (['tcs_student'=>'Ученик','tcs_tutor'=>'Репетитор','tcs_manager'=>'Администратор маркетплейса','administrator'=>'Владелец / технический администратор'] as $key=>$label) if (in_array($key,$user->roles,true)) $roles[]=$label;
            $suspended=(bool)get_user_meta($user->ID,'_tcs_suspended',true);
            $out.='<article class="tm-card"><div class="tm-row"><h2>'.esc_html($user->display_name).'</h2><span class="tm-badge">'.($suspended?'Доступ приостановлен':'Активен').'</span></div><p>#'.(int)$user->ID.' · '.esc_html($user->user_login).' · '.esc_html($user->user_email).'</p><p>'.esc_html(implode(', ',$roles)).'</p>';
            if ($suspended) $out.='<p>Причина: '.esc_html(get_user_meta($user->ID,'_tcs_suspension_reason',true)).'</p>';
            $body='<input type="hidden" name="user" value="'.(int)$user->ID.'">';
            if ($user->ID!==get_current_user_id() && !user_can($user,'manage_options')) {
                if (current_user_can('manage_options')) $out.=self::form(in_array('tcs_manager',$user->roles,true)?'revoke_manager':'grant_manager',$body.'<button class="tm-secondary">'.(in_array('tcs_manager',$user->roles,true)?'Снять права администратора маркетплейса':'Назначить администратором маркетплейса').'</button>');
                if (!user_can($user,'tcs_manage')) {
                    $out.=self::form($suspended?'restore':'suspend',$body.($suspended?'':'<label>Причина приостановки <textarea name="reason" required maxlength="500" rows="2"></textarea></label>').'<button class="tm-secondary">'.($suspended?'Возобновить доступ':'Приостановить доступ').'</button>');
                }
            }
            $out.='</article>';
        }
        return $out.self::pager((int)$query->get_total());
    }

    private static function lessons(): string {
        global $wpdb;
        $table=Database::table('bookings');
        $status=self::queryValue('status');
        $where='1=1';
        if (in_array($status,['scheduled','completed','cancelled','disputed'],true)) $where=$wpdb->prepare('booking_status=%s',$status);
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");
        $offset=(self::pageNumber()-1)*20;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY start_at DESC LIMIT 20 OFFSET %d",$offset));
        $out='<form class="tm-filter" method="get"><input type="hidden" name="tab" value="lessons"><label>Статус <select name="status">';
        foreach ([''=>'Все','scheduled'=>'Запланированы','completed'=>'Проведены','cancelled'=>'Отменены','disputed'=>'Споры'] as $key=>$label) $out.='<option value="'.$key.'" '.selected($status,$key,false).'>'.$label.'</option>';
        $out.='</select></label><button>Показать</button></form><div class="tm-table"><table><thead><tr><th>Занятие</th><th>Ученик</th><th>Репетитор</th><th>Статус</th><th>Оплата</th><th>USD</th></tr></thead><tbody>';
        foreach ($rows as $row) $out.='<tr><td>#'.(int)$row->id.'<br>'.self::date($row->start_at).'</td><td>'.self::name((int)$row->student_id).'</td><td>'.self::name((int)$row->tutor_id).'</td><td>'.self::state($row->booking_status).'</td><td>'.self::state($row->payment_status).'</td><td>'.esc_html(Wallet::money((int)$row->price_cents)).'</td></tr>';
        if (!$rows) $out.='<tr><td colspan="6">Занятий пока нет.</td></tr>';
        return $out.'</tbody></table></div>'.self::pager($total);
    }

    private static function finance(): string {
        global $wpdb;
        $table=Database::table('wallet_transactions');
        $type=self::queryValue('type');
        $user=absint(self::queryValue('user'));
        $where='1=1';
        if (in_array($type,['topup','hold','release','refund','package_buy','package_refund','reversal'],true)) $where.=$wpdb->prepare(' AND entry_type=%s',$type);
        if ($user) $where.=$wpdb->prepare(' AND user_id=%d',$user);
        $total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where");
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT 20 OFFSET %d",(self::pageNumber()-1)*20));
        $out='<p class="tm-note">Операции с учебным демобалансом. Прямое редактирование остатков не требуется: каждое движение связано с пополнением или занятием.</p><form class="tm-filter" method="get"><input type="hidden" name="tab" value="finance"><label>Операция <select name="type">';
        foreach ([''=>'Все','topup'=>'Демопополнение','hold'=>'Резервирование','refund'=>'Возврат','release'=>'Начисление','package_buy'=>'Покупка абонемента','package_refund'=>'Возврат остатка','reversal'=>'Обратное начисление'] as $key=>$label) $out.='<option value="'.$key.'" '.selected($type,$key,false).'>'.$label.'</option>';
        $out.='</select></label><label>ID пользователя <input name="user" type="number" min="1" value="'.($user?:'').'"></label><button>Показать</button></form><div class="tm-table"><table><thead><tr><th>Дата</th><th>Пользователь</th><th>Операция</th><th>Занятие</th><th>Сумма, USD</th><th>Остаток, USD</th></tr></thead><tbody>';
        foreach ($rows as $row) $out.='<tr><td>'.self::date($row->created_at).'</td><td>'.self::name((int)$row->user_id).'</td><td>'.self::state($row->entry_type).'</td><td>'.($row->booking_id?'#'.(int)$row->booking_id:'—').'</td><td>'.esc_html(Wallet::money((int)$row->amount_cents)).'</td><td>'.esc_html($row->balance_after_cents===null?'—':Wallet::money((int)$row->balance_after_cents)).'</td></tr>';
        if (!$rows) $out.='<tr><td colspan="6">Операций пока нет.</td></tr>';
        return $out.'</tbody></table></div>'.self::pager($total);
    }

    public static function document(): string {
        if (!self::allowed()) return '<!doctype html><html lang="ru"><meta charset="utf-8"><title>Нет доступа</title><h1>Нет доступа</h1><p>Этот кабинет доступен только администраторам маркетплейса.</p><a href="'.esc_url(home_url('/dashboard/')).'">В личный кабинет</a></html>';
        $tabs=['overview'=>'Обзор','profiles'=>'Модерация анкет','users'=>'Пользователи','lessons'=>'Занятия','finance'=>'Финансы','disputes'=>'Споры'];
        if (current_user_can('manage_options') && class_exists(DemoData::class)) $tabs['demo']='Демоданные';
        $tab=self::queryValue('tab');
        if (!isset($tabs[$tab])) $tab='overview';
        $installError=(string)get_option('tcs_coursework_error_v1');
        $content=match($tab) {'profiles'=>self::profiles(),'users'=>self::users(),'lessons'=>self::lessons(),'finance'=>self::finance(),'disputes'=>self::disputes(),'demo'=>DemoData::page(),default=>self::overview()};
        if ($installError!=='') $content='<section class="tm-card" role="alert"><h2>Заполнение сайта</h2><p>'.esc_html($installError).'</p><p>Обновите страницу через минуту для повторной попытки.</p></section>'.$content;
        $out='<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.esc_html($tabs[$tab]).' — MarleVox</title><style>'.self::styles().'</style></head><body><div class="tm-shell"><aside class="tm-sidebar"><a class="tm-brand" href="'.esc_url(home_url('/market-admin/')).'">MarleVox<span>УПРАВЛЕНИЕ</span></a><nav aria-label="Разделы управления">';
        foreach ($tabs as $key=>$label) $out.='<a '.($key===$tab?'aria-current="page"':'').' href="'.esc_url(add_query_arg('tab',$key,home_url('/market-admin/'))).'">'.esc_html($label).'</a>';
        $out.='</nav><div class="tm-sidebar-bottom"><a href="'.esc_url(home_url('/tutors/')).'">Открыть каталог ↗</a>';
        if (current_user_can('manage_options')) $out.='<a href="'.esc_url(admin_url()).'">Технические настройки WordPress ↗</a>';
        $out.='<small>Учебный проект · '.esc_html(VERSION).'</small></div></aside><main><header class="tm-header"><div><p class="tm-eyebrow">КАБИНЕТ АДМИНИСТРАТОРА</p><h1>'.esc_html($tabs[$tab]).'</h1></div><div class="tm-account">'.esc_html(wp_get_current_user()->display_name).'<a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">Выйти</a></div></header><div class="tm-content">'.$content.'</div></main></div>'.self::script().Calendar::script().'</body></html>';
        return $out;
    }

    private static function disputes(): string {
        ob_start(); Disputes::page(); return (string)ob_get_clean();
    }

    private static function styles(): string {
        return <<<'CSS'
*{box-sizing:border-box}body{margin:0;background:#f4f6fb;color:#18243b;font:15px/1.55 system-ui,-apple-system,Segoe UI,sans-serif}a{color:#315bd6;text-decoration:none}button,a,input,select,textarea{outline-offset:3px}button:focus-visible,a:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{outline:3px solid #718dff}.tm-shell{display:grid;grid-template-columns:244px minmax(0,1fr);min-height:100vh}.tm-sidebar{background:#17233c;color:#d9e2f5;padding:30px 20px;display:flex;flex-direction:column;gap:32px}.tm-brand{color:#fff;font-size:23px;font-weight:750;letter-spacing:-.7px;padding:0 12px}.tm-brand span{display:block;font-size:10px;letter-spacing:2px;color:#a8b8da;margin-top:3px}.tm-sidebar nav{display:grid;gap:7px}.tm-sidebar nav a{padding:12px 14px;border-radius:9px;color:#c5d0e6}.tm-sidebar nav a:hover{background:#233451;color:#fff}.tm-sidebar nav a[aria-current]{background:#365ed5;color:white;font-weight:650}.tm-sidebar-bottom{margin-top:auto;display:grid;gap:16px;padding:12px;font-size:12px}.tm-sidebar-bottom a{color:#bccbeb}.tm-sidebar-bottom small{color:#8e9fbd}.tm-header{display:flex;justify-content:space-between;align-items:center;gap:20px;padding:30px 38px;background:white;border-bottom:1px solid #e6eaf2}.tm-eyebrow{font-size:10px;font-weight:750;letter-spacing:1.6px;color:#77839d;margin:0 0 7px}h1{font-size:29px;letter-spacing:-.7px;margin:0}h2{font-size:18px;margin:0 0 12px}h3{font-size:17px}p{margin:8px 0 15px}.tm-account{max-width:45%;overflow-wrap:anywhere;display:flex;align-items:center;gap:18px;font-size:13px}.tm-account a{color:#64718a}.tm-content{padding:30px 38px;max-width:1600px}.tm-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px}.tm-card{background:white;border:1px solid #e4e9f2;border-radius:13px;padding:22px;margin-bottom:20px;box-shadow:0 3px 12px #20335804}.tm-cards .tm-card{margin-bottom:0}.tm-cards+.tm-card{margin-top:24px}.tm-cards p{font-size:12px;color:#68758e;margin:0 0 14px}.tm-cards strong{font-size:28px;letter-spacing:-.6px}.tm-card p,.tm-row h2{overflow-wrap:anywhere}.tm-row h2{min-width:0}.tm-row{display:flex;justify-content:space-between;gap:16px;align-items:start}.tm-badge{display:inline-block;background:#edf2ff;color:#3657ae;border-radius:20px;font-size:12px;padding:4px 11px;white-space:nowrap}small{color:#77839a}.tm-filter{display:flex;align-items:end;gap:14px;flex-wrap:wrap;margin-bottom:24px}.tm-filter label,.tm-admin-form label{display:grid;gap:6px;font-size:13px;font-weight:600}.tm-admin-form{margin-top:16px}.tm-admin-form label{max-width:620px}.tm-admin-form button{margin-top:9px}input,select,textarea{font:inherit;background:white;border:1px solid #cdd5e3;border-radius:7px;padding:9px 11px;color:#18243b;min-height:40px}textarea{width:100%;resize:vertical}button{font:600 13px system-ui;cursor:pointer;border:1px solid transparent;border-radius:7px;padding:11px 16px;min-height:42px;background:#365ed5;color:#fff}button:hover{background:#294bb9}button:disabled{opacity:.6;cursor:wait}.tm-secondary{background:#f2f5fa;color:#354765;border-color:#dbe2ef}.tm-secondary:hover{background:#e8edf7}.tm-table{overflow:auto;background:white;border:1px solid #e3e8f1;border-radius:12px}table{width:100%;border-collapse:collapse;font-size:13px;text-align:left}th{background:#f9fbfe;color:#68758d;font-size:11px;text-transform:uppercase;letter-spacing:.5px;padding:15px 18px;font-weight:650}td{padding:17px 18px;border-top:1px solid #edf0f6;vertical-align:top}td small{white-space:nowrap}.tm-pager{display:flex;gap:20px;justify-content:center;align-items:center;margin-top:22px;font-size:13px}.tm-empty{background:white;border:1px dashed #cbd6e8;padding:40px;text-align:center;border-radius:12px;color:#6b7890}.tm-note{color:#63718a;font-size:13px}.tm-admin-form [role=status],.tcs-dispute [role=status]{font-size:13px;color:#344e86}.tm-link{font-weight:600}.tcs-dispute label{display:grid;gap:6px;max-width:620px}.tcs-dispute textarea{max-width:100%}.tcs-dispute label{min-width:0}.tcs-dispute select{width:100%;min-width:0;max-width:100%}.wrap>h1{display:none}.wrap>section{border:1px solid #e4e9f2;border-radius:12px}.button-primary{background:#365ed5;color:white}@media(max-width:1100px){.tm-cards{grid-template-columns:repeat(2,minmax(0,1fr))}.tm-shell{grid-template-columns:210px minmax(0,1fr)}.tm-content{padding:24px}.tm-header{padding:24px}}@media(max-width:720px){.tm-shell{display:block}.tm-sidebar{padding:20px;gap:20px}.tm-sidebar nav{display:flex;overflow:auto;gap:8px}.tm-sidebar nav a{white-space:nowrap;padding:9px 12px}.tm-sidebar-bottom{display:none}.tm-header{padding:20px;align-items:start}.tm-account{flex-direction:column;gap:6px;align-items:end}h1{font-size:24px}.tm-content{padding:18px}.tm-row{flex-direction:column}.tm-cards{gap:12px}.tm-cards .tm-card{padding:17px}.tm-cards strong{font-size:24px}.tm-filter>*{max-width:100%}}
CSS;
    }

    private static function script(): string {
        return <<<'HTML'
<script>
document.querySelectorAll('form.tm-admin-form').forEach(form=>{
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        const button=form.querySelector('button'),status=form.querySelector('[role="status"]');
        if(button.disabled) return;
        button.disabled=true;status.textContent='Сохраняем…';
        try{
            const response=await fetch(form.getAttribute('action'),{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
            const result=await response.json();
            if(!result||typeof result.success!=='boolean')throw new Error();
            status.textContent=result.data.message;
            if(result.success)window.location.reload();
        }catch{status.textContent='Не удалось получить ответ сервера. Проверьте состояние перед повторной отправкой.';}
        finally{button.disabled=false;}
    });
});
</script>
HTML;
    }
}

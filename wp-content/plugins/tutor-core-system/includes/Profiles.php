<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Profiles {
    public static function register(): void {
        register_post_type('tutor_profile',[
            'labels'=>['name'=>'Анкеты репетиторов','singular_name'=>'Анкета репетитора'],
            'public'=>true,'show_in_rest'=>false,'has_archive'=>false,'rewrite'=>['slug'=>'tutors','with_front'=>false],
            'supports'=>['title','editor','author','thumbnail'],
            'capability_type'=>['tcs_profile','tcs_profiles'],'map_meta_cap'=>true,
            'capabilities'=>['create_posts'=>'manage_options'],
        ]);
        register_taxonomy('tutor_subject','tutor_profile',['labels'=>['name'=>'Предметы'],'public'=>true,'show_in_rest'=>false,'show_admin_column'=>true,'hierarchical'=>true,'rewrite'=>false]);
    }

    public static function adminCaps(): void {
        $role=get_role('administrator');
        if (!$role) return;
        $type=get_post_type_object('tutor_profile');
        if (!$type) return;
        $changed=false;
        foreach ((array)$type->cap as $cap) {
            // Generated names start with edit_, publish_, delete_, or read_.
            if (is_string($cap) && str_contains($cap,'tcs_') && !$role->has_cap($cap)) {
                $role->add_cap($cap);
                $changed=true;
            }
        }
        // The current user may have loaded capabilities before this repair.
        if ($changed) {
            $user=wp_get_current_user();
            if (in_array('administrator',(array)$user->roles,true)) $user->get_role_caps();
        }
    }

    public static function hooks(): void {
        add_action('init',[self::class,'adminCaps'],20);
        add_shortcode('tcs_catalog',[self::class,'catalog']);
        add_action('admin_post_tcs_profile',[self::class,'save']);
        add_action('init',static function(){
            if (get_option('tcs_subject_seed')) return;
            foreach (['Математика','Физика','Английский язык','Русский язык','Белорусский язык','Химия','Биология','Информатика','История'] as $name) {
                if (!term_exists($name,'tutor_subject')) wp_insert_term($name,'tutor_subject');
            }
            update_option('tcs_subject_seed',1,false);
        },30);
    }

    public static function profileId(int $user): int {
        $ids=get_posts(['post_type'=>'tutor_profile','post_status'=>['draft','pending','publish','private'],'author'=>$user,'fields'=>'ids','numberposts'=>1,'orderby'=>'ID','order'=>'ASC']);
        return (int)($ids[0] ?? 0);
    }

    public static function editForm(): string {
        $user=get_current_user_id(); $id=self::profileId($user); $post=$id?get_post($id):null;
        $rate=$id?get_post_meta($id,'_tcs_rate',true):'';
        $links=get_user_meta($user,'_tcs_meetings',true);
        if (!is_array($links)) {
            $links=[];
            $legacy=(string)get_user_meta($user,'_tcs_meeting',true);
            foreach (['google_meet','zoom','telegram'] as $service) {
                if ($legacy!=='' && self::validMeeting($service,$legacy)) $links[$service]=$legacy;
            }
        }
        $chosen=$id?wp_get_object_terms($id,'tutor_subject',['fields'=>'ids']):[];
        if (is_wp_error($chosen)) $chosen=[];
        $terms=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false]); if(is_wp_error($terms))$terms=[];
        $out='<h2>Анкета репетитора</h2><p>Статус: '.esc_html($post?->post_status ?? 'Не создана').'</p><form id="tcs-profile-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'" novalidate><input type="hidden" name="action" value="tcs_profile">'.wp_nonce_field('tcs_profile','_wpnonce',true,false);
        if ($id && get_post_meta($id,'_tcs_moderation_reason',true)) $out.='<p role="status">Причина отклонения: '.esc_html(get_post_meta($id,'_tcs_moderation_reason',true)).'</p>';
        $out.='<p><label>Имя <input name="title" required maxlength="100" value="'.esc_attr($post?->post_title ?? wp_get_current_user()->display_name).'"></label></p>';
        $out.='<p><label>Описание <textarea name="description" required maxlength="5000">'.esc_textarea($post?->post_content ?? '').'</textarea></label></p>';
        $out.='<p><label>Цена за час, BYN <input name="rate" type="number" step="0.01" min="0.01" max="10000" required value="'.esc_attr($rate).'"></label></p><fieldset><legend>Предметы</legend>';
        foreach($terms as $term) $out.='<label><input type="checkbox" name="subjects[]" value="'.esc_attr((string)$term->term_id).'" '.checked(in_array($term->term_id,$chosen),true,false).'>'.esc_html($term->name).'</label><br>';
        $out.='</fieldset><fieldset><legend>Ссылки для связи (приватные, необязательные)</legend>';
        foreach (['google_meet'=>['Google Meet','https://meet.google.com/abc-defg-hij'],
            'zoom'=>['Zoom','https://zoom.us/j/123456789'],
            'telegram'=>['Telegram','https://t.me/username']] as $key=>[$label,$example]) {
            $out.='<p><label for="tcs-'.$key.'">'.esc_html($label).'</label><br><input id="tcs-'.$key.'" type="url" name="'.$key.'" aria-describedby="tcs-'.$key.'-hint tcs-'.$key.'-error" placeholder="'.esc_attr($example).'" value="'.esc_attr((string)($links[$key]??'')).'"><br><small id="tcs-'.$key.'-hint">Например: '.esc_html($example).'</small><span id="tcs-'.$key.'-error" data-error="'.$key.'" role="alert" style="display:block;color:#b32d2e"></span></p>';
        }
        $out.='</fieldset><p data-profile-status role="status" aria-live="polite"></p><button>Сохранить и отправить на модерацию</button></form>';
        $out.=self::formScript();
        return $out;
    }

    public static function save(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_die('Метод недопустим','',['response'=>405]);
        check_admin_referer('tcs_profile');
        $user=get_current_user_id();
        if(!Auth::role($user,'tutor')||!Auth::verified($user)) wp_die('Нет доступа','',['response'=>403]);
        $title=sanitize_text_field(Auth::value('title')); $description=sanitize_textarea_field(Auth::value('description'));
        $rate=str_replace(',','.',Auth::value('rate'));
        $links=[]; $errors=[];
        foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
            $value=trim(Auth::value($key));
            if (!self::validMeeting($key,$value)) $errors[$key]='Укажите ссылку '.$label.' в формате HTTPS из примера или оставьте поле пустым.';
            $links[$key]=$value;
        }
        $raw=$_POST['subjects']??[];
        $subjects=is_array($raw)?array_values(array_unique(array_filter(array_map(static fn($v)=>is_scalar($v)?absint($v):0,$raw)))):[];
        if(!$title||strlen($title)>300) $errors['title']='Укажите имя (до 100 символов).';
        if(!$description||strlen($description)>20000) $errors['description']='Заполните описание (до 5000 символов).';
        if(!preg_match('/^\\d{1,5}(\\.\\d{1,2})?$/D',$rate)||(float)$rate<0.01||(float)$rate>10000) $errors['rate']='Укажите цену от 0,01 до 10000 BYN.';
        if(!$subjects||count($subjects)>30) $errors['subjects']='Выберите хотя бы один предмет.';
        foreach($subjects as $term) if(!term_exists($term,'tutor_subject')) $errors['subjects']='Выберите предмет из списка.';
        if($errors) wp_send_json_error(['errors'=>$errors],422);
        global $wpdb;
        $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$user);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) wp_send_json_error(['message'=>'Анкета уже сохраняется. Повторите попытку.'],409);
        $saveFailed=false;
        try {
            $id=self::profileId($user);
            $data=['post_type'=>'tutor_profile','post_author'=>$user,'post_title'=>$title,'post_content'=>$description,'post_status'=>'pending'];
            if($id)$data['ID']=$id;
            $id=wp_insert_post($data,true);
            if(is_wp_error($id)) throw new \RuntimeException('Profile save failed');
            update_post_meta($id,'_tcs_rate',number_format((float)$rate,2,'.',''));
            $result=wp_set_object_terms($id,$subjects,'tutor_subject');
            if(is_wp_error($result)) throw new \RuntimeException('Subject save failed');
            update_user_meta($user,'_tcs_meetings',$links);
            delete_user_meta($user,'_tcs_meeting');
        } catch (\Throwable $e) {
            $saveFailed=true;
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
        if($saveFailed) wp_send_json_error(['message'=>'Не удалось сохранить анкету. Повторите попытку.'],500);
        wp_send_json_success(['message'=>'Анкета отправлена на модерацию.']);
    }


    public static function validMeeting(string $service,string $value): bool {
        if ($value==='') return true;
        if (strlen($value)>2048 || !filter_var($value,FILTER_VALIDATE_URL)) return false;
        $parts=wp_parse_url($value);
        if (!is_array($parts) || ($parts['scheme']??'')!=='https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return false;
        $host=strtolower($parts['host']??'');
        $path=$parts['path']??'';
        return match ($service) {
            'google_meet'=>$host==='meet.google.com' && (bool)preg_match('~^/[a-z]{3}-[a-z]{4}-[a-z]{3}/?$~iD',$path),
            'zoom'=>($host==='zoom.us'||str_ends_with($host,'.zoom.us'))
                && (bool)preg_match('~^/(?:j/[0-9]+|my/[A-Za-z0-9._-]+)/?$~D',$path),
            'telegram'=>$host==='t.me' && (bool)preg_match('~^/(?:[A-Za-z0-9_]{5,32}|\+[A-Za-z0-9_-]+|joinchat/[A-Za-z0-9_-]+)/?$~D',$path),
            default=>false,
        };
    }

    private static function formScript(): string {
        return <<<'HTML'
<script>
(() => {
    const form=document.getElementById('tcs-profile-form');
    if (!form) return;
    const status=form.querySelector('[data-profile-status]');
    const button=form.querySelector('button');
    function clearErrors() {
        form.querySelectorAll('[data-error]').forEach(node=>node.textContent='');
        form.querySelectorAll('[aria-invalid]').forEach(node=>node.removeAttribute('aria-invalid'));
        status.textContent='';
    }
    function showErrors(errors) {
        let first;
        Object.entries(errors).forEach(([key,message])=>{
            const input=form.elements.namedItem(key==='subjects'?'subjects[]':key);
            const field=input instanceof RadioNodeList?input[0]:input;
            if (!field) { status.textContent=message; return; }
            let node=form.querySelector('[data-error="'+key+'"]');
            if (!node) {
                node=document.createElement('span');
                node.dataset.error=key;
                node.id='tcs-'+key+'-error';
                node.setAttribute('role','alert');
                node.style.cssText='display:block;color:#b32d2e';
                field.closest(key==='subjects'?'fieldset':'p').append(node);
                field.setAttribute('aria-describedby',node.id);
            }
            node.textContent=message;
            field.setAttribute('aria-invalid','true');
            first??=field;
        });
        first?.focus();
    }
    function validLink(service,value) {
        if(value==='') return true;
        if(value.length>2048) return false;
        try {
            const url=new URL(value);
            if(url.protocol!=='https:'||url.username||url.password||url.port) return false;
            const host=url.hostname.toLowerCase(),path=url.pathname;
            if(service==='google_meet') return host==='meet.google.com'&&/^\/[a-z]{3}-[a-z]{4}-[a-z]{3}\/?$/i.test(path);
            if(service==='zoom') return (host==='zoom.us'||host.endsWith('.zoom.us'))&&/^\/(?:j\/[0-9]+|my\/[A-Za-z0-9._-]+)\/?$/.test(path);
            return service==='telegram'&&host==='t.me'&&/^\/(?:[A-Za-z0-9_]{5,32}|\+[A-Za-z0-9_-]+|joinchat\/[A-Za-z0-9_-]+)\/?$/.test(path);
        } catch {return false;}
    }
    form.addEventListener('input',event=>{
        event.target.removeAttribute('aria-invalid');
        const key=event.target.name==='subjects[]'?'subjects':event.target.name;
        const error=form.querySelector('[data-error="'+key+'"]');
        if(error) error.textContent='';
    });
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        clearErrors();
        const errors={};
        for (const field of form.querySelectorAll('input,textarea')) {
            if (!field.checkValidity()) errors[field.name]=field.validationMessage;
        }
        for(const [key,label] of Object.entries({google_meet:'Google Meet',zoom:'Zoom',telegram:'Telegram'})) {
            const field=form.elements.namedItem(key);
            field.value=field.value.trim();
            if(!validLink(key,field.value)) errors[key]='Укажите ссылку '+label+' в формате HTTPS из примера или оставьте поле пустым.';
        }
        if (!form.querySelector('[name="subjects[]"]:checked')) errors.subjects='Выберите хотя бы один предмет.';
        if(Object.keys(errors).length) {showErrors(errors);return;}
        button.disabled=true;
        status.textContent='Сохраняем анкету…';
        try {
            const endpoint=new URL(form.getAttribute('action'),window.location.href);
            endpoint.protocol=window.location.protocol;
            endpoint.host=window.location.host;
            const response=await fetch(endpoint.href,{method:'POST',body:new FormData(form),credentials:'same-origin',headers:{Accept:'application/json'}});
            const body=await response.text();
            let result;
            try {result=JSON.parse(body);} catch {
                status.textContent=response.status===403
                    ? 'Сессия или защита формы устарела. Обновите страницу перед повторным сохранением.'
                    : 'Сервер вернул неожиданный ответ (HTTP '+response.status+'). Данные остались в форме.';
                return;
            }
            if(typeof result!=='object'||result===null||typeof result.success!=='boolean') {
                status.textContent='Некорректный ответ обработчика анкеты (HTTP '+response.status+'). Данные остались в форме.';
                return;
            }
            if (!result.success) {
                status.textContent=result.data.message||'Исправьте отмеченные поля.';
                showErrors(result.data.errors||{});
                return;
            }
            status.textContent=result.data.message;
            const state=form.previousElementSibling;
            if(state) state.textContent='Статус: На модерации';
        } catch {
            status.textContent='Не удалось сохранить анкету. Проверьте соединение и повторите попытку. Данные остались в форме.';
        } finally {button.disabled=false;}
    });
})();
</script>
HTML;
    }

    public static function catalog(): string {
        $subject=isset($_GET['subject'])&&is_scalar($_GET['subject'])?absint($_GET['subject']):0;
        $max=isset($_GET['max_price'])&&is_string($_GET['max_price'])?sanitize_text_field($_GET['max_price']):'';
        $page=isset($_GET['tcs_page'])&&is_scalar($_GET['tcs_page'])?max(1,absint($_GET['tcs_page'])):1;
        $args=['post_type'=>'tutor_profile','post_status'=>'publish','posts_per_page'=>20,'paged'=>$page,'orderby'=>'title','order'=>'ASC'];
        if($subject)$args['tax_query']=[['taxonomy'=>'tutor_subject','field'=>'term_id','terms'=>$subject]];
        if(preg_match('/^\d{1,5}(\.\d{1,2})?$/D',$max))$args['meta_query']=[['key'=>'_tcs_rate','value'=>$max,'compare'=>'<=','type'=>'DECIMAL(12,2)']];
        $terms=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false]);if(is_wp_error($terms))$terms=[];
        $out='<form method="get" action="'.esc_url(home_url('/tutors/')).'"><label>Предмет <select name="subject"><option value="0">Все</option>';
        foreach($terms as $term)$out.='<option value="'.esc_attr((string)$term->term_id).'" '.selected($subject,$term->term_id,false).'>'.esc_html($term->name).'</option>';
        $out.='</select></label> <label>Цена до <input name="max_price" type="number" min="0" step="0.01" value="'.esc_attr($max).'"></label> <button>Найти</button></form>';
        $q=new \WP_Query($args);
        if(!$q->posts)$out.='<p>Нет подходящих репетиторов.</p>';
        $ratings=Ratings::summaries(array_map(static fn($post)=>(int)$post->post_author,$q->posts));
        foreach($q->posts as $post) {
            $rate=get_post_meta($post->ID,'_tcs_rate',true);
            $out.='<article><h2><a href="'.esc_url(get_permalink($post)).'">'.esc_html($post->post_title).'</a></h2><p>'.esc_html($rate).' BYN / час</p>'.Ratings::summary($ratings[(int)$post->post_author]??null).'<p>'.esc_html(wp_trim_words($post->post_content,30)).'</p></article>';
        }
        if($q->max_num_pages>1)$out.=(string)paginate_links(['base'=>add_query_arg('tcs_page','%#%'),'format'=>'','current'=>$page,'total'=>$q->max_num_pages]);
        return $out;
    }
}

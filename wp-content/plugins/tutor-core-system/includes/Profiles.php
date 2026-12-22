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
        register_taxonomy('tutor_subject','tutor_profile',['labels'=>['name'=>'Языки'],'public'=>true,'show_in_rest'=>false,'show_admin_column'=>true,'hierarchical'=>true,'rewrite'=>false]);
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
        add_action('init',[LanguageProfiles::class,'seed'],30);
        add_action('init',[LanguageProfiles::class,'adaptLegacy'],60);
    }

    public static function profileId(int $user): int {
        $ids=get_posts(['post_type'=>'tutor_profile','post_status'=>['draft','pending','publish','private'],'author'=>$user,'fields'=>'ids','numberposts'=>1,'orderby'=>'ID','order'=>'ASC','cache_results'=>false]);
        return (int)($ids[0] ?? 0);
    }

    public static function values(int $user,bool $withDraft=true): array {
        $id=self::profileId($user);$post=$id?get_post($id):null;
        $subjects=LanguageProfiles::subjectIds($id);
        $links=get_user_meta($user,'_tcs_meetings',true);
        if (!is_array($links)) {
            $links=[];$legacy=(string)get_user_meta($user,'_tcs_meeting',true);
            foreach (['google_meet','zoom','telegram'] as $key) if ($legacy!=='' && self::validMeeting($key,$legacy)) $links[$key]=$legacy;
        }
        $data=['title'=>$post?->post_title??get_userdata($user)->display_name,'description'=>$post?->post_content??'','about'=>$id?(string)get_post_meta($id,'_tcs_about',true):'',
            'rate'=>$id?self::rate($id):'','education'=>$id?(string)get_post_meta($id,'_tcs_education',true):'',
            'experience'=>$id?(string)get_post_meta($id,'_tcs_experience',true):'','photo_id'=>$id?(int)get_post_thumbnail_id($id):0,'subjects'=>array_map('intval',$subjects),'links'=>$links];
        $data=array_merge($data,LanguageProfiles::values($id,$subjects));
        $draft=get_user_meta($user,'_tcs_profile_draft',true);
        if ($withDraft && is_array($draft) && isset($draft['values'])) {
            $data=array_replace($data,$draft['values']);
            return LanguageProfiles::withSettings($data,$data['subjects'],$draft['values']['language_settings']??null);
        }
        return $data;
    }
    public static function revision(int $user): string {
        $id=self::profileId($user);$post=$id?get_post($id):null;
        $draft=get_user_meta($user,'_tcs_profile_draft',true);
        return hash('sha256',wp_json_encode([self::values($user,false),$post?->post_status,$post?->post_modified_gmt,$id?get_post_meta($id,'_tcs_profile_revision',true):'',is_array($draft)?($draft['version']??''):'']));
    }
    public static function state(int $user): string {
        $id=self::profileId($user);$post=$id?get_post($id):null;
        $hasDraft=is_array(get_user_meta($user,'_tcs_profile_draft',true));
        if ($post?->post_status==='publish') return $hasDraft?'Опубликована · есть черновик изменений':'Опубликована';
        if ($post?->post_status==='pending') return $hasDraft?'На модерации · есть новые правки':'На модерации';
        if ($id && get_post_meta($id,'_tcs_moderation_reason',true)) return 'Нужны исправления';
        return $hasDraft || $post?'Черновик':'Анкета не создана';
    }
    public static function photoHtml(int $profile,string $class='tcs-profile-thumbnail'): string {
        $photo=(int)get_post_thumbnail_id($profile);
        return $photo?wp_get_attachment_image($photo,'medium',false,['class'=>$class,'alt'=>'Фотография преподавателя '.get_post_field('post_title',$profile),'loading'=>'lazy']):TutorPhotos::demoHtml($profile,$class);
    }
    public static function editForm(): string {
        $user=get_current_user_id();$id=self::profileId($user);$post=$id?get_post($id):null;$data=self::values($user);
        $terms=LanguageProfiles::terms();
        $url=$data['photo_id']?wp_get_attachment_image_url($data['photo_id'],'medium'):'';
        $out='<section class="tcs-editor-heading"><div><p class="tcs-kicker">Профиль преподавателя</p><h2>Моя анкета</h2><p>Расскажите о себе, своём опыте и подходе к занятиям.</p></div><span class="tcs-status" data-profile-state>'.esc_html(self::state($user)).'</span></section>';
        if ($id && get_post_meta($id,'_tcs_moderation_reason',true)) $out.='<p class="tcs-notice" data-moderation-reason role="status">Причина отклонения: '.esc_html(get_post_meta($id,'_tcs_moderation_reason',true)).'</p>';
        $out.='<form id="tcs-profile-form" class="tcs-profile-editor" enctype="multipart/form-data" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-post.php'))).'" data-upload-url="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'" novalidate>'
            .'<input type="hidden" name="action" value="tcs_profile">'.wp_nonce_field('tcs_profile_byn','_wpnonce',true,false)
            .'<input type="hidden" name="revision" value="'.esc_attr(self::revision($user)).'"><input type="hidden" name="photo_nonce" value="'.esc_attr(wp_create_nonce('tcs_profile_photo')).'">'
            .'<input type="hidden" name="photo_id" value="'.(int)$data['photo_id'].'">';
        $out.='<section class="tcs-editor-card" data-field="photo_id"><h3>Фотография</h3><div class="tcs-photo-controls"><div class="tcs-photo-frame"><img data-photo-preview src="'.esc_url($url?:'').'" alt="Ваша фотография" '.(!$url?'hidden':'').'><span data-photo-placeholder '.($url?'hidden':'').' aria-hidden="true">Фото</span></div><div><p>JPG, PNG или WebP до 2 МБ.<br>От 200×200 до 3000×3000 пикселей. Мы подготовим квадратный аватар.</p><label class="tcs-file-button" for="tcs-photo-file">Загрузить или заменить фото</label><input id="tcs-photo-file" class="tcs-photo-input" type="file" accept="image/jpeg,image/png,image/webp"><button type="button" class="tcs-link-button" data-remove-photo '.(!$data['photo_id']?'hidden':'').'>Убрать фотографию</button><p class="tcs-field-error" data-error="photo_id" role="alert"></p></div></div><small>Фото необязательно. Изменения публичной анкеты применяются после отправки и модерации.</small></section>';
        $out.='<section class="tcs-editor-card"><h3>О вас</h3>'
            .self::field('title','Имя для анкеты','<input id="tcs-title" name="title" maxlength="100" required autocomplete="name" value="'.esc_attr($data['title']).'">')
            .self::field('about','О себе','<textarea id="tcs-about" name="about" rows="5" maxlength="1500" aria-describedby="tcs-about-help">'.esc_textarea($data['about']).'</textarea><small id="tcs-about-help">Расскажите о себе, своём опыте и подходе к обучению — первые строчки увидят ученики в каталоге.</small><small data-count-for="about"></small>')
            .self::field('description','Формат занятий','<textarea id="tcs-description" name="description" rows="6" maxlength="5000" required aria-describedby="tcs-description-help">'.esc_textarea($data['description']).'</textarea><small id="tcs-description-help">Опишите формат встреч, используемые материалы и как проходят уроки.</small><small data-count-for="description"></small>')
            .self::field('education','Образование (необязательно)','<textarea id="tcs-education" name="education" rows="2" maxlength="1500" placeholder="Вуз, специальность, год окончания">'.esc_textarea($data['education']).'</textarea>')
            .self::field('experience','Опыт преподавания, полных лет (необязательно)','<input id="tcs-experience" name="experience" type="number" min="0" max="80" step="1" inputmode="numeric" value="'.esc_attr($data['experience']).'">').'</section>';
        $basics='<fieldset data-field="subjects"><legend>Какие языки вы преподаёте?</legend><div class="tcs-subject-options">';
        foreach($terms as $term) $basics.='<label><input type="checkbox" name="subjects[]" value="'.(int)$term->term_id.'" '.checked(in_array((int)$term->term_id,$data['subjects'],true),true,false).'><span>'.esc_html($term->name).'</span></label>';
        $basics.='</div><p class="tcs-help">Для каждого выбранного языка отметьте уровни, которые вы преподаёте, и носительство.</p><p class="tcs-field-error" data-error="subjects" role="alert"></p></fieldset>';
        $rateField=self::field('rate','Стоимость часа, BYN','<input id="tcs-rate" name="rate" type="number" min="0.01" max="30000" step="0.01" required value="'.esc_attr($data['rate']).'"><small>Ставка за 60 минут. Сохранённые записи и купленные пакеты сохраняют цену. Устанавливая ставку, вы принимаете скидки на пакеты: 1/5/10/15 уроков — 0/5/10/15%.</small>');
        $out.=LanguageProfiles::editor($data,$basics,$rateField);
        $out.='<section class="tcs-editor-card"><h3>Ссылки на встречи</h3><p class="tcs-help">Необязательные и приватные. Их видят ваши записанные ученики; в публичную анкету ссылки не попадают.</p>';
        foreach (['google_meet'=>['Google Meet','https://meet.google.com/abc-defg-hij'],'zoom'=>['Zoom','https://zoom.us/j/123456789'],'telegram'=>['Telegram','@username или https://t.me/username']] as $key=>[$label,$example]) {
            $out.=self::field($key,$label,'<input id="tcs-'.$key.'" type="'.($key==='telegram'?'text':'url').'" name="'.$key.'" maxlength="2048" value="'.esc_attr((string)($data['links'][$key]??'')).'" placeholder="'.esc_attr($example).'">');
        }
        $out.='</section><div class="tcs-editor-actions"><span data-unsaved role="status"></span><div><button type="button" class="tcs-secondary" data-preview-profile>Предпросмотр</button><button type="submit" name="intent" value="draft" class="tcs-secondary">Сохранить черновик</button><button type="submit" name="intent" value="submit">Отправить на модерацию</button>'.($post?->post_status==='publish'?'<button type="submit" name="intent" value="hide" class="tcs-secondary">Скрыть анкету</button>':'').'</div><p data-profile-status role="status" aria-live="polite"></p><small>Черновик не меняет опубликованную анкету. После отправки обновлённая анкета временно скрыта до одобрения.</small></div></form>';
        if ($post?->post_status==='publish') $out.='<p><a data-public-profile href="'.esc_url(get_permalink($post)).'" target="_blank" rel="noopener noreferrer">Открыть опубликованную анкету ↗</a></p>';
        $out.='<dialog class="tcs-profile-dialog" id="tcs-profile-preview" aria-labelledby="tcs-preview-title"><button type="button" class="tcs-secondary tcs-dialog-close" data-close-preview>Закрыть</button><p class="tcs-kicker">Предпросмотр · виден только вам</p><div data-preview-body></div><p class="tcs-help">Приватные ссылки не отображаются в публичной анкете.</p></dialog>';
        return $out.'<script>'.file_get_contents(dirname(__DIR__).'/assets/tutor-profile.js').'</script>';
    }
    private static function field(string $key,string $label,string $control): string {
        return '<div class="tcs-field" data-field="'.$key.'"><label for="tcs-'.$key.'">'.esc_html($label).'</label>'.$control.'<p class="tcs-field-error" data-error="'.$key.'" role="alert"></p></div>';
    }

    public static function validatePayload(array $raw,bool $submit,int $user): array {
        $data=['title'=>sanitize_text_field((string)($raw['title']??'')),'description'=>sanitize_textarea_field((string)($raw['description']??'')),'about'=>sanitize_textarea_field((string)($raw['about']??'')),
            'education'=>sanitize_textarea_field((string)($raw['education']??'')),'experience'=>trim((string)($raw['experience']??'')),
            'rate'=>str_replace(',','.',trim((string)($raw['rate']??''))),'photo_id'=>absint($raw['photo_id']??0),'subjects'=>[],'links'=>[]];
        $errors=[];
        foreach (['title'=>100,'about'=>1500,'description'=>5000,'education'=>1500] as $key=>$max) if (preg_match_all('/./us',$data[$key])>$max) $errors[$key]='Слишком длинное значение. Допустимо символов: '.$max.'.';
        if ($submit && $data['title']==='') $errors['title']='Укажите имя для анкеты.';
        if ($submit && $data['description']==='') $errors['description']='Расскажите, как проходят ваши занятия.';
        if ($data['experience']!=='' && (!preg_match('/^\d{1,2}$/D',$data['experience']) || (int)$data['experience']>80)) $errors['experience']='Укажите целое число от 0 до 80 или оставьте поле пустым.';
        if ($data['rate']!=='' && (!preg_match('/^\d{1,5}(\.\d{1,2})?$/D',$data['rate']) || (float)$data['rate']<0.01 || (float)$data['rate']>30000)) $errors['rate']='Стоимость часа: от 0,01 до 30000 BYN.';
        if ($submit && $data['rate']==='') $errors['rate']='Укажите стоимость часа.';
        if ($data['rate']!=='' && !isset($errors['rate'])) $data['rate']=Wallet::money(Wallet::cents($data['rate']));
        $subjects=$raw['subjects']??[];
        if (!is_array($subjects) || count($subjects)>30) $errors['subjects']='Выберите языки из списка.';
        else {
            $data['subjects']=array_values(array_unique(array_filter(array_map(static fn($v)=>is_scalar($v)?absint($v):0,$subjects))));
            $allowed=array_map(static fn($t)=>(int)$t->term_id,LanguageProfiles::terms());
            foreach($data['subjects'] as $term) if(!in_array($term,$allowed,true)) $errors['subjects']='Выберите язык из списка.';
        }
        if ($submit && !$data['subjects']) $errors['subjects']='Выберите хотя бы один язык.';
        foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
            $value=trim((string)($raw[$key]??''));
            // Convert an explicit Telegram handle before validation and storage.
            if ($key==='telegram' && preg_match('/^@([A-Za-z0-9_]{5,32})$/D',$value,$handle)) $value='https://t.me/'.strtolower($handle[1]);
            $data['links'][$key]=$value;
            if (strlen($value)>2048 || ($submit && !self::validMeeting($key,$value))) $errors[$key]=$key==='telegram'?'Укажите корректный @username или ссылку https://t.me/… либо оставьте поле пустым.':'Укажите корректную ссылку '.$label.' или оставьте поле пустым.';
        }
        if (!TutorPhotos::owns($data['photo_id'],$user,self::profileId($user))) $errors['photo_id']='Фотография недоступна. Загрузите своё изображение или уберите фото.';
        $language=LanguageProfiles::validate($raw,$submit,$data['subjects']);
        return ['values'=>array_merge($data,$language['values']),'errors'=>array_merge($errors,$language['errors'])];
    }

    public static function save(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте форму анкеты.'],405);
        if (!Auth::role(get_current_user_id(),'tutor') || !check_ajax_referer('tcs_profile_byn','_wpnonce',false)) wp_send_json_error(['message'=>'Нет доступа. Войдите репетитором и обновите страницу.'],403);
        $user=get_current_user_id();$intent=Auth::value('intent')?:'submit';
        if (!in_array($intent,['draft','submit','hide'],true)) wp_send_json_error(['message'=>'Неизвестное действие.'],422);
        $raw=[];foreach(['title','about','description','education','experience','rate','photo_id','google_meet','zoom','telegram','native','certificates','certificate_url','video'] as $key) $raw[$key]=Auth::value($key);
        $raw['subjects']=isset($_POST['subjects'])?wp_unslash($_POST['subjects']):[];
        foreach (['levels','goals'] as $key) $raw[$key]=isset($_POST[$key])?wp_unslash($_POST[$key]):[];
        if (isset($_POST['language_settings_present'])) $raw['language_settings']=isset($_POST['language_settings'])?wp_unslash($_POST['language_settings']):[];
        if ($raw['native']==='') $raw['native']='0';
        $result=$intent==='hide'?['values'=>self::values($user,false),'errors'=>[]]:self::validatePayload($raw,$intent==='submit',$user);
        if ($result['errors']) wp_send_json_error(['errors'=>$result['errors'],'message'=>'Исправьте отмеченные поля.'],422);
        $data=$result['values'];global $wpdb;$lock='tcs_profile_'.md5($wpdb->prefix.'|'.$user);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) wp_send_json_error(['message'=>'Анкета сейчас изменяется. Повторите попытку.'],409);
        $id=self::profileId($user);$nickLock=null;
        try {
            clean_user_cache($user);if ($id) clean_post_cache($id);
            if (!hash_equals(self::revision($user),Auth::value('revision'))) throw new \RuntimeException('Анкета изменилась в другой вкладке или после модерации. Обновите страницу перед сохранением.');
            if (!TutorPhotos::owns($data['photo_id'],$user,$id)) throw new \RuntimeException('Фотография больше недоступна.');
            if ($intent==='submit') {
                $nick=LanguageProfiles::nickname((string)($data['links']['telegram']??''));
                if ($nick!=='') {
                    $nickLock='mv_nickname_'.md5($wpdb->prefix.'|'.$nick);
                    if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$nickLock))!==1) { $nickLock=null;throw new \RuntimeException('Ник сейчас сохраняется. Повторите попытку.'); }
                    LanguageProfiles::assertNickname($nick,$user);
                }
            }
            Database::transaction(static function() use ($user,$intent,$data,&$id) {
                if ($intent==='hide') {
                    if (!$id) throw new \RuntimeException('Анкета не найдена.');
                    $result=wp_update_post(['ID'=>$id,'post_status'=>'draft'],true);
                    if (is_wp_error($result)) throw new \RuntimeException('Не удалось скрыть анкету.');
                    return;
                }
                if ($intent==='draft') {
                    $draft=['values'=>$data,'version'=>wp_generate_uuid4(),'updated_at'=>Database::now()];
                    update_user_meta($user,'_tcs_profile_draft',wp_slash($draft));
                    if (get_user_meta($user,'_tcs_profile_draft',true)!==$draft) throw new \RuntimeException('Не удалось сохранить черновик.');
                    return;
                }
                $post=['post_type'=>'tutor_profile','post_author'=>$user,'post_title'=>$data['title'],'post_content'=>$data['description'],'post_status'=>'pending'];
                if ($id) $post['ID']=$id;
                $id=wp_insert_post(wp_slash($post),true);
                if (is_wp_error($id)) {$id=0;throw new \RuntimeException('Не удалось сохранить анкету.');}
                foreach (['_mv_rate_cents'=>Wallet::cents($data['rate']),'_tcs_about'=>$data['about'],'_tcs_education'=>$data['education'],'_tcs_experience'=>$data['experience']] as $key=>$value) {
                    update_post_meta($id,$key,wp_slash($value));
                    if ((string)get_post_meta($id,$key,true)!==(string)$value) throw new \RuntimeException('Не удалось сохранить данные анкеты.');
                }
                foreach (LanguageProfiles::FIELDS as $key) {
                    update_post_meta($id,'_mv_'.$key,wp_slash($data[$key]));
                    if (get_post_meta($id,'_mv_'.$key,true)!==$data[$key]) throw new \RuntimeException('Не удалось сохранить языковую анкету.');
                }
                update_post_meta($id,'_mv_language_settings',wp_slash($data['language_settings']));
                if (get_post_meta($id,'_mv_language_settings',true)!==$data['language_settings']) throw new \RuntimeException('Не удалось сохранить уровни языков.');
                update_post_meta($id,'_mv_adapted','1');
                if (is_wp_error(wp_set_object_terms($id,$data['subjects'],'tutor_subject'))) throw new \RuntimeException('Не удалось сохранить языки.');
                if ($data['photo_id']) set_post_thumbnail($id,$data['photo_id']); else delete_post_thumbnail($id);
                if ((int)get_post_thumbnail_id($id)!==$data['photo_id']) throw new \RuntimeException('Не удалось сохранить фотографию.');
                update_user_meta($user,'_tcs_meetings',wp_slash($data['links']));
                if (get_user_meta($user,'_tcs_meetings',true)!==$data['links']) throw new \RuntimeException('Не удалось сохранить ссылки на встречи.');
                update_post_meta($id,'_tcs_profile_revision',wp_generate_uuid4());
                update_post_meta($id,'_tcs_moderation_reason','');
                delete_user_meta($user,'_tcs_profile_draft');
                delete_user_meta($user,'_tcs_meeting');
            });
        } catch (\Throwable $e) {
            $failed=true;$message=$e instanceof \RuntimeException && $e->getMessage()!=='Database operation failed'?$e->getMessage():'Не удалось сохранить анкету. Повторите попытку.';
            clean_user_cache($user);if ($id) {clean_post_cache($id);clean_object_term_cache($id,'tutor_profile');}
        } finally {if ($nickLock!==null) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$nickLock));$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        if (!empty($failed)) wp_send_json_error(['message'=>$message],409);
        wp_send_json_success(['message'=>$intent==='hide'?'Анкета скрыта. Занятия и средства сохранены.':($intent==='draft'?'Черновик сохранён. Публичная анкета не изменилась.':'Анкета отправлена на модерацию. После одобрения она появится в каталоге.'),'revision'=>self::revision($user),'state_label'=>self::state($user)]);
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

    public static function rate(int $profile): string {
        $value=get_post_meta($profile,'_mv_rate_cents',true);
        return $value===''?'':Wallet::money((int)$value);
    }

    /** Shared read-only card for the homepage and public tutor catalogue. */
    public static function publicCard(\WP_Post $post,?array $rating=null,string $heading='h2'): string {
        $id=(int)$post->ID;
        $heading=$heading==='h3'?'h3':'h2';
        $url=esc_url(get_permalink($post));
        $name=esc_html($post->post_title);
        $data=LanguageProfiles::values($id);
        $languages=array_intersect(LanguageProfiles::LANGUAGES,LanguageProfiles::names($data));
        $photo=self::photoHtml($id,'tm-avatar-photo');
        $initial=preg_match('/[\p{L}\p{N}]/u',$post->post_title,$match)?$match[0]:'T';
        $out='<article class="tutor-card mv-tutor-card"><div class="tutor-card-top"><div class="tutor-avatar" aria-hidden="true">'.($photo?:esc_html($initial)).'</div><div class="mv-card-identity"><'.$heading.' class="mv-card-name"><a href="'.$url.'">'.$name.'</a></'.$heading.'>';
        if ($languages) $out.='<div class="mv-card-languages">'.esc_html(implode(' · ',$languages)).'</div>';
        if (!empty($rating['votes'])) {
            $out.='<div class="tutor-rating"><span class="star" aria-hidden="true">★</span> <strong>'.esc_html(number_format((float)$rating['average'],1,',','')).'</strong><span class="mv-card-votes"> из 5 · Оценок: '.(int)$rating['votes'].'</span></div>';
        } else $out.='<div class="tutor-rating">Пока без оценок</div>';
        $out.='</div></div><div class="mv-card-details">';
        $out.=LanguageProfiles::settingsHtml($data,true);
        $goals=array_intersect_key(LanguageProfiles::GOALS,array_flip($data['goals']));
        if ($goals) {
            $out.='<div class="mv-card-tags" aria-label="Цели обучения">';
            foreach ($goals as $goal) $out.='<span class="mv-chip mv-card-goal">'.esc_html($goal).'</span>';
            $out.='</div>';
        }
        $out.='</div>';
        $about=trim(wp_strip_all_tags((string)get_post_meta($post->ID,'_tcs_about',true)));
        // Legacy profiles retain their existing catalogue excerpt until a bio is supplied.
        $description=$about!==''?$about:trim(wp_strip_all_tags($post->post_content));
        if ($description!=='') $out.='<p class="mv-card-description">'.esc_html(wp_trim_words($description,22)).'</p>';
        $rate=self::rate($id);
        $price=$rate===''?'':(str_ends_with($rate,'.00')?substr($rate,0,-3):$rate);
        $out.='<div class="mv-card-footer">';
        if ($price!=='') $out.='<div class="tutor-price"><span aria-label="'.esc_attr($price.' BYN').'">'.esc_html($price).' Br</span> <small>/ час</small></div>';
        else $out.='<div class="tutor-price"><small>Цена не указана</small></div>';
        return $out.'<a class="button mv-profile-link" href="'.$url.'" aria-label="'.esc_attr('Посмотреть анкету: '.$post->post_title).'">Посмотреть анкету <span aria-hidden="true">→</span></a>'.'</div></article>';
    }

    public static function catalog(): string {
        $filters=LanguageProfiles::filters();
        $page=isset($_GET['tcs_page'])&&is_scalar($_GET['tcs_page'])?max(1,min(100000,absint($_GET['tcs_page']))):1;
        $q=new \WP_Query(LanguageProfiles::query($filters,$page));
        $out=LanguageProfiles::filterForm($filters).'<div class="mv-catalog-summary"><p>Преподавателей найдено: <strong>'.(int)$q->found_posts.'</strong></p></div>';
        if (!$q->posts) return $out.'<div class="mv-empty"><h2>Пока нет подходящих преподавателей</h2><p>Попробуйте другой язык или уберите часть фильтров.</p><a href="'.esc_url(home_url('/tutors/')).'">Сбросить фильтры</a></div>';
        $ratings=Ratings::summaries(array_map(static fn($post)=>(int)$post->post_author,$q->posts));
        foreach ($q->posts as $post) $out.=self::publicCard($post,$ratings[(int)$post->post_author]??null);
        if ($q->max_num_pages>1) $out.='<nav class="mv-pagination" aria-label="Страницы каталога">'.(string)paginate_links(['base'=>str_replace('999999999','%#%',add_query_arg(array_merge($filters,['tcs_page'=>999999999]),home_url('/tutors/'))),'format'=>'','current'=>$page,'total'=>$q->max_num_pages]).'</nav>';
        return $out;
    }
}

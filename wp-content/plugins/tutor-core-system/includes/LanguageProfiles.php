<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class LanguageProfiles {
    public const LEGACY_MIGRATION_OPTION = 'marlevox_legacy_profiles_version';
    public const LANGUAGES=['Английский язык','Немецкий язык','Французский язык','Испанский язык','Итальянский язык','Китайский язык','Японский язык','Корейский язык','Русский язык','Белорусский язык'];
    public const LEVELS=['A1','A2','B1','B2','C1','C2'];
    public const GOALS=['conversation'=>'Разговорная практика','travel'=>'Путешествия','work'=>'Работа и бизнес','exams'=>'Подготовка к экзаменам','relocation'=>'Переезд','school'=>'Учёба'];
    public const FIELDS=['levels','goals','native','certificates','certificate_url','video'];

    public static function seed(): void {
        if (get_option('marlevox_languages_version')==='1') return;
        foreach (self::LANGUAGES as $name) {
            if (!term_exists($name,'tutor_subject') && is_wp_error(wp_insert_term($name,'tutor_subject'))) return;
        }
        update_option('marlevox_languages_version','1',false);
    }
    public static function terms(): array {
        $terms=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false,'orderby'=>'name']);
        return is_wp_error($terms)?[]:array_values(array_filter($terms,static fn($term)=>in_array($term->name,self::LANGUAGES,true)));
    }
    public static function subjectIds(int $profile): array {
        $terms = $profile ? get_the_terms($profile, 'tutor_subject') : false;
        return is_array($terms) ? array_map('intval', array_column($terms, 'term_id')) : [];
    }

    public static function values(int $profile, ?array $subjects = null): array {
        $data=[];
        foreach (self::FIELDS as $key) $data[$key]=$profile?get_post_meta($profile,'_mv_'.$key,true):'';
        foreach (['levels','goals'] as $key) $data[$key]=is_array($data[$key])?$data[$key]:[];
        $data['native']=$data['native']==='1'?'1':'0';
        $subjects ??= self::subjectIds($profile);
        return self::withSettings($data,$subjects,$profile?get_post_meta($profile,'_mv_language_settings',true):null);
    }
    /** Legacy common levels are used only until a profile saves explicit language settings. */
    public static function withSettings(array $data,array $subjects,mixed $stored=null): array {
        $legacy=!is_array($stored);$settings=[];
        foreach (self::terms() as $term) {
            $id=(int)$term->term_id;if(!in_array($id,$subjects,true))continue;
            $entry=$legacy?['levels'=>$data['levels']??[],'native'=>count($subjects)===1?($data['native']??'0'):'0']:($stored[$id]??[]);
            if(!is_array($entry))$entry=[];
            $levels=is_array($entry['levels']??null)?$entry['levels']:[];
            $settings[$id]=['levels'=>array_values(array_intersect(self::LEVELS,array_filter($levels,'is_string'))),'native'=>($entry['native']??'0')==='1'?'1':'0'];
        }
        $data['legacy_native']=$legacy && ($data['native']??'0')==='1' && count($subjects)>1;
        $data['language_settings']=$settings;
        $data['levels']=array_values(array_filter(self::LEVELS,static fn($level)=>(bool)array_filter($settings,static fn($entry)=>in_array($level,$entry['levels'],true))));
        $data['native']=array_filter($settings,static fn($entry)=>$entry['native']==='1')?'1':'0';
        return $data;
    }
    public static function validate(array $raw,bool $submit,array $subjects=[]): array {
        $data=[];$errors=[];
        $perLanguage=array_key_exists('language_settings',$raw);
        foreach (($perLanguage?['goals'=>array_keys(self::GOALS)]:['levels'=>self::LEVELS,'goals'=>array_keys(self::GOALS)]) as $key=>$allowed) {
            $value=$raw[$key]??[];
            if (!is_array($value) || count($value)>count($allowed) || count(array_filter($value,'is_string'))!==count($value) || array_diff($value,$allowed)) {
                $errors[$key]='Выберите значения из списка.';$value=[];
            }
            $data[$key]=array_values(array_unique(array_filter($value,static fn($v)=>is_string($v)&&in_array($v,$allowed,true))));
            if ($submit && !$data[$key]) $errors[$key]=$key==='levels'?'Выберите хотя бы один уровень.':'Выберите хотя бы одну цель обучения.';
        }
        if ($perLanguage) {
            $settings=$raw['language_settings'];
            if (!is_array($settings) || count($settings)>count(self::LANGUAGES)) {$errors['language_settings']='Выберите уровни для каждого выбранного языка.';$settings=[];}
            $normalized=[];
            foreach ($settings as $id=>$entry) {
                if (!ctype_digit((string)$id) || !in_array((int)$id,$subjects,true) || !is_array($entry)) {$errors['language_settings']='Параметры можно задавать только для выбранных языков.';continue;}
                $levels=$entry['levels']??[];$native=$entry['native']??'0';$key='language_settings.'.(int)$id;
                if (!is_array($levels) || count($levels)>6 || count(array_filter($levels,'is_string'))!==count($levels) || array_diff($levels,self::LEVELS)) {$errors[$key]='Выберите уровни A1–C2 из списка.';$levels=[];}
                if (!is_string($native) || !in_array($native,['0','1'],true)) {$errors[$key]='Проверьте отметку носителя языка.';$native='0';}
                $normalized[(int)$id]=['levels'=>array_values(array_intersect(self::LEVELS,$levels)),'native'=>$native];
            }
            foreach ($subjects as $id) {
                $normalized[$id]??=['levels'=>[],'native'=>'0'];
                if ($submit && !$normalized[$id]['levels']) $errors['language_settings.'.$id]='Выберите хотя бы один уровень для этого языка.';
            }
            $data=self::withSettings($data,$subjects,$normalized);
        } else {
            $data['native']=is_scalar($raw['native']??'0')?(string)($raw['native']??'0'):'';
            if (!in_array($data['native'],['0','1'],true)) $errors['native']='Выберите корректное значение.';
            $data=self::withSettings($data,$subjects);
        }
        $data['certificates']=sanitize_textarea_field((string)($raw['certificates']??''));
        if (preg_match_all('/./us',$data['certificates'])>1500) $errors['certificates']='Описание сертификатов — до 1500 символов.';
        foreach (['certificate_url','video'] as $key) {
            $data[$key]=trim((string)($raw[$key]??''));
            if ($data[$key]!=='' && (!self::https($data[$key]) || ($key==='video' && self::video($data[$key])===null))) {
                $errors[$key]=$key==='video'?'Укажите ссылку на видео YouTube или TikTok.':'Укажите полную HTTPS-ссылку на сертификат.';
            }
        }
        return ['values'=>$data,'errors'=>$errors];
    }
    private static function https(string $url): bool {
        if (strlen($url)>2048 || !filter_var($url,FILTER_VALIDATE_URL)) return false;
        $p=parse_url($url);
        return ($p['scheme']??'')==='https' && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']);
    }
    public static function video(string $url): ?array {
        if (!self::https($url)) return null;
        $p=parse_url($url);$host=strtolower($p['host']??'');$path=$p['path']??'';$id='';
        if ($host==='youtu.be') $id=trim($path,'/');
        elseif (in_array($host,['youtube.com','www.youtube.com','m.youtube.com'],true)) {
            if ($path==='/watch') {parse_str($p['query']??'',$query);$id=is_string($query['v']??null)?$query['v']:'';}
            elseif (preg_match('~^/(?:shorts|embed)/([A-Za-z0-9_-]{11})/?$~D',$path,$m)) $id=$m[1];
        }
        if (preg_match('/^[A-Za-z0-9_-]{11}$/D',$id)) return ['service'=>'YouTube','embed'=>'https://www.youtube-nocookie.com/embed/'.$id,'url'=>'https://www.youtube.com/watch?v='.$id];
        if (in_array($host,['tiktok.com','www.tiktok.com'],true) && preg_match('~^/@[A-Za-z0-9._]+/video/[0-9]+/?$~D',$path)) return ['service'=>'TikTok','url'=>$url];
        if (in_array($host,['vm.tiktok.com','vt.tiktok.com'],true) && preg_match('~^/[A-Za-z0-9]+/?$~D',$path)) return ['service'=>'TikTok','url'=>$url];
        return null;
    }
    public static function editor(array $data,string $basics=''): string {
        $out='<section class="tcs-editor-card"><h3>Языки, уровни и стоимость</h3>'.$basics.'<input type="hidden" name="language_settings_present" value="1"><p class="tcs-help">Для каждого выбранного языка отметьте уровни, которые вы преподаёте, и носительство.</p><p class="tcs-field-error" data-error="language_settings" role="alert"></p>';
        if(!empty($data['legacy_native']))$out.='<p class="tcs-notice">Раньше носительство указывалось для всей анкеты. Отметьте ниже, для какого именно языка вы носитель.</p>';
        foreach(self::terms() as $term) {
            $id=(int)$term->term_id;$selected=in_array($id,$data['subjects'],true);$entry=$data['language_settings'][$id]??['levels'=>[],'native'=>'0'];
            $out.='<fieldset class="mv-language-editor" data-language-settings="'.$id.'" data-field="language_settings.'.$id.'" '.(!$selected?'hidden disabled':'').'><legend>'.esc_html($term->name).'</legend><p class="tcs-help">Уровни обучения</p><div class="mv-language-levels">';
            foreach(self::LEVELS as $level)$out.='<label><input type="checkbox" name="language_settings['.$id.'][levels][]" value="'.$level.'" '.checked(in_array($level,$entry['levels'],true),true,false).'><span>'.$level.'</span></label>';
            $out.='</div><label class="mv-native"><input type="checkbox" name="language_settings['.$id.'][native]" value="1" '.checked($entry['native'],'1',false).'> Я носитель этого языка</label><p class="tcs-field-error" data-error="language_settings.'.$id.'" role="alert"></p></fieldset>';
        }
        foreach (['goals'=>self::GOALS] as $key=>$options) {
            $out.='<fieldset data-field="'.$key.'"><legend>Цели обучения</legend><div class="tcs-subject-options">';
            foreach ($options as $value=>$label) $out.='<label><input type="checkbox" name="'.$key.'[]" value="'.esc_attr($value).'" '.checked(in_array($value,$data[$key],true),true,false).'><span>'.esc_html($label).'</span></label>';
            $out.='</div><p class="tcs-field-error" data-error="'.$key.'" role="alert"></p></fieldset>';
        }
        $out.='</section>';
        $out.='<section class="tcs-editor-card"><h3>Сертификаты и видеовизитка</h3>';
        foreach (['certificates'=>['Сертификаты и квалификация','textarea'],'certificate_url'=>['Ссылка на сертификат — необязательно','url'],'video'=>['Видео YouTube или TikTok — необязательно','url']] as $key=>[$label,$type]) {
            $out.='<div class="tcs-field" data-field="'.$key.'"><label for="tcs-'.$key.'">'.$label.'</label>';
            $out.=$type==='textarea'?'<textarea id="tcs-'.$key.'" name="'.$key.'" rows="3" maxlength="1500">'.esc_textarea($data[$key]).'</textarea>':'<input id="tcs-'.$key.'" type="url" name="'.$key.'" maxlength="2048" value="'.esc_attr($data[$key]).'">';
            $out.='<p class="tcs-field-error" data-error="'.$key.'" role="alert"></p></div>';
        }
        return $out.'<p class="tcs-help">Например: CELTA, TESOL, Goethe-Zertifikat. YouTube отображается в анкете, TikTok открывается по ссылке. Контакты для занятий остаются приватными.</p></section>';
    }
    public static function details(int $profile,bool $full=false): string {
        $d=self::values($profile);$out='<div class="mv-profile-details">';
        $out.=self::settingsHtml($d);
        if ($d['goals']) $out.='<p><strong>Помогу с целью:</strong> '.esc_html(implode(', ',array_intersect_key(self::GOALS,array_flip($d['goals'])))).'</p>';
        if ($full) {
            if ($d['certificates']!=='' || $d['certificate_url']!=='') {
                $out.='<section class="mv-certificates"><h2>Сертификаты и квалификация</h2><p>'.nl2br(esc_html($d['certificates'])).'</p>';
                if ($d['certificate_url']!=='' && self::https($d['certificate_url'])) $out.='<a href="'.esc_url($d['certificate_url']).'" target="_blank" rel="noopener noreferrer">Посмотреть сертификат ↗</a>';
                $out.='</section>';
            }
            $video=self::video((string)$d['video']);
            if ($video) {
                $out.='<section class="mv-video"><h2>Познакомимся ближе</h2>';
                if (isset($video['embed'])) $out.='<iframe src="'.esc_url($video['embed']).'" title="Видеовизитка преподавателя" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" allow="encrypted-media; picture-in-picture" allowfullscreen></iframe>';
                else $out.='<a href="'.esc_url($video['url']).'" target="_blank" rel="noopener noreferrer">Смотреть видеовизитку в TikTok ↗</a>';
                $out.='</section>';
            }
        }
        return $out.'</div>';
    }
    public static function names(array $data): array {
        return array_values(array_intersect_key(array_column(self::terms(), 'name', 'term_id'), $data['language_settings'] ?? []));
    }

    public static function settingsHtml(array $data,bool $compact=false): string {
        $out='';
        foreach(self::terms() as $term) {
            $entry=$data['language_settings'][(int)$term->term_id]??null;if(!$entry)continue;
            $out.='<div class="mv-language-summary">';
            if(!$compact || count($data['language_settings'])>1)$out.='<strong class="mv-language-name">'.esc_html($term->name).'</strong>';
            $out.='<div class="mv-card-levels"><span class="mv-card-label">Уровни</span><div class="mv-card-tags">';
            foreach($entry['levels'] as $level)$out.='<span class="mv-chip">'.esc_html($level).'</span>';
            if($entry['native']==='1')$out.='<span class="mv-chip mv-native-chip">Носитель языка</span>';
            $out.='</div></div></div>';
        }
        return $out;
    }
    public static function complete(array $data): bool {
        return !empty($data['language_settings']) && !array_filter($data['language_settings'],static fn($entry)=>!$entry['levels']);
    }
    public static function matchesLanguage(int $profile,int $language,string $level='',bool $native=false): bool {
        return self::matchesSettings(self::values($profile), $language, $level, $native);
    }

    public static function matchesSettings(array $data, int $language, string $level = '', bool $native = false): bool {
        foreach(($data['language_settings'] ?? []) as $id=>$entry) {
            if($language && $language!==(int)$id)continue;
            if($level!=='' && !in_array($level,$entry['levels'],true))continue;
            if($native && $entry['native']!=='1')continue;
            return true;
        }
        return false;
    }
    public static function demo(int $index): array {
        $specs=[
            ['Английский язык',['A1','A2','B1'],['conversation','travel'],false],
            ['Английский язык',['B1','B2','C1'],['work','exams'],false],
            ['Французский язык',['A1','A2','B1'],['travel','conversation'],true],
            ['Немецкий язык',['A1','A2','B1','B2'],['relocation','exams'],false],
            ['Испанский язык',['A1','A2','B1','B2'],['conversation','travel'],true],
            ['Китайский язык',['A1','A2','B1'],['work','travel'],false],
            ['Итальянский язык',['A1','A2','B1'],['conversation','travel'],true],
            ['Японский язык',['A1','A2','B1'],['school','travel'],false],
            ['Корейский язык',['A1','A2'],['conversation','school'],false],
            ['Английский язык',['B2','C1','C2'],['work','conversation'],true],
            ['Французский язык',['B1','B2','C1'],['exams','relocation'],false],
            ['Немецкий язык',['B1','B2','C1','C2'],['work','exams'],true],
        ];
        [$language,$levels,$goals,$native]=$specs[$index%count($specs)];
        return ['language'=>$language,'description'=>$language.' для общения и повседневных задач. Практикуем речь, расширяем словарный запас и разбираем грамматику на понятных примерах. Подбираю материалы под уровень ученика и его цель: '.implode(', ',array_intersect_key(self::GOALS,array_flip($goals))).'.',
            'education'=>'Иностранные языки, методика преподавания и разговорная практика.',
            'experience'=>(string)(3+$index%10),
            'levels'=>$levels,'goals'=>$goals,'native'=>$native?'1':'0','certificates'=>'','certificate_url'=>'','video'=>''];
    }
    public static function adaptLegacy(): void {
        if (!current_user_can('manage_options') || get_option(self::LEGACY_MIGRATION_OPTION) === '1') return;
        $posts=get_posts(['post_type'=>'tutor_profile','post_status'=>['publish','draft','pending','private'],'numberposts'=>-1,'orderby'=>'ID','order'=>'ASC']);
        global $wpdb;$complete=true;
        foreach ($posts as $index=>$post) {
            if (get_post_meta($post->ID,'_mv_adapted',true)==='1') continue;
            $data=self::demo($index);$term=term_exists($data['language'],'tutor_subject');
            if (!$term) { $complete=false;continue; }
            $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$post->post_author);
            if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1) { $complete=false;continue; }
            try {
                clean_post_cache((int)$post->ID);
                if (get_post_meta($post->ID,'_mv_adapted',true)==='1') continue;
                Database::transaction(static function() use ($post,$data,$term) {
                    $result=wp_update_post(wp_slash(['ID'=>$post->ID,'post_content'=>$data['description']]),true);
                    if (is_wp_error($result) || is_wp_error(wp_set_object_terms($post->ID,[(int)(is_array($term)?$term['term_id']:$term)],'tutor_subject'))) throw new \RuntimeException('Language migration failed');
                    foreach (['_tcs_education'=>$data['education'],'_tcs_experience'=>$data['experience']] as $key=>$value) {
                        update_post_meta($post->ID,$key,$value);
                        if (get_post_meta($post->ID,$key,true)!==$value) throw new \RuntimeException('Language migration failed');
                    }
                    foreach (self::FIELDS as $key) {
                        update_post_meta($post->ID,'_mv_'.$key,$data[$key]);
                        if (get_post_meta($post->ID,'_mv_'.$key,true)!==$data[$key]) throw new \RuntimeException('Language migration failed');
                    }
                    // An old draft would otherwise put the old subject data back in the editor.
                    delete_user_meta((int)$post->post_author,'_tcs_profile_draft');
                    update_post_meta($post->ID,'_mv_adapted','1');
                    if (get_post_meta($post->ID,'_mv_adapted',true)!=='1') throw new \RuntimeException('Language migration failed');
                });
            } catch (\Throwable $error) {
                $complete=false;
                clean_post_cache((int)$post->ID);clean_user_cache((int)$post->post_author);
                add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>MarleVox: не все анкеты обновлены. Повторите вход после проверки БД.</p></div>';});
            } finally {$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        }
        if ($complete) foreach (['Математика','Физика','Химия','Биология','Информатика','История'] as $name) {
            $term=term_exists($name,'tutor_subject');
            if ($term) {
                $deleted = wp_delete_term((int)(is_array($term)?$term['term_id']:$term), 'tutor_subject');
                if (!$deleted || is_wp_error($deleted)) $complete = false;
            }
        }
        if ($complete) update_option(self::LEGACY_MIGRATION_OPTION, '1');
    }
    public static function nickname(string $value): string {
        $value=trim($value);
        if (preg_match('/^@?([A-Za-z0-9_]{5,32})$/D',$value,$m)) return strtolower($m[1]);
        if (!self::https($value)) return '';
        $url=parse_url($value);
        if (strtolower($url['host']??'')==='t.me' && preg_match('~^/([A-Za-z0-9_]{5,32})/?$~D',$url['path']??'',$m)) return strtolower($m[1]);
        return '';
    }
    // Caller serializes submissions with the same nickname before this check.
    public static function assertNickname(string $nick,int $user): void {
        if ($nick==='') return;
        foreach (get_users(['role'=>'tcs_tutor','fields'=>'ID','number'=>-1]) as $id) {
            if ((int)$id===$user) continue;
            $links=get_user_meta((int)$id,'_tcs_meetings',true);
            if (self::nickname(is_array($links)?(string)($links['telegram']??''):'')===$nick) throw new \RuntimeException('Этот ник Telegram уже используется другим репетитором.');
        }
    }
    private static function queryValue(string $key): string {
        return isset($_GET[$key])&&is_string($_GET[$key])?trim(wp_unslash($_GET[$key])):'';
    }
    public static function filters(): array {
        $f=[];
        foreach (['subject','min_price','max_price','level','goal','native','rating'] as $key) $f[$key]=self::queryValue($key);
        if (!ctype_digit($f['subject'])) $f['subject']='0';
        foreach (['min_price','max_price'] as $key) if (!preg_match('/^\d{1,5}(?:\.\d{1,2})?$/D',$f[$key]) || (float)$f[$key]>30000) $f[$key]='';
        if (!in_array($f['level'],self::LEVELS,true)) $f['level']='';
        if (!isset(self::GOALS[$f['goal']])) $f['goal']='';
        if ($f['native']!=='1') $f['native']='';
        if (!in_array($f['rating'],['3','4','4.5','5'],true)) $f['rating']='';
        return $f;
    }
    public static function query(array $f,int $page): array {
        $ids=array_map(static fn($t)=>(int)$t->term_id,self::terms());
        $selected=(int)$f['subject'];
        $args=['post_type'=>'tutor_profile','post_status'=>'publish','posts_per_page'=>12,'paged'=>$page,'orderby'=>'title','order'=>'ASC',
            'tax_query'=>[['taxonomy'=>'tutor_subject','field'=>'term_id','terms'=>$selected? (in_array($selected,$ids,true)?[$selected]:[0]):($ids?:[0])]]];
        $meta=[];
        foreach (['min_price'=>'>=','max_price'=>'<='] as $key=>$op) if ($f[$key]!=='') $meta[]=['key'=>'_mv_rate_cents','value'=>Wallet::cents($f[$key]),'compare'=>$op,'type'=>'NUMERIC'];
        if ($f['goal']!=='') $meta[]=['key'=>'_mv_goals','value'=>'"'.$f['goal'].'"','compare'=>'LIKE'];
        if ($meta) $args['meta_query']=array_merge(['relation'=>'AND'],$meta);
        if ($f['rating']!=='') {
            global $wpdb;$b=Database::table('bookings');
            $authors=$wpdb->get_col($wpdb->prepare("SELECT tutor_id FROM $b WHERE booking_status='completed' AND tutor_rating BETWEEN 1 AND 5 GROUP BY tutor_id HAVING AVG(tutor_rating)>=%f",(float)$f['rating']));
            $args['author__in']=array_map('absint',$authors)?:[0];
        }
        if ($f['level'] !== '' || $f['native'] === '1') {
            // Fetch posts with their meta and term caches primed in bulk. An IDs-only query
            // leaves both caches cold and issues separate SQL for every candidate.
            $candidateArgs = array_replace($args, ['posts_per_page'=>-1, 'paged'=>1, 'orderby'=>'none']);
            $matchingIds = [];
            foreach (get_posts($candidateArgs) as $post) {
                if (self::matchesLanguage((int)$post->ID, $selected, $f['level'], $f['native'] === '1')) {
                    $matchingIds[] = (int)$post->ID;
                }
            }
            $args['post__in'] = $matchingIds ?: [0];
        }
        return $args;
    }
    public static function filterForm(array $f): string {
        $out='<form class="mv-catalog-filters" method="get" action="'.esc_url(home_url('/tutors/')).'"><div class="mv-filter-heading"><strong>Найдите своего преподавателя</strong><span>Язык, цель и комфортный темп</span></div>';
        $options=['subject'=>['Язык',['0'=>'Все языки']+array_column(self::terms(),'name','term_id')],
            'level'=>['Ваш уровень',[''=>'Любой уровень']+array_combine(self::LEVELS,self::LEVELS)],
            'goal'=>['Цель обучения',[''=>'Любая цель']+self::GOALS],
            'rating'=>['Рейтинг',[''=>'Любой рейтинг','3'=>'От 3','4'=>'От 4','4.5'=>'От 4,5','5'=>'5 из 5']]];
        foreach ($options as $key=>[$label,$values]) {
            $out.='<label>'.$label.'<select name="'.$key.'">';
            foreach ($values as $value=>$text) $out.='<option value="'.esc_attr((string)$value).'" '.selected($f[$key],$value,false).'>'.esc_html($text).'</option>';
            $out.='</select></label>';
        }
        foreach (['min_price'=>'Цена от, BYN','max_price'=>'Цена до, BYN'] as $key=>$label) $out.='<label>'.$label.'<input type="number" name="'.$key.'" min="0" max="30000" step="0.01" value="'.esc_attr($f[$key]).'" placeholder="Любая"></label>';
        return $out.'<label class="mv-native-filter"><input type="checkbox" name="native" value="1" '.checked($f['native'],'1',false).'> Только носители</label><div class="mv-filter-actions"><button>Показать преподавателей</button><a href="'.esc_url(home_url('/tutors/')).'">Сбросить</a></div></form>';
    }
}

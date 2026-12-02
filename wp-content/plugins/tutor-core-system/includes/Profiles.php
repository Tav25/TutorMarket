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
        foreach ((array)$type->cap as $cap) if (is_string($cap) && str_starts_with($cap,'tcs_')) $role->add_cap($cap);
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
        $link=get_user_meta($user,'_tcs_meeting',true);
        $chosen=$id?wp_get_object_terms($id,'tutor_subject',['fields'=>'ids']):[];
        if (is_wp_error($chosen)) $chosen=[];
        $terms=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false]); if(is_wp_error($terms))$terms=[];
        $out='<h2>Анкета репетитора</h2><p>Статус: '.esc_html($post?->post_status ?? 'Не создана').'</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="tcs_profile">'.wp_nonce_field('tcs_profile','_wpnonce',true,false);
        $out.='<p><label>Имя <input name="title" required maxlength="100" value="'.esc_attr($post?->post_title ?? wp_get_current_user()->display_name).'"></label></p>';
        $out.='<p><label>Описание <textarea name="description" required maxlength="5000">'.esc_textarea($post?->post_content ?? '').'</textarea></label></p>';
        $out.='<p><label>Цена за час, BYN <input name="rate" type="number" step="0.01" min="0.01" max="10000" required value="'.esc_attr($rate).'"></label></p><fieldset><legend>Предметы</legend>';
        foreach($terms as $term) $out.='<label><input type="checkbox" name="subjects[]" value="'.esc_attr((string)$term->term_id).'" '.checked(in_array($term->term_id,$chosen),true,false).'>'.esc_html($term->name).'</label><br>';
        $out.='</fieldset><p><label>Ссылка на созвон (приватная) <input type="url" name="meeting" value="'.esc_attr($link).'"></label></p><button>Сохранить и отправить на модерацию</button></form>';
        return $out;
    }

    public static function save(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_die('Метод недопустим','',['response'=>405]);
        check_admin_referer('tcs_profile');
        $user=get_current_user_id();
        if(!Auth::role($user,'tutor')||!Auth::verified($user)) wp_die('Нет доступа','',['response'=>403]);
        $title=sanitize_text_field(Auth::value('title')); $description=sanitize_textarea_field(Auth::value('description'));
        $rate=str_replace(',','.',Auth::value('rate'));
        $meeting=esc_url_raw(Auth::value('meeting'),['https']);
        $host=strtolower((string)wp_parse_url($meeting,PHP_URL_HOST));
        $validHost=$host==='meet.google.com'||$host==='zoom.us'||str_ends_with($host,'.zoom.us')||$host==='t.me';
        $raw=$_POST['subjects']??[];
        $subjects=is_array($raw)?array_values(array_unique(array_filter(array_map(static fn($v)=>is_scalar($v)?absint($v):0,$raw)))):[];
        if(!$title||!$description||strlen($title)>300||strlen($description)>20000||!preg_match('/^\d{1,5}(\.\d{1,2})?$/D',$rate)||(float)$rate<0.01||(float)$rate>10000||!$subjects||count($subjects)>30||(Auth::value('meeting')!==''&&(!$meeting||!$validHost))) wp_die('Проверьте данные анкеты','',['response'=>400,'back_link'=>true]);
        foreach($subjects as $term) if(!term_exists($term,'tutor_subject')) wp_die('Неизвестный предмет','',['response'=>400]);
        global $wpdb;
        $lock='tcs_profile_'.md5($wpdb->prefix.'|'.$user);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) wp_die('Повторите сохранение','',['response'=>409]);
        try {
            $id=self::profileId($user);
            $data=['post_type'=>'tutor_profile','post_author'=>$user,'post_title'=>$title,'post_content'=>$description,'post_status'=>'pending'];
            if($id)$data['ID']=$id;
            $id=wp_insert_post($data,true);
            if(is_wp_error($id)) throw new \RuntimeException('Profile save failed');
            update_post_meta($id,'_tcs_rate',number_format((float)$rate,2,'.',''));
            $result=wp_set_object_terms($id,$subjects,'tutor_subject');
            if(is_wp_error($result)) throw new \RuntimeException('Subject save failed');
            update_user_meta($user,'_tcs_meeting',$meeting);
        } catch (\Throwable $e) {
            wp_die('Не удалось сохранить анкету','',['response'=>500]);
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
        Auth::go('/dashboard/');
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
        foreach($q->posts as $post) {
            $rate=get_post_meta($post->ID,'_tcs_rate',true);
            $out.='<article><h2><a href="'.esc_url(get_permalink($post)).'">'.esc_html($post->post_title).'</a></h2><p>'.esc_html($rate).' BYN / час</p><p>'.esc_html(wp_trim_words($post->post_content,30)).'</p></article>';
        }
        if($q->max_num_pages>1)$out.=(string)paginate_links(['base'=>add_query_arg('tcs_page','%#%'),'format'=>'','current'=>$page,'total'=>$q->max_num_pages]);
        return $out;
    }
}

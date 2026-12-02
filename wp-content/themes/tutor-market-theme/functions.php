<?php
defined('ABSPATH') || exit;
const TM_DESIGN_VERSION='0.2.1';
require_once __DIR__.'/inc/content.php';

add_action('after_setup_theme',static function() {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5',['search-form','gallery','caption','style','script']);
});
add_action('wp_enqueue_scripts',static function() {
    wp_enqueue_style('tutormarket-design',get_stylesheet_uri(),[],TM_DESIGN_VERSION);
    wp_enqueue_script('tutormarket-design',get_theme_file_uri('/assets/site.js'),[],TM_DESIGN_VERSION,true);
    if (tm_design_is_tutor_workspace()) {
        wp_enqueue_style('tutormarket-tutor-workspace',get_theme_file_uri('/assets/tutor-workspace.css'),['tutormarket-design'],TM_DESIGN_VERSION);
    }
});
add_action('after_switch_theme','tm_design_install_content');
add_filter('do_shortcode_tag',static function($output,$tag) {
    $classes=['tcs_catalog'=>'tm-catalog','tcs_login'=>'tm-auth','tcs_register'=>'tm-auth','tcs_dashboard'=>'tm-dashboard'];
    return isset($classes[$tag])?'<div class="tm-entry '.$classes[$tag].'">'.$output.'</div>':$output;
},10,2);

function tm_design_is_tutor_workspace(): bool {
    return is_page('dashboard') && is_user_logged_in()
        && !current_user_can('manage_options') && !current_user_can('tcs_manage')
        && class_exists('\\TutorMarket\\Auth')
        && shortcode_exists('tcs_dashboard')
        && \\TutorMarket\\Auth::role(get_current_user_id(),'tutor');
}

function tm_design_cabinet_url(): string {
    if (current_user_can('tcs_manage') || current_user_can('manage_options')) return home_url('/market-admin/');
    return home_url('/dashboard/');
}
function tm_design_mark(): string {
    return '<svg viewBox="0 0 40 40" fill="none" aria-hidden="true"><rect width="40" height="40" rx="12" fill="#6545C1"/><path d="M10 12.5c4.5-1.6 7.8-.9 10 1.1 2.2-2 5.5-2.7 10-1.1v16c-4.4-1.6-7.7-1-10 1-2.3-2-5.6-2.6-10-1z" stroke="white" stroke-width="1.8" stroke-linejoin="round"/><path d="M20 14v15" stroke="white" stroke-width="1.8"/><path d="m31 6 .8 2.2L34 9l-2.2.8L31 12l-.8-2.2L28 9l2.2-.8z" fill="#F3C994"/></svg>';
}
function tm_design_hero_art(): void {
    echo file_get_contents(__DIR__.'/assets/hero-books.svg'); // Trusted theme asset only.
}
function tm_design_initial(string $name): string {
    return preg_match('/[\p{L}\p{N}]/u',$name,$matches)?$matches[0]:'T';
}
function tm_design_rating(int $tutor): string {
    if (!class_exists('\TutorMarket\Ratings')) return '';
    $ratings=\TutorMarket\Ratings::summaries([$tutor]);
    if (empty($ratings[$tutor]['votes'])) return '<div class="tutor-rating">Пока без оценок</div>';
    return '<div class="tutor-rating"><span class="star" aria-hidden="true">★</span> '.esc_html(number_format($ratings[$tutor]['average'],1,',','')).' из 5 · Оценок: '.(int)$ratings[$tutor]['votes'].'</div>';
}
function tm_design_tutor_card(\WP_Post $post): void {
    $terms=wp_get_object_terms($post->ID,'tutor_subject',['fields'=>'names']);
    $price=get_post_meta($post->ID,'_tcs_rate',true);
    ?>
    <article class="tutor-card">
        <div class="tutor-card-top">
            <div class="tutor-avatar" aria-hidden="true"><?php if (has_post_thumbnail($post->ID)) echo get_the_post_thumbnail($post->ID,'thumbnail',['alt'=>'']); else echo esc_html(tm_design_initial($post->post_title)); ?></div>
            <div><h3><a href="<?php echo esc_url(get_permalink($post)); ?>"><?php echo esc_html($post->post_title); ?></a></h3><span class="muted"><small>Онлайн-репетитор</small></span></div>
        </div>
        <div class="tutor-tags"><?php if (!is_wp_error($terms)) foreach ($terms as $term): ?><span class="chip"><?php echo esc_html($term); ?></span><?php endforeach; ?></div>
        <p><?php echo esc_html(wp_trim_words(wp_strip_all_tags($post->post_content),22)); ?></p>
        <div class="tutor-price"><?php echo esc_html($price); ?> BYN <small>/ час</small></div>
        <?php echo tm_design_rating((int)$post->post_author); ?>
        <a class="button button-secondary" href="<?php echo esc_url(get_permalink($post)); ?>">Посмотреть анкету <span aria-hidden="true">→</span></a>
    </article>
    <?php
}
function tm_design_reading_minutes(string $content): int {
    $words=preg_match_all('/[\p{L}\p{N}]+/u',wp_strip_all_tags($content));
    return max(1,(int)ceil($words/160));
}
function tm_design_cover(string $variant='lavender'): void {
    $variant=in_array($variant,['lavender','peach','mint'],true)?$variant:'lavender';
    $colors=['lavender'=>['#EDE4FC','#6545C1','#F3C994'],'peach'=>['#F9E5CC','#9B6240','#8F71CD'],'mint'=>['#E1EFEB','#366B5C','#CABBE9']];
    [$bg,$primary,$accent]=$colors[$variant];
    ?>
    <svg viewBox="0 0 640 360" fill="none" aria-hidden="true" focusable="false">
        <rect width="640" height="360" fill="<?php echo esc_attr($bg); ?>"/>
        <circle cx="460" cy="118" r="152" fill="<?php echo esc_attr($accent); ?>" opacity=".5"/>
        <ellipse cx="320" cy="300" rx="160" ry="15" fill="<?php echo esc_attr($primary); ?>" opacity=".1"/>
        <path d="m170 240 175-45 128 58-178 49z" fill="<?php echo esc_attr($primary); ?>"/>
        <path d="m186 235 157-37 111 50-157 44z" fill="#fff" opacity=".92"/>
        <path d="m170 226 175-45 128 58-178 49z" fill="<?php echo esc_attr($primary); ?>"/>
        <path d="m204 185 157-39 97 43-158 43z" fill="<?php echo esc_attr($accent); ?>"/>
        <path d="m212 177 147-34 91 40-149 37z" fill="#fff" opacity=".95"/>
        <path d="m204 165 157-39 97 43-158 43z" fill="<?php echo esc_attr($accent); ?>"/>
        <rect x="272" y="61" width="70" height="88" rx="12" transform="rotate(-12 272 61)" fill="<?php echo esc_attr($primary); ?>"/>
        <path d="m285 90 36-8m-33 23 36-8m-32 24 22-5" stroke="white" stroke-width="4" stroke-linecap="round" opacity=".75"/>
        <path d="m158 86 5 16 16 5-16 5-5 16-5-16-16-5 16-5z" fill="<?php echo esc_attr($primary); ?>" opacity=".7"/>
        <circle cx="489" cy="278" r="5" fill="<?php echo esc_attr($primary); ?>" opacity=".5"/>
    </svg>
    <?php
}
function tm_design_article_card(\WP_Post $post): void {
    $variant=(string)get_post_meta($post->ID,'_tm_cover',true);
    if (!in_array($variant,['lavender','peach','mint'],true)) $variant='lavender';
    $topic=(string)get_post_meta($post->ID,'_tm_topic',true);
    ?>
    <article class="article-card">
        <a class="article-cover cover-<?php echo esc_attr($variant); ?>" href="<?php echo esc_url(get_permalink($post)); ?>" tabindex="-1" aria-hidden="true"><?php tm_design_cover($variant); ?></a>
        <div class="article-card-body">
            <div class="article-meta"><span class="chip"><?php echo esc_html($topic?:'Обучение'); ?></span><span><?php echo tm_design_reading_minutes($post->post_content); ?> мин чтения</span></div>
            <h3><a href="<?php echo esc_url(get_permalink($post)); ?>"><?php echo esc_html($post->post_title); ?></a></h3>
            <p><?php echo esc_html($post->post_excerpt?:wp_trim_words(wp_strip_all_tags($post->post_content),24)); ?></p>
            <a class="article-card-link" href="<?php echo esc_url(get_permalink($post)); ?>">Читать материал <span aria-hidden="true">→</span></a>
        </div>
    </article>
    <?php
}
function tm_design_articles(int $count=3,array $exclude=[]): \WP_Query {
    return new \WP_Query(['post_type'=>'post','post_status'=>'publish','category_name'=>'tm-articles','posts_per_page'=>$count,'post__not_in'=>$exclude,'no_found_rows'=>true,'orderby'=>'date','order'=>'DESC']);
}

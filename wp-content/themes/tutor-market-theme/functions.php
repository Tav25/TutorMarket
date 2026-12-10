<?php
defined('ABSPATH') || exit;
const TM_DESIGN_VERSION='0.6.0';
require_once __DIR__.'/inc/content.php';
require_once __DIR__.'/inc/branding.php';

add_action('after_setup_theme',static function() {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5',['search-form','gallery','caption','style','script']);
});
add_action('wp_enqueue_scripts',static function() {
    wp_enqueue_style('tutormarket-design',get_stylesheet_uri(),[],TM_DESIGN_VERSION);
    wp_enqueue_script('tutormarket-design',get_theme_file_uri('/assets/site.js'),[],TM_DESIGN_VERSION,true);
    if (tm_design_is_workspace()) {
        wp_enqueue_style('tutormarket-tutor-workspace',get_theme_file_uri('/assets/tutor-workspace.css'),['tutormarket-design'],TM_DESIGN_VERSION);
    }
});
add_action('after_switch_theme','tm_design_install_content');
add_filter('do_shortcode_tag',static function($output,$tag) {
    $classes=['tcs_catalog'=>'tm-catalog','tcs_login'=>'tm-auth','tcs_register'=>'tm-auth','tcs_dashboard'=>'tm-dashboard'];
    return isset($classes[$tag])?'<div class="tm-entry '.$classes[$tag].'">'.$output.'</div>':$output;
},10,2);

function tm_design_is_workspace(): bool {
    return is_page('dashboard') && is_user_logged_in()
        && !current_user_can('manage_options') && !current_user_can('tcs_manage')
        && class_exists(\TutorMarket\Auth::class) && shortcode_exists('tcs_dashboard')
        && (\TutorMarket\Auth::role(get_current_user_id(),'tutor') || \TutorMarket\Auth::role(get_current_user_id(),'student'));
}
// Compatibility with older theme customizations.
function tm_design_is_tutor_workspace(): bool { return tm_design_is_workspace() && \TutorMarket\Auth::role(get_current_user_id(),'tutor'); }

function tm_design_cabinet_url(): string {
    if (current_user_can('tcs_manage') || current_user_can('manage_options')) return home_url('/market-admin/');
    return home_url('/dashboard/');
}
function tm_design_mark(): string {
    return '<img class="brand-mark" src="'.esc_url(get_theme_file_uri('/assets/marlevox-mark.png')).'" width="40" height="40" alt="" decoding="async">';
}
function tm_design_hero_art(): void {
    echo '<img class="hero-illustration" src="'.esc_url(get_theme_file_uri('/assets/marlevox-hero.png')).'" width="1536" height="1024" alt="" fetchpriority="high" decoding="async">';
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
    $price=\TutorMarket\Profiles::rate((int)$post->ID);
    ?>
    <article class="tutor-card">
        <div class="tutor-card-top">
            <div class="tutor-avatar" aria-hidden="true"><?php if (has_post_thumbnail($post->ID)) echo get_the_post_thumbnail($post->ID,'thumbnail',['alt'=>'']); else echo esc_html(tm_design_initial($post->post_title)); ?></div>
            <div><h3><a href="<?php echo esc_url(get_permalink($post)); ?>"><?php echo esc_html($post->post_title); ?></a></h3><span class="muted"><small>Онлайн-репетитор</small></span></div>
        </div>
        <?php echo \TutorMarket\LanguageProfiles::details((int)$post->ID); ?>
        <p><?php echo esc_html(wp_trim_words(wp_strip_all_tags($post->post_content),22)); ?></p>
        <div class="tutor-price"><?php echo esc_html($price); ?> USD <small>/ час</small></div>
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
    echo '<img src="'.esc_url(get_theme_file_uri('/assets/cover-'.$variant.'.png')).'" width="1280" height="720" alt="" loading="lazy" decoding="async">';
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

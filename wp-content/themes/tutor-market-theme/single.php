<?php defined('ABSPATH') || exit; get_header(); while (have_posts()): the_post();
$current=get_post();$topic=(string)get_post_meta($current->ID,'_tm_topic',true);$variant=(string)get_post_meta($current->ID,'_tm_cover',true);
if (!in_array($variant,['lavender','peach','mint'],true)) $variant='lavender';
preg_match_all('/<h2\b[^>]*id=["\']([^"\']+)["\'][^>]*>(.*?)<\/h2>/is',$current->post_content,$headings,PREG_SET_ORDER);
?>
<div class="container">
    <header class="article-header">
        <nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/')); ?>">Главная</a> <span aria-hidden="true">/</span> <a href="<?php echo esc_url(home_url('/articles/')); ?>">Статьи</a></nav>
        <span class="chip"><?php echo esc_html($topic?:'Обучение'); ?></span>
        <h1><?php the_title(); ?></h1>
        <?php if ($current->post_excerpt): ?><p><?php echo esc_html($current->post_excerpt); ?></p><?php endif; ?>
        <div class="article-meta"><span>Редакция TutorMarket</span><span aria-hidden="true">·</span><span><?php echo esc_html(get_the_date('d.m.Y')); ?></span><span aria-hidden="true">·</span><span><?php echo tm_design_reading_minutes($current->post_content); ?> мин чтения</span></div>
    </header>
    <div class="article-hero cover-<?php echo esc_attr($variant); ?>"><?php tm_design_cover($variant); ?></div>
    <div class="article-layout">
        <article class="article-prose">
            <?php the_content(); ?>
            <div class="article-end"><p>У каждого свой темп обучения. Используйте эти рекомендации как отправную точку и обсуждайте подход с вашим преподавателем.</p><a href="<?php echo esc_url(home_url('/articles/')); ?>">← Все материалы</a></div>
        </article>
        <aside class="article-sidebar" aria-label="Навигация по статье">
            <?php if ($headings): ?><h2>В этой статье</h2><ol><?php foreach ($headings as $heading): ?><li><a href="#<?php echo esc_attr($heading[1]); ?>"><?php echo esc_html(wp_strip_all_tags($heading[2])); ?></a></li><?php endforeach; ?></ol><?php else: ?><h2>Следующий шаг</h2><p class="muted"><small>Найдите преподавателя по своему предмету.</small></p><?php endif; ?>
            <a class="button" href="<?php echo esc_url(home_url('/tutors/')); ?>">Найти репетитора →</a>
        </aside>
    </div>
</div>
<?php $related=tm_design_articles(3,[$current->ID]); if ($related->posts): ?>
<section class="section"><div class="container"><div class="section-heading"><div><h2>Ещё немного полезного</h2></div></div><div class="article-grid"><?php foreach ($related->posts as $article) tm_design_article_card($article); ?></div></div></section>
<?php endif; endwhile; get_footer(); ?>

<?php defined('ABSPATH') || exit; get_header(); ?>
<header class="container page-heading"><h1><?php echo is_search()?'Результаты поиска':esc_html(get_the_archive_title()?:'Материалы'); ?></h1></header>
<div class="container page-body"><div class="article-grid"><?php if (have_posts()): while (have_posts()): the_post();tm_design_article_card(get_post());endwhile;else: ?><div class="empty-state"><p>Материалы не найдены.</p></div><?php endif; ?></div><nav class="article-pagination" aria-label="Страницы"><?php the_posts_pagination(['mid_size'=>1,'prev_text'=>'←','next_text'=>'→']); ?></nav></div>
<?php get_footer(); ?>

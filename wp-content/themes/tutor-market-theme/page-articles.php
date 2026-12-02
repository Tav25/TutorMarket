<?php defined('ABSPATH') || exit; get_header();
$page=isset($_GET['article_page']) && is_scalar($_GET['article_page'])?max(1,min(100000,absint($_GET['article_page']))):1;
$articles=new WP_Query(['post_type'=>'post','post_status'=>'publish','category_name'=>'tm-articles','posts_per_page'=>9,'paged'=>$page]);
?>
<header class="container page-heading">
    <nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/')); ?>">Главная</a> <span aria-hidden="true">/</span> Статьи</nav>
    <p class="eyebrow">Делаем обучение понятнее</p><h1>Полезно знать</h1><p>Как выбрать преподавателя, подготовиться к занятию и заметить свой прогресс. Коротко и по делу.</p>
</header>
<div class="container page-body">
    <div class="article-topic-bar"><span class="chip">Обучение онлайн</span><span>Выбор преподавателя · Подготовка · Учебные привычки</span></div>
    <div class="article-grid"><?php if ($articles->posts): foreach ($articles->posts as $article) tm_design_article_card($article); else: ?><div class="empty-state"><p>Материалы готовятся к публикации.</p></div><?php endif; ?></div>
    <?php if ($articles->max_num_pages>1): ?><nav class="article-pagination" aria-label="Страницы статей"><?php echo paginate_links(['base'=>str_replace('999999999','%#%',esc_url(add_query_arg('article_page',999999999,home_url('/articles/')))),'format'=>'','current'=>$page,'total'=>$articles->max_num_pages]); ?></nav><?php endif; ?>
</div>
<?php get_footer(); ?>

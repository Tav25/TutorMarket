<?php defined('ABSPATH') || exit; get_header(); while (have_posts()): the_post();$current=get_post();$terms=wp_get_object_terms($current->ID,'tutor_subject',['fields'=>'names']); ?>
<header class="container page-heading"><nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Репетиторы</a> <span aria-hidden="true">/</span> <?php the_title(); ?></nav></header>
<div class="container page-body profile-layout">
    <article class="profile-panel">
        <p class="eyebrow">Ваш преподаватель онлайн</p><h1><?php the_title(); ?></h1>
        <div class="tutor-tags"><?php if (!is_wp_error($terms)) foreach ($terms as $term): ?><span class="chip"><?php echo esc_html($term); ?></span><?php endforeach; ?></div>
        <div class="tm-entry"><?php the_content(); ?></div>
    </article>
    <aside class="profile-aside"><p class="eyebrow">Занятия онлайн</p><h2><?php echo esc_html(get_post_meta($current->ID,'_tcs_rate',true)); ?> BYN <small>/ час</small></h2><p>Свободное время и запись находятся в анкете. Для записи войдите под аккаунтом ученика.</p><a class="button" href="<?php echo esc_url(is_user_logged_in()?home_url('/dashboard/'):home_url('/login/')); ?>"><?php echo is_user_logged_in()?'В личный кабинет':'Войти в аккаунт'; ?></a></aside>
</div>
<?php endwhile; get_footer(); ?>

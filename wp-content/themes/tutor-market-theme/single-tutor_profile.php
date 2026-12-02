<?php defined('ABSPATH') || exit; get_header(); while (have_posts()): the_post();$current=get_post();$terms=wp_get_object_terms($current->ID,'tutor_subject',['fields'=>'names']); ?>
<header class="container page-heading"><nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Репетиторы</a> <span aria-hidden="true">/</span> <?php the_title(); ?></nav></header>
<div class="container page-body profile-layout">
    <article class="profile-panel">
        <p class="eyebrow">Ваш преподаватель онлайн</p><div class="profile-identity"><?php if (has_post_thumbnail($current->ID)) echo get_the_post_thumbnail($current->ID,'medium',['class'=>'profile-portrait','alt'=>'Фотография преподавателя']); ?><h1><?php the_title(); ?></h1></div>
        <div class="tutor-tags"><?php if (!is_wp_error($terms)) foreach ($terms as $term): ?><span class="chip"><?php echo esc_html($term); ?></span><?php endforeach; ?></div>
        <?php $education=(string)get_post_meta($current->ID,'_tcs_education',true);$experience=(string)get_post_meta($current->ID,'_tcs_experience',true); ?>
        <?php if ($education!=='' || $experience!==''): ?><section class="profile-background">
            <?php if ($education!==''): ?><h2>Образование</h2><p><?php echo nl2br(esc_html($education)); ?></p><?php endif; ?>
            <?php if ($experience!==''): ?><p><strong>Опыт преподавания:</strong> <?php echo (int)$experience===0?'менее года':esc_html($experience).' полных лет'; ?></p><?php endif; ?>
        </section><?php endif; ?>
        <div class="tm-entry"><?php the_content(); ?></div>
    </article>
    <aside class="profile-aside"><p class="eyebrow">Занятия онлайн</p><h2><?php echo esc_html(get_post_meta($current->ID,'_tcs_rate',true)); ?> BYN <small>/ час</small></h2><p>Свободное время и запись находятся в анкете. Для записи войдите под аккаунтом ученика.</p><a class="button" href="<?php echo esc_url(is_user_logged_in()?home_url('/dashboard/'):home_url('/login/')); ?>"><?php echo is_user_logged_in()?'В личный кабинет':'Войти в аккаунт'; ?></a></aside>
</div>
<?php endwhile; get_footer(); ?>

<?php defined('ABSPATH') || exit; get_header(); while (have_posts()): the_post();$current=get_post(); ?>
<header class="container page-heading"><nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Репетиторы</a> <span aria-hidden="true">/</span> <?php the_title(); ?></nav></header>
<div class="container page-body profile-layout">
    <article class="profile-panel">
        <p class="eyebrow">Ваш преподаватель онлайн</p><div class="profile-identity"><?php echo \TutorMarket\Profiles::photoHtml((int)$current->ID,'profile-portrait'); ?><h1><?php the_title(); ?></h1></div>
        <?php echo \TutorMarket\LanguageProfiles::details((int)$current->ID,true); ?>
        <?php $about=(string)get_post_meta($current->ID,'_tcs_about',true); ?>
        <?php if (trim($about)!==''): ?><section class="tm-entry"><h2>О себе</h2><p><?php echo nl2br(esc_html($about)); ?></p></section><?php endif; ?>
        <div class="tm-entry"><h2>Формат занятий</h2><?php the_content(); ?></div>
        <?php $education=(string)get_post_meta($current->ID,'_tcs_education',true);$experience=(string)get_post_meta($current->ID,'_tcs_experience',true); ?>
        <?php if ($education!=='' || $experience!==''): ?><section class="profile-background">
            <?php if ($education!==''): ?><h2>Образование</h2><p><?php echo nl2br(esc_html($education)); ?></p><?php endif; ?>
            <?php if ($experience!==''): ?><p><strong>Опыт преподавания:</strong> <?php echo (int)$experience===0?'менее года':esc_html($experience).' полных лет'; ?></p><?php endif; ?>
        </section><?php endif; ?>
    </article>
    <aside class="profile-aside"><p class="eyebrow">Занятия онлайн</p><h2><?php echo esc_html(\TutorMarket\Profiles::rate((int)$current->ID)); ?> BYN <small>/ час</small></h2><p>Свободное время и запись находятся в анкете. Для записи войдите под аккаунтом ученика.</p><a class="button" href="<?php echo esc_url(is_user_logged_in()?home_url('/dashboard/'):home_url('/login/')); ?>"><?php echo is_user_logged_in()?'В личный кабинет':'Войти в аккаунт'; ?></a><?php if (class_exists(\TutorMarket\Messenger::class)) echo \TutorMarket\Messenger::button((int)$current->post_author); ?></aside>
</div>
<?php endwhile; get_footer(); ?>

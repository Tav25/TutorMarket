<?php defined('ABSPATH') || exit; ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#main-content">Перейти к содержимому</a>
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="<?php echo esc_url(home_url('/')); ?>" aria-label="TutorMarket — главная"><?php echo tm_design_mark(); ?><span>Tutor<span>Market</span></span></a>
        <nav class="main-nav" id="main-navigation" aria-label="Главное меню">
            <a href="<?php echo esc_url(home_url('/tutors/')); ?>" <?php if (is_page('tutors') || is_singular('tutor_profile')) echo 'aria-current="page"'; ?>>Репетиторы</a>
            <a href="<?php echo esc_url(home_url('/articles/')); ?>" <?php if (is_page('articles') || is_singular('post')) echo 'aria-current="page"'; ?>>Статьи</a>
            <a href="<?php echo esc_url(home_url('/#how-it-works')); ?>">Как это работает</a>
        </nav>
        <div class="header-actions">
            <?php if (is_user_logged_in()): ?>
                <a class="button button-small" href="<?php echo esc_url(tm_design_cabinet_url()); ?>">Личный кабинет</a>
            <?php else: ?>
                <a class="text-link" href="<?php echo esc_url(home_url('/register/')); ?>">Регистрация</a>
                <a class="button button-small" href="<?php echo esc_url(home_url('/login/')); ?>">Войти</a>
            <?php endif; ?>
            <button type="button" class="nav-toggle" aria-label="Открыть меню" aria-controls="main-navigation" aria-expanded="false"><svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M3 5h14M3 10h14M3 15h14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></button>
        </div>
    </div>
</header>
<main id="main-content" class="site-main" tabindex="-1">

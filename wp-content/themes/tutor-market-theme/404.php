<?php defined('ABSPATH') || exit; get_header(); ?>
<div class="container not-found"><strong aria-hidden="true">404</strong><h1>Эта страница не нашлась</h1><p class="muted">Возможно, адрес изменился. Вернёмся к поиску репетитора?</p><a class="button" href="<?php echo esc_url(home_url('/tutors/')); ?>">Открыть каталог</a></div>
<?php get_footer(); ?>

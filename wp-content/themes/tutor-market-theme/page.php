<?php defined('ABSPATH') || exit; get_header();
while (have_posts()): the_post();
$slug=get_post_field('post_name',get_the_ID());
$descriptions=['tutors'=>'Выберите предмет и преподавателя, с которым будет проще двигаться к вашей цели.','login'=>'С возвращением. Продолжим учиться?','register'=>'Создайте аккаунт ученика или репетитора.','dashboard'=>'Ваши занятия, расписание и демобаланс — в одном месте.'];
?>
<div class="page-<?php echo esc_attr($slug); ?>">
    <header class="container page-heading">
        <?php if (!in_array($slug,['login','register'],true)): ?><nav class="breadcrumb" aria-label="Хлебные крошки"><a href="<?php echo esc_url(home_url('/')); ?>">Главная</a> <span aria-hidden="true">/</span> <?php the_title(); ?></nav><?php endif; ?>
        <h1><?php the_title(); ?></h1><?php if (isset($descriptions[$slug])): ?><p><?php echo esc_html($descriptions[$slug]); ?></p><?php endif; ?>
    </header>
    <div class="container page-body"><div class="page-content"><?php the_content(); ?></div></div>
</div>
<?php endwhile; get_footer(); ?>

<?php
defined('ABSPATH') || exit;
// The student/guest/admin views keep the normal public theme template.
if (!tm_design_is_tutor_workspace()) {
    require __DIR__.'/page.php';
    return;
}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class('tm-tutor-workspace'); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#tcs-workspace-content">Перейти к содержимому</a>
<main id="main-content" class="tm-workspace-main">
    <?php while (have_posts()): the_post(); the_content(); endwhile; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>

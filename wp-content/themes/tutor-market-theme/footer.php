<?php defined('ABSPATH') || exit; ?>
</main>
<footer class="site-footer">
    <div class="container">
        <div class="footer-grid">
            <div><a class="brand" href="<?php echo esc_url(home_url('/')); ?>"><?php echo tm_design_mark(); ?><span>Tutor<span>Market</span></span></a><p class="footer-description">Находите преподавателей.<br>Учитесь в своём темпе.</p></div>
            <nav class="footer-links" aria-label="Меню в подвале">
                <div><strong>Учиться</strong><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Найти репетитора</a><a href="<?php echo esc_url(home_url('/articles/')); ?>">Полезные статьи</a><a href="<?php echo esc_url(home_url('/#how-it-works')); ?>">Как это работает</a></div>
                <div><strong>TutorMarket</strong><a href="<?php echo esc_url(home_url('/register/')); ?>">Стать репетитором</a><a href="<?php echo esc_url(is_user_logged_in()?tm_design_cabinet_url():home_url('/login/')); ?>">Личный кабинет</a></div>
            </nav>
        </div>
        <div class="footer-bottom"><span>© <?php echo esc_html(wp_date('Y')); ?> TutorMarket</span><span>Учебный проект. Платежи демонстрационные.</span></div>
    </div>
</footer>
<?php wp_footer(); ?>
</body></html>

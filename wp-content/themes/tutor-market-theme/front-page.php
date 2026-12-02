<?php defined('ABSPATH') || exit; get_header();
$subjects=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false,'orderby'=>'name']);
if (is_wp_error($subjects)) $subjects=[];
?>
<section class="hero">
    <div class="container hero-grid">
        <div class="hero-copy">
            <p class="eyebrow">Онлайн-занятия в вашем ритме</p>
            <h1>Найдите своего<br><em>репетитора</em></h1>
            <p class="hero-description">Разобраться в сложной теме, освоить язык или увереннее чувствовать себя на уроках. Начните с преподавателя, который вам подходит.</p>
            <form class="subject-search" action="<?php echo esc_url(home_url('/tutors/')); ?>" method="get">
                <label><span class="visually-hidden">Выберите предмет</span><select name="subject"><option value="0">Какой предмет изучаем?</option><?php foreach ($subjects as $term): ?><option value="<?php echo (int)$term->term_id; ?>"><?php echo esc_html($term->name); ?></option><?php endforeach; ?></select></label>
                <button>Найти репетитора <span aria-hidden="true">→</span></button>
            </form>
            <p class="hero-note"><span aria-hidden="true">✓</span> Анкеты, стоимость и свободное время — перед записью</p>
        </div>
        <div class="hero-art" aria-hidden="true"><?php tm_design_hero_art(); ?></div>
    </div>
    <?php if ($subjects): ?>
    <div class="container subjects-strip">
        <?php $icons=['Математика'=>'∑','Английский язык'=>'Aa','Физика'=>'φ','Информатика'=>'{ }']; $shown=[]; foreach (array_keys($icons) as $name) foreach ($subjects as $term) if ($term->name===$name) $shown[]=$term;
        foreach (array_slice($shown?:$subjects,0,4) as $term): ?>
        <a class="subject-tile" href="<?php echo esc_url(add_query_arg('subject',(int)$term->term_id,home_url('/tutors/'))); ?>"><span class="subject-symbol" aria-hidden="true"><?php echo esc_html($icons[$term->name]??'✦'); ?></span><?php echo esc_html($term->name); ?><span class="arrow" aria-hidden="true">→</span></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<section class="section">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">Сначала человек. Потом формулы.</p><h2>С кем будем учиться?</h2><p>Познакомьтесь с преподавателями и найдите подход к своему предмету.</p></div><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Все репетиторы <span aria-hidden="true">→</span></a></div>
        <div class="tutor-grid">
            <?php $tutors=new WP_Query(['post_type'=>'tutor_profile','post_status'=>'publish','posts_per_page'=>3,'orderby'=>'date','order'=>'DESC','no_found_rows'=>true]);
            if ($tutors->posts): foreach ($tutors->posts as $tutor) tm_design_tutor_card($tutor); else: ?>
            <div class="empty-state"><h3>Здесь появятся преподаватели</h3><p>Анкеты становятся доступны после модерации. Если вы репетитор, расскажите о себе и своём предмете.</p><a class="button button-secondary" href="<?php echo esc_url(home_url('/register/')); ?>">Создать анкету</a></div>
            <?php endif; ?>
        </div>
    </div>
</section>
<section class="section white-section" id="how-it-works">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">От выбора к первому занятию</p><h2>Три шага навстречу знаниям</h2></div></div>
        <div class="steps">
            <article><span class="step-number">01</span><h3>Выберите преподавателя</h3><p>Найдите нужный предмет, прочитайте описание и сравните стоимость занятий.</p></article>
            <article><span class="step-number">02</span><h3>Найдите удобное время</h3><p>Зарегистрируйтесь как ученик, пополните демобаланс и запишитесь на свободный час.</p></article>
            <article><span class="step-number">03</span><h3>Занимайтесь онлайн</h3><p>Ссылка на встречу появится в кабинете. После занятия подтвердите его проведение и поделитесь оценкой.</p></article>
        </div>
    </div>
</section>
<section class="section">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">Не только занятия</p><h2>Учиться тоже можно научиться</h2><p>Практичные материалы о выборе преподавателя и самостоятельной работе.</p></div><a href="<?php echo esc_url(home_url('/articles/')); ?>">Все статьи <span aria-hidden="true">→</span></a></div>
        <div class="article-grid"><?php $articles=tm_design_articles(); if ($articles->posts): foreach ($articles->posts as $article) tm_design_article_card($article); else: ?><div class="empty-state"><p>Материалы готовятся к публикации.</p></div><?php endif; ?></div>
    </div>
</section>
<section class="section" style="padding-top:0"><div class="container"><div class="teacher-cta"><div><h2>Знаете предмет.<br>Помогите понять его другим.</h2><p>Создайте анкету преподавателя и расскажите, как проходят ваши занятия.</p></div><a class="button" href="<?php echo esc_url(home_url('/register/')); ?>">Стать репетитором <span aria-hidden="true">→</span></a></div></div></section>
<?php get_footer(); ?>

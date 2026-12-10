<?php defined('ABSPATH') || exit; get_header();
$subjects=get_terms(['taxonomy'=>'tutor_subject','hide_empty'=>false,'orderby'=>'name']);
if (is_wp_error($subjects)) $subjects=[];
$subjects=array_values(array_filter($subjects,static fn($term)=>in_array($term->name,['Английский язык','Немецкий язык','Французский язык','Испанский язык','Итальянский язык','Китайский язык','Русский язык','Белорусский язык','Японский язык','Корейский язык'],true)));
?>
<section class="hero">
    <div class="container hero-grid">
        <div class="hero-copy">
            <p class="eyebrow">MarleVox · иностранные языки онлайн</p>
            <h1>Новый язык.<br><em>Ваш голос.</em></h1>
            <p class="hero-description">Для путешествий, работы и общения. Найдите преподавателя, с которым будет комфортно говорить, задавать вопросы и двигаться к своей цели.</p>
            <form class="subject-search" action="<?php echo esc_url(home_url('/tutors/')); ?>" method="get">
                <label><span class="visually-hidden">Выберите язык</span><select name="subject"><option value="0">Какой язык изучаем?</option><?php foreach ($subjects as $term): ?><option value="<?php echo (int)$term->term_id; ?>"><?php echo esc_html($term->name); ?></option><?php endforeach; ?></select></label>
                <button>Найти репетитора <span aria-hidden="true">→</span></button>
            </form>
            <p class="hero-note"><span aria-hidden="true">✓</span> Анкеты, стоимость и свободное время — перед записью</p>
        </div>
        <div class="hero-art" aria-hidden="true"><?php tm_design_hero_art(); ?></div>
    </div>
    <?php if ($subjects): ?>
    <div class="container subjects-strip">
        <?php $icons=['Английский язык'=>'Hello','Немецкий язык'=>'Hallo','Французский язык'=>'Salut','Испанский язык'=>'Hola']; $shown=[]; foreach (array_keys($icons) as $name) foreach ($subjects as $term) if ($term->name===$name) $shown[]=$term;
        foreach (array_slice($shown?:$subjects,0,4) as $term): ?>
        <a class="subject-tile" href="<?php echo esc_url(add_query_arg('subject',(int)$term->term_id,home_url('/tutors/'))); ?>"><span class="subject-symbol" aria-hidden="true"><?php echo esc_html($icons[$term->name]??'✦'); ?></span><?php echo esc_html($term->name); ?><span class="arrow" aria-hidden="true">→</span></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<section class="section">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">Разговор начинается с человека</p><h2>С кем будем учиться?</h2><p>Познакомьтесь с преподавателями и выберите своего собеседника.</p></div><a href="<?php echo esc_url(home_url('/tutors/')); ?>">Все репетиторы <span aria-hidden="true">→</span></a></div>
        <div class="tutor-grid">
            <?php $tutors=new WP_Query(['post_type'=>'tutor_profile','post_status'=>'publish','posts_per_page'=>3,'orderby'=>'date','order'=>'DESC','no_found_rows'=>true,'tax_query'=>[['taxonomy'=>'tutor_subject','field'=>'term_id','terms'=>array_map(static fn($term)=>(int)$term->term_id,$subjects)?:[0]]]]);
            if ($tutors->posts): foreach ($tutors->posts as $tutor) tm_design_tutor_card($tutor); else: ?>
            <div class="empty-state"><h3>Здесь появятся преподаватели</h3><p>Анкеты становятся доступны после модерации. Если вы репетитор, расскажите о себе и языке, который преподаёте.</p><a class="button button-secondary" href="<?php echo esc_url(home_url('/register/')); ?>">Создать анкету</a></div>
            <?php endif; ?>
        </div>
    </div>
</section>
<section class="section white-section" id="how-it-works">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">От выбора к первому занятию</p><h2>От знакомства к разговору</h2></div></div>
        <div class="steps">
            <article><span class="step-number">01</span><h3>Выберите преподавателя</h3><p>Выберите язык, прочитайте анкету преподавателя и сравните стоимость занятий.</p></article>
            <article><span class="step-number">02</span><h3>Найдите удобное время</h3><p>Зарегистрируйтесь как ученик, пополните демобаланс и запишитесь на свободный час.</p></article>
            <article><span class="step-number">03</span><h3>Занимайтесь онлайн</h3><p>Ссылка на встречу появится в кабинете. После занятия подтвердите его проведение и поделитесь оценкой.</p></article>
        </div>
    </div>
</section>
<section class="section">
    <div class="container">
        <div class="section-heading"><div><p class="eyebrow">Не только занятия</p><h2>Маленькие шаги к свободной речи</h2><p>Как выбрать преподавателя, подготовиться к разговору и замечать прогресс.</p></div><a href="<?php echo esc_url(home_url('/articles/')); ?>">Все статьи <span aria-hidden="true">→</span></a></div>
        <div class="article-grid"><?php $articles=tm_design_articles(); if ($articles->posts): foreach ($articles->posts as $article) tm_design_article_card($article); else: ?><div class="empty-state"><p>Материалы готовятся к публикации.</p></div><?php endif; ?></div>
    </div>
</section>
<section class="section" style="padding-top:0"><div class="container"><div class="teacher-cta"><div><h2>Знаете язык.<br>Помогите заговорить другим.</h2><p>Расскажите о своём языке, опыте и подходе к занятиям. Найдите учеников в MarleVox.</p></div><a class="button" href="<?php echo esc_url(home_url('/register/')); ?>">Стать репетитором <span aria-hidden="true">→</span></a></div></div></section>
<?php get_footer(); ?>

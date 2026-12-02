<?php
defined('ABSPATH') || exit;
function tm_design_content_snapshot(object $post): string {
    return hash('sha256',wp_json_encode([$post->post_title,$post->post_excerpt,$post->post_content,$post->post_name,$post->post_status],JSON_UNESCAPED_UNICODE));
}
function tm_design_install_content(): array {
    $root=dirname(__DIR__).'/content/';
    $report=['created'=>[],'updated'=>[],'unchanged'=>[],'preserved'=>[],'errors'=>[]];
    if (!is_readable($root.'manifest.json')) {$report['errors'][]='Не найден файл материалов темы.';return $report;}
    $manifest=json_decode((string)file_get_contents($root.'manifest.json'),true);
    if (!is_array($manifest) || !isset($manifest['articles']) || !is_array($manifest['articles'])) {$report['errors'][]='Неверный формат списка материалов.';return $report;}
    if (!get_page_by_path('articles',OBJECT,'page')) {
        $page=wp_insert_post(wp_slash(['post_type'=>'page','post_status'=>'publish','post_name'=>'articles','post_title'=>'Полезные статьи','post_content'=>'']),true);
        if (is_wp_error($page)) $report['errors'][]='Не удалось создать страницу статей.';
    }
    $parent=term_exists('tm-articles','category');
    if (!$parent) $parent=wp_insert_term('Полезные статьи','category',['slug'=>'tm-articles']);
    if (is_wp_error($parent)) {$report['errors'][]='Не удалось создать рубрику статей.';return $report;}
    $parentId=(int)(is_array($parent)?$parent['term_id']:$parent);
    $authors=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID','orderby'=>'ID','order'=>'ASC']);
    $author=(int)($authors[0]??get_current_user_id());
    foreach ($manifest['articles'] as $entry) {
        if (!is_array($entry) || !preg_match('/^[a-z0-9-]+$/D',(string)($entry['slug']??'')) || !preg_match('/^[a-z0-9-]+\.html$/D',(string)($entry['file']??''))) {$report['errors'][]='Недопустимый идентификатор материала.';continue;}
        $slug=$entry['slug'];$source=$root.'articles/'.$entry['file'];
        if (!is_readable($source)) {$report['errors'][]='Не найден материал: '.$slug;continue;}
        $owned=get_posts(['post_type'=>'post','post_status'=>['publish','draft','pending','private','future','trash'],'meta_key'=>'_tm_content_key','meta_value'=>$slug,'numberposts'=>1,'orderby'=>'ID','order'=>'ASC']);
        $post=$owned[0]??null;
        if (!$post && get_page_by_path($slug,OBJECT,'post')) {$report['preserved'][]=$slug.' (существующая запись не принадлежит импорту)';continue;}
        if ($post && !hash_equals((string)get_post_meta($post->ID,'_tm_seed_snapshot',true),tm_design_content_snapshot($post))) {$report['preserved'][]=$slug.' (изменён пользователем)';continue;}
        $data=['post_type'=>'post','post_status'=>'publish','post_name'=>$slug,'post_title'=>sanitize_text_field((string)($entry['title']??$slug)),
            'post_excerpt'=>sanitize_text_field((string)($entry['excerpt']??'')),'post_content'=>wp_kses_post((string)file_get_contents($source))];
        if ($post && hash_equals(tm_design_content_snapshot($post),tm_design_content_snapshot((object)$data))) {
            $id=(int)$post->ID;$report['unchanged'][]=$slug;
        } else {
            if ($post) $data['ID']=$post->ID; else $data['post_author']=$author;
            $id=wp_insert_post(wp_slash($data),true);
            if (is_wp_error($id)) {$report['errors'][]='Не удалось сохранить: '.$slug;continue;}
            $report[$post?'updated':'created'][]=$slug;
            update_post_meta($id,'_tm_content_key',$slug);
            update_post_meta($id,'_tm_seed_snapshot',tm_design_content_snapshot(get_post($id)));
        }
        update_post_meta($id,'_tm_topic',sanitize_text_field((string)($entry['topic']??'Обучение')));
        $cover=in_array($entry['cover']??'',['lavender','peach','mint'],true)?$entry['cover']:'lavender';
        update_post_meta($id,'_tm_cover',$cover);
        if (is_wp_error(wp_set_post_categories($id,[$parentId],true))) $report['errors'][]='Не удалось связать статью с рубрикой: '.$slug;
    }
    update_option('tm_design_content_report',$report,false);
    return $report;
}
add_action('admin_notices',static function() {
    if (!current_user_can('manage_options')) return;
    $report=get_option('tm_design_content_report');
    if (!is_array($report) || (empty($report['errors']) && empty($report['preserved']))) return;
    echo '<div class="notice notice-warning"><p>TutorMarket: часть материалов сохранена без изменений или не импортирована. Подробности — в отчёте запуска scripts/design.ps1. Редакторские изменения не перезаписываются.</p></div>';
});

<?php
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
$load=dirname(__DIR__,4).'/wp-load.php';
if (!is_readable($load)) {fwrite(STDERR,"WordPress не найден.\n");exit(1);}
require $load;
if (wp_get_environment_type()!=='local') {fwrite(STDERR,"Скрипт предназначен для локальной учебной установки.\n");exit(1);}
$mode=$argv[1]??'';
if ($mode==='--switch') {
    $theme=wp_get_theme('tutor-market-theme');
    if (!$theme->exists() || $theme->errors()) {fwrite(STDERR,"Файлы темы недоступны или тема повреждена.\n");exit(1);}
    if (get_stylesheet()!=='tutor-market-theme') {
        update_option('tm_design_previous_theme',get_stylesheet(),false);
        switch_theme('tutor-market-theme');
    }
    echo "Тема TutorMarket выбрана.\n";
} elseif ($mode==='--restore') {
    $previous=(string)get_option('tm_design_previous_theme','twentytwentyfive');
    $theme=wp_get_theme($previous);
    if ($previous==='tutor-market-theme' || !$theme->exists() || $theme->errors()) {fwrite(STDERR,"Прежняя тема недоступна. Выберите установленную тему в WordPress перед сменой ветки.\n");exit(1);}
    switch_theme($previous);
    echo "Прежняя тема включена. Теперь можно переключить Git на main. Статьи остаются в БД.\n";
} elseif ($mode==='--seed') {
    if (get_stylesheet()!=='tutor-market-theme' || !function_exists('tm_design_install_content')) {fwrite(STDERR,"Сначала активируйте тему и запустите скрипт повторно.\n");exit(1);}
    $report=tm_design_install_content();
    foreach (['created'=>'Создано','updated'=>'Обновлено','unchanged'=>'Без изменений','preserved'=>'Сохранены редакторские изменения','errors'=>'Ошибки'] as $key=>$label) echo $label.': '.count($report[$key])."\n";
    foreach (array_merge($report['preserved'],$report['errors']) as $message) echo $message."\n";
    if ($report['errors']) exit(1);
} else {fwrite(STDERR,"Режим: --switch, --seed или --restore.\n");exit(1);}

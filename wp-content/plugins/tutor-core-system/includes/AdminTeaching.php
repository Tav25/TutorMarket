<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Teaching inventory and read-only activity views for the marketplace administrator. */
final class AdminTeaching {
    private static ?array $catalogue=null;
    public static function reset(): void {self::$catalogue=null;}
    public static function catalogue(): array {
        if(!AdminPanel::allowed())return [];
        if(self::$catalogue!==null)return self::$catalogue;
        $query=new \WP_User_Query(['role__in'=>['tcs_tutor'],'number'=>-1,'count_total'=>false]);$users=[];
        foreach($query->get_results()as$user)$users[(int)$user->ID]=$user;
        $profiles=[];foreach(get_posts(['post_type'=>'tutor_profile','post_status'=>['publish','pending','draft','private'],'numberposts'=>-1,'orderby'=>'ID','order'=>'ASC'])as$post)if(!isset($profiles[$post->post_author]))$profiles[$post->post_author]=$post;
        $rows=[];foreach($users as$id=>$user){$post=$profiles[$id]??null;$terms=$post?wp_get_object_terms($post->ID,'tutor_subject',['fields'=>'names']):[];$values=$post?LanguageProfiles::values((int)$post->ID):['levels'=>[],'goals'=>[],'native'=>'0','certificates'=>'','certificate_url'=>'','video'=>''];
            $rows[$id]=['user'=>$user,'post'=>$post,'name'=>$post&&trim($post->post_title)!==''?$post->post_title:$user->display_name,'status'=>$post?->post_status??'missing','active'=>!get_user_meta($id,'_tcs_suspended',true),'languages'=>is_wp_error($terms)?[]:array_values(array_intersect($terms,LanguageProfiles::LANGUAGES)),'levels'=>array_values(array_intersect($values['levels'],LanguageProfiles::LEVELS)),'values'=>$values];
        }return self::$catalogue=$rows;
    }
    public static function teacherIds(): array {
        $ids=[];$language=AdminPanel::queryValue('language');$level=AdminPanel::queryValue('level');$publication=AdminPanel::queryValue('publication');$search=AdminPanel::queryValue('q');
        $languageId=0;
        foreach(LanguageProfiles::terms() as $term)if($term->name===$language)$languageId=(int)$term->term_id;
        foreach(self::catalogue() as $id=>$row) {
            if($search!==''&&mb_stripos(implode(' ',[$row['name'],$row['user']->display_name,$row['user']->user_login,$row['user']->user_email]),$search,0,'UTF-8')===false)continue;
            if($language!==''&&!in_array($language,$row['languages'],true))continue;
            if($level!==''&&(!$row['post']||!LanguageProfiles::matchesLanguage((int)$row['post']->ID,$languageId,$level)))continue;
            if(in_array($publication,['publish','pending','draft','private','missing'],true)&&$row['status']!==$publication)continue;
            $ids[]=$id;
        }
        return $ids;
    }

    public static function period(): array {
        try{$zone=new \DateTimeZone(AdminPanel::queryValue('tz')?:'UTC');}catch(\Throwable){$zone=new \DateTimeZone('UTC');}
        $today=new \DateTimeImmutable('today',$zone);$key=AdminPanel::queryValue('period');if(!in_array($key,['7','30','90','all','custom'],true))$key='30';
        $from=$key==='all'?null:$today->modify('-'.((int)($key==='custom'?30:$key)-1).' days');$until=$today;
        if($key==='custom'){foreach(['from','until']as$field){$raw=AdminPanel::queryValue($field);if($raw==='')continue;$date=\DateTimeImmutable::createFromFormat('!Y-m-d',$raw,$zone);if(!$date||$date->format('Y-m-d')!==$raw)throw new \RuntimeException('Выберите корректные даты периода.');if($field==='from')$from=$date;else$until=$date;}if($from>$until)throw new \RuntimeException('Начальная дата должна быть не позже конечной.');}
        return ['key'=>$key,'zone'=>$zone->getName(),'from'=>$from?->format('Y-m-d'),'until'=>$key==='all'?null:$until->format('Y-m-d'),'start'=>$from?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'end'=>$key==='all'?null:$until->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'label'=>$key==='all'?'За всё время':$from->format('d.m.Y').' — '.$until->format('d.m.Y')];
    }
    public static function periodArgs(array $period): array {return array_filter(['period'=>$period['key'],'tz'=>$period['zone'],'from'=>$period['key']==='custom'?$period['from']:null,'until'=>$period['key']==='custom'?$period['until']:null],static fn($value)=>$value!==null);}
    private static function lessonArgs(array $period): array {return $period['start']?['from'=>$period['from'],'until'=>$period['until'],'tz'=>$period['zone']]:[];}
    private static function range(array $period,string $column='start_at'): string {
        if(!$period['start'])return '';global $wpdb;return $wpdb->prepare(" AND $column>=%s AND $column<%s",$period['start'],$period['end']);
    }
    public static function periodFields(array $period): string {
        $out='<label>Период<select name="period" data-teaching-period-select>';foreach(['7'=>'Последние 7 дней','30'=>'Последние 30 дней','90'=>'Последние 90 дней','all'=>'За всё время','custom'=>'Выбрать даты']as$key=>$label)$out.='<option value="'.$key.'" '.selected($period['key'],(string)$key,false).'>'.$label.'</option>';$out.='</select></label>';
        foreach(['from'=>'С даты','until'=>'По дату']as$key=>$label)$out.='<label data-teaching-custom '.($period['key']==='custom'?'':'hidden').'>'.$label.'<input type="date" name="'.$key.'" value="'.esc_attr($period[$key]??'').'" '.($period['key']==='custom'?'':'disabled').'></label>';
        return $out;
    }
    public static function periodForm(string $tab,array $context=[]): string {
        $period=self::period();$out='<form class="tm-filter aw-period-form" data-teaching-period method="get" action="'.esc_url(home_url('/market-admin/')).'#aw-teaching-activity"><input type="hidden" name="tab" value="'.$tab.'"><input type="hidden" name="tz" value="'.esc_attr($period['zone']).'">';
        foreach($context as$key=>$value)if(!in_array($key,['period','tz','from','until'],true))$out.='<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr((string)$value).'">';
        return $out.self::periodFields($period).'<button>Показать</button><small>По дате начала занятия · '.esc_html($period['label']).'</small></form>';
    }
    /** Count only existing accounts of the role shown by the destination list. */
    private static function registeredIds(array $ids,string $role): array {
        if(!$ids)return [];
        $query=new \WP_User_Query(['role__in'=>[$role],'include'=>array_map('intval',$ids),'number'=>-1,'count_total'=>false,'fields'=>'ID']);
        return array_map('intval',$query->get_results());
    }
    public static function studentIds(int $teacher=0): array {
        if(!AdminPanel::allowed())return [];global $wpdb;$b=Database::table('bookings');$where="booking_status IN ('scheduled','completed','disputed')";
        if($teacher)$where.=$wpdb->prepare(' AND tutor_id=%d',$teacher);
        return self::registeredIds($wpdb->get_col("SELECT DISTINCT student_id FROM $b WHERE $where".self::range(self::period())),'tcs_student');
    }
    public static function tutorIdsForStudent(int $student): array {
        if(!AdminPanel::allowed())return [];global $wpdb;$b=Database::table('bookings');
        return self::registeredIds($wpdb->get_col($wpdb->prepare("SELECT DISTINCT tutor_id FROM $b WHERE student_id=%d AND booking_status IN ('scheduled','completed','disputed')",$student).self::range(self::period())),'tcs_tutor');
    }
    public static function avatar(object $user,?object $post,string $size='small'): string {
        $photo=$post?Profiles::photoHtml((int)$post->ID,'aw-avatar-image'):'';
        $name=$post?->post_title?:$user->display_name;preg_match('/[\p{L}\p{N}]/u',$name,$letter);
        return '<span class="aw-avatar aw-avatar-'.$size.'">'.($photo?:'<span class="aw-avatar-initial" aria-label="Фото не добавлено">'.esc_html(mb_strtoupper($letter[0]??'П','UTF-8')).'</span>').'</span>';
    }
    public static function chips(array $values): string {
        $out='<div class="aw-teaching-chips">';foreach($values as$value)$out.='<span>'.esc_html($value).'</span>';return $out.'</div>';
    }
    public static function listStats(array $ids): array {
        if(!$ids)return [];global $wpdb;$b=Database::table('bookings');$in=implode(',',array_map('intval',$ids));$out=[];
        foreach($wpdb->get_results("SELECT tutor_id,SUM(booking_status='completed') AS completed,AVG(CASE WHEN booking_status='completed' AND tutor_rating BETWEEN 1 AND 5 THEN tutor_rating END) AS rating,COUNT(CASE WHEN booking_status='completed' AND tutor_rating BETWEEN 1 AND 5 THEN 1 END) AS votes FROM $b WHERE tutor_id IN ($in) GROUP BY tutor_id")as$row)$out[(int)$row->tutor_id]=$row;return $out;
    }
    public static function teacherRow(object $user,array $stats): string {
        $row=self::catalogue()[$user->ID]??null;if(!$row)return '';$post=$row['post'];$metric=$stats[$user->ID]??null;
        $state=$row['active']?$row['status']:'suspended';$labels=['publish'=>'Опубликована','pending'=>'На модерации','draft'=>'Черновик','private'=>'Скрыта','missing'=>'Анкеты нет','suspended'=>'Доступ приостановлен'];
        $rating=$metric&&(int)$metric->votes?number_format((float)$metric->rating,1,',','').' / 5':'Нет оценок';$rate=$post?Profiles::rate((int)$post->ID):'';
        return '<a class="aw-record aw-teacher-row" id="aw-user-'.(int)$user->ID.'" href="'.esc_url(AdminPanel::url('users',['id'=>(int)$user->ID]+AdminPanel::userListContext())).'">'.self::avatar($user,$post).'<span class="aw-person-title"><strong>'.esc_html($row['name']).'</strong><small>'.esc_html(implode(' · ',$row['languages'])?:'Языки не указаны').'</small>'.($post?LanguageProfiles::settingsHtml((int)$post->ID,true):'').'</span><span data-label="Ставка"><strong>'.esc_html($rate!==''?$rate.' USD':'Не указана').'</strong><small>за 60 минут</small></span><span data-label="Результаты"><strong>Занятий: '.(int)($metric->completed??0).'</strong><small>'.esc_html($rating).' · за всё время</small></span><span>'.AdminPanel::badge($state,$labels[$state]??'Анкета').'</span><span class="aw-open-label">Открыть →</span></a>';
    }
    public static function overview(): string {
        if(!AdminPanel::allowed())return '';if(!class_exists(LanguageProfiles::class))return '<p>Обзор преподавания</p>';
        global $wpdb;$b=Database::table('bookings');$period=self::period();$teachers=self::catalogue();$published=array_filter($teachers,static fn($row)=>$row['active']&&$row['status']==='publish');
        $languages=array_fill_keys(LanguageProfiles::LANGUAGES,0);$levels=array_fill_keys(LanguageProfiles::LEVELS,0);$withoutLanguage=0;$withoutLevel=0;
        foreach($published as$row){if(!$row['languages'])$withoutLanguage++;if(!LanguageProfiles::complete($row['values']))$withoutLevel++;foreach($row['languages']as$language)$languages[$language]++;foreach($row['levels']as$level)$levels[$level]++;}
        $stats=$wpdb->get_row("SELECT COUNT(CASE WHEN booking_status='completed' THEN 1 END) AS completed FROM $b WHERE 1=1".self::range($period));$students=self::studentIds();$now=Database::now();$week=gmdate('Y-m-d H:i:s',time()+7*86400);
        $upcoming=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE booking_status='scheduled' AND end_at>%s AND start_at<%s",$now,$week));
        $out='<div class="aw-intro"><p class="aw-eyebrow">Пункт управления школой</p><h2>Преподаватели, языки и обучение</h2><p>Состав каталога сейчас и работа платформы за выбранный период.</p></div>'.self::periodForm('overview').'<div class="aw-stats aw-teaching-overview" id="aw-teaching-activity">';
        $out.=AdminPanel::stat('Опубликованные преподаватели',(string)count($published),'Активный доступ · анкета опубликована',AdminPanel::url('users',['role'=>'tcs_tutor','access'=>'active','publication'=>'publish']));
        $out.=AdminPanel::stat('Все преподаватели',(string)count($teachers),'Зарегистрированные аккаунты',AdminPanel::url('users',['role'=>'tcs_tutor']));
        $out.=AdminPanel::stat('Языки в каталоге',(string)count(array_filter($languages)),'Есть опубликованный преподаватель','#aw-language-coverage');
        $out.=AdminPanel::stat('Ученики с занятиями',(string)count($students),'Зарегистрированные · '.$period['label'],AdminPanel::url('users',['role'=>'tcs_student','activity'=>'learning']+self::periodArgs($period)));
        $out.=AdminPanel::stat('Проведено занятий',(string)($stats->completed??0),$period['label'],AdminPanel::url('lessons',['status'=>'completed']+self::lessonArgs($period)));
        $out.=AdminPanel::stat('Текущие и ближайшие занятия',(string)$upcoming,'Отдельно: ближайшие 7 дней',AdminPanel::url('lessons',['status'=>'upcoming','window'=>'week']));$out.='</div>';
        $out.='<div class="aw-coverage-grid"><section class="aw-panel" id="aw-language-coverage"><div class="aw-section-heading"><h2>Языки</h2><span class="aw-muted">Преподавателей сейчас</span></div><div class="aw-language-bars">';$max=max(1,...array_values($languages));
        foreach($languages as$language=>$count)$out.='<a href="'.esc_url(AdminPanel::url('users',['role'=>'tcs_tutor','publication'=>'publish','access'=>'active','language'=>$language])).'"><span>'.esc_html($language).'</span><strong>'.$count.'</strong><i style="--coverage:'.($count*100/$max).'%"></i></a>';
        $out.='</div>'.($withoutLanguage?'<p class="aw-muted">Не указаны языки: '.$withoutLanguage.'</p>':'').'</section><section class="aw-panel"><div class="aw-section-heading"><h2>Уровни A1–C2</h2><span class="aw-muted">Уровни преподавания</span></div><div class="aw-level-grid">';
        foreach($levels as$level=>$count)$out.='<a href="'.esc_url(AdminPanel::url('users',['role'=>'tcs_tutor','publication'=>'publish','access'=>'active','level'=>$level])).'"><strong>'.$level.'</strong><span>Преподавателей: '.$count.'</span></a>';
        $out.='</div><p class="aw-muted">Показаны активные преподаватели с опубликованной анкетой. Один преподаватель может обучать нескольким языкам и уровням. Это не уровень знаний учеников.</p>'.($withoutLevel?'<p class="aw-muted">Не указаны уровни: '.$withoutLevel.'</p>':'').'</section></div>';
        $out.='<div class="aw-section-heading"><h2>Преподаватели платформы</h2>'.AdminPanel::link('users','Посмотреть всех',['role'=>'tcs_tutor'],'aw-text-link').'</div><div class="aw-teacher-gallery">';
        foreach(array_slice($published,0,6,true)as$id=>$row)$out.='<a class="aw-panel" href="'.esc_url(AdminPanel::url('users',['id'=>$id])).'">'.self::avatar($row['user'],$row['post'],'medium').'<strong>'.esc_html($row['name']).'</strong><small>'.esc_html(implode(' · ',$row['languages'])).'</small>'.LanguageProfiles::settingsHtml((int)$row['post']->ID,true).'</a>';$out.='</div>';
        $counts=wp_count_posts('tutor_profile');$pending=(int)($counts->pending??0);$disputed=(int)$wpdb->get_var("SELECT COUNT(*) FROM $b WHERE booking_status='disputed'");$overdue=gmdate('Y-m-d H:i:s',time()-7*86400);
        $waiting=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE booking_status='scheduled' AND payment_status='held' AND tutor_confirmed_at IS NULL AND end_at<=%s",$now));$old=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE booking_status='scheduled' AND payment_status='held' AND tutor_confirmed_at IS NULL AND end_at<=%s",$overdue));
        $out.='<section class="aw-panel aw-compact-tasks"><h2>Незакрытые задачи · за всё время</h2><div class="aw-task-links">'.AdminPanel::link('profiles','Анкеты на модерации: '.$pending,['status'=>'pending']).AdminPanel::link('disputes','Открытые споры: '.$disputed).AdminPanel::link('lessons','Ждут преподавателя, средства в резерве: '.$waiting,['status'=>'waiting_tutor','payment'=>'held']).AdminPanel::link('lessons','Из них старше 7 дней: '.$old,['status'=>'waiting_tutor','payment'=>'held','age'=>'overdue']).'</div><p class="aw-muted">Ожидание означает: урок закончился, преподаватель ещё не подтвердил его проведение. Нажмите для просмотра участников, дат и оплаты. Старые незакрытые резервы включены.</p></section>';
        return $out.'<details class="aw-section-disclosure"><summary>Финансовая сводка платформы</summary>'.AdminPanel::moneySummary().'</details>';
    }
    public static function card(object $user): string {
        if(!AdminPanel::allowed())return '';$teacher=in_array('tcs_tutor',$user->roles,true);$row=$teacher?(self::catalogue()[$user->ID]??null):null;$post=$row['post']??null;
        $out='<section class="aw-panel aw-teacher-profile" data-user-role="'.($teacher?'tutor':'student').'"><div class="aw-teacher-hero">'.self::avatar($user,$post,'hero').'<div><p class="aw-eyebrow">'.($teacher?'Анкета преподавателя':'Карточка ученика').'</p><h2>'.esc_html($row['name']??$user->display_name).'</h2><p class="aw-muted">'.esc_html($user->user_email).' · #'.(int)$user->ID.'</p><div class="aw-teaching-chips">'.AdminPanel::badge(get_user_meta($user->ID,'_tcs_suspended',true)?'suspended':'active',get_user_meta($user->ID,'_tcs_suspended',true)?'Доступ приостановлен':'Активен').($teacher?AdminPanel::badge($row['status']??'missing',Profiles::state((int)$user->ID)):'').'</div>';
        if($teacher){$out.=self::chips($row['languages']??[]);$rate=$post?Profiles::rate((int)$post->ID):'';$out.='<p class="aw-teacher-rate">'.esc_html($rate!==''?$rate.' USD':'Ставка не указана').($rate!==''?'<small> / 60 минут</small>':'').'</p>';}
        $out.='</div></div>';
        if($teacher&&$post){$values=$row['values'];$goals=array_intersect_key(LanguageProfiles::GOALS,array_flip($values['goals']));
            $out.='<div class="aw-teacher-bio">'.LanguageProfiles::settingsHtml((int)$post->ID).'<h3>О преподавателе и подходе к занятиям</h3><p>'.nl2br(esc_html($post->post_content?:'Описание ещё не добавлено.')).'</p><h3>Цели обучения</h3>'.self::chips(array_values($goals)).'<dl class="aw-facts"><div><dt>Образование</dt><dd>'.nl2br(esc_html((string)get_post_meta($post->ID,'_tcs_education',true)?:'Не указано')).'</dd></div><div><dt>Опыт преподавания, лет</dt><dd>'.esc_html(get_post_meta($post->ID,'_tcs_experience',true)===''?'Не указан':(string)get_post_meta($post->ID,'_tcs_experience',true)).'</dd></div></dl><h3>Сертификаты и квалификация</h3><p>'.nl2br(esc_html($values['certificates']?:'Сертификаты не указаны.')).'</p>';
            if(filter_var($values['certificate_url'],FILTER_VALIDATE_URL)&&str_starts_with($values['certificate_url'],'https://'))$out.='<p><a href="'.esc_url($values['certificate_url']).'" target="_blank" rel="noopener noreferrer">Открыть сертификат</a></p>';
            $video=LanguageProfiles::video($values['video']);if($video){$out.='<h3>Видеовизитка</h3>';if(isset($video['embed']))$out.='<iframe class="aw-teacher-video" src="'.esc_url($video['embed']).'" title="Видеовизитка преподавателя" loading="lazy" allow="encrypted-media; picture-in-picture" allowfullscreen></iframe>';else$out.='<a href="'.esc_url($video['url']).'" target="_blank" rel="noopener noreferrer">Смотреть видеовизитку</a>';}
            $out.='<div class="aw-actions">'.AdminPanel::link('profiles','Модерация анкеты',['id'=>(int)$post->ID,'status'=>'all'],'aw-button').($post->post_status==='publish'?'<a class="aw-button tm-secondary" href="'.esc_url(get_permalink($post)).'" target="_blank" rel="noopener noreferrer">Публичная анкета</a>':'').'</div></div>';
            if(!get_post_thumbnail_id($post->ID)&&TutorPhotos::demoIndex((int)$post->ID)!==null)$out.='<p class="aw-portrait-note">Демонстрационный портрет вымышленного преподавателя. Загруженная фотография имеет приоритет.</p>';
        }elseif($teacher)$out.='<p class="aw-muted">Анкета ещё не создана. Данные о преподавании появятся после её заполнения.</p>';
        $out.='</section>'.self::activity($user,$teacher);
        if($teacher)$out.='<details class="aw-section-disclosure aw-admin-schedule"><summary>Расписание преподавателя</summary><p class="aw-muted">Просмотр свободных часов и занятий. Нажмите на занятие, чтобы открыть его карточку.</p>'.Planner::widget('admin',(int)$user->ID).'</details>';
        return $out;
    }
    private static function activity(object $user,bool $teacher): string {
        global $wpdb;$b=Database::table('bookings');$id=(int)$user->ID;$column=$teacher?'tutor_id':'student_id';$other=$teacher?'student_id':'tutor_id';$period=self::period();$scope=$wpdb->prepare("$column=%d",$id);$where=$scope.self::range($period);
        $stats=$wpdb->get_row("SELECT SUM(booking_status='completed') AS completed,SUM(booking_status='cancelled') AS cancelled,SUM(booking_status='disputed') AS disputed,COUNT(DISTINCT CASE WHEN booking_status IN ('scheduled','completed','disputed') THEN $other END) AS people FROM $b WHERE $where");
        $people=$teacher?self::studentIds($id):self::tutorIdsForStudent($id);
        $args=['user'=>$id,'participant'=>$teacher?'tutor':'student']+self::lessonArgs($period);$out='<section class="aw-panel" id="aw-teaching-activity"><div class="aw-section-heading"><h2>'.($teacher?'Работа преподавателя':'Обучение ученика').'</h2></div>'.self::periodForm('users',['id'=>$id]+AdminPanel::userListContext()).'<div class="aw-stats aw-person-stats">';
        $out.=AdminPanel::stat('Проведено занятий',(string)(int)($stats->completed??0),$period['label'],AdminPanel::url('lessons',['status'=>'completed']+$args));
        $out.=AdminPanel::stat($teacher?'Учеников с занятиями':'Преподавателей',(string)count($people),'Зарегистрированные · без отменённых',AdminPanel::url('users',$teacher?['role'=>'tcs_student','teacher'=>$id,'activity'=>'learning']+self::periodArgs($period):['role'=>'tcs_tutor','student'=>$id]+self::periodArgs($period)));
        $out.=AdminPanel::stat('Отмены',(string)(int)($stats->cancelled??0),$period['label'],AdminPanel::url('lessons',['status'=>'cancelled']+$args));
        $out.=AdminPanel::stat('Спорные занятия',(string)(int)($stats->disputed??0),$period['label'],AdminPanel::url('lessons',['status'=>'disputed']+$args));$out.='</div>';
        if($teacher){$rating=Ratings::summaries([$id])[$id]??null;$out.='<p class="aw-teacher-rating">Рейтинг за всё время: <strong>'.($rating?esc_html(number_format($rating['average'],1,',','')).' / 5':'Нет оценок').'</strong>'.($rating?' · '.$rating['votes'].' оценок':'').'</p>';}
        $peopleSql=implode(',',$people)?:'0';$rows=$wpdb->get_results("SELECT $other AS person_id,COUNT(*) AS lessons,MAX(start_at) AS last_at FROM $b WHERE $where AND $other IN ($peopleSql) AND booking_status IN ('scheduled','completed','disputed') GROUP BY $other ORDER BY last_at DESC LIMIT 6");
        $out.='<h3>'.($teacher?'Ученики с занятиями за период':'Преподаватели за период').'</h3><div class="aw-related-people">';foreach($rows as$row){$person=get_userdata((int)$row->person_id);if(!$person)continue;$teacherRow=!$teacher?(self::catalogue()[$person->ID]??null):null;$out.='<a href="'.esc_url(AdminPanel::url('users',['id'=>$person->ID])).'"><strong>'.esc_html($person->display_name).'</strong><small>Занятий: '.(int)$row->lessons.($teacherRow?' · '.esc_html(implode(', ',$teacherRow['languages'])):'').'</small></a>';}
        if(!$rows)$out.='<p class="aw-muted">Занятий с участниками в этом периоде пока нет.</p>';$out.='</div>';
        $now=Database::now();$week=gmdate('Y-m-d H:i:s',time()+7*86400);$future=$wpdb->get_results($wpdb->prepare("SELECT * FROM $b WHERE $scope AND booking_status='scheduled' AND end_at>%s AND start_at<%s ORDER BY start_at LIMIT 6",$now,$week));
        $out.='<div class="aw-section-heading"><h3>Текущие и ближайшие 7 дней</h3>'.AdminPanel::link('lessons','Все ближайшие занятия',['user'=>$id,'participant'=>$teacher?'tutor':'student','status'=>'upcoming','window'=>'week'],'aw-text-link').'</div><div class="aw-upcoming-lessons">';
        foreach($future as$lesson){$person=get_userdata((int)$lesson->$other);$out.='<a href="'.esc_url(AdminPanel::url('lessons',['id'=>(int)$lesson->id])).'"><span>'.Calendar::time($lesson->start_at).' — '.Calendar::time($lesson->end_at).'</span><strong>'.esc_html($person?$person->display_name:'Участник удалён').'</strong><small>'.esc_html((string)$lesson->topic).'</small></a>';}
        if(!$future)$out.='<p class="aw-muted">На ближайшие семь дней занятий нет.</p>';
        return $out.'</div></section>';
    }
}

<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Ratings {
    // The booking row is locked by Schedule inside the same transaction.
    public static function save(object $booking,int $user): void {
        global $wpdb;
        if ($booking->booking_status!=='completed' || !$booking->completed_at || $booking->end_at>Database::now()) throw new \RuntimeException('Отзыв доступен после завершённого занятия.');
        if ($user!==(int)$booking->student_id || !Auth::role($user,'student')) throw new \RuntimeException('Отзыв о преподавателе оставляет ученик этого занятия.');
        $column='tutor_rating';
        $value=Auth::value('rating');
        if (!preg_match('/^[1-5]$/D',$value)) throw new \RuntimeException('Выберите целую оценку от 1 до 5.');
        if ($booking->$column!==null) throw new \RuntimeException('Вы уже оценили это занятие. Изменить оценку нельзя.');
        $review=sanitize_textarea_field(Auth::value('review'));
        if (preg_match_all('/./us',$review)>2000) throw new \RuntimeException('Текст отзыва — до 2000 символов.');
        $table=Database::table('bookings');
        $count=Database::query($wpdb->prepare("UPDATE $table SET $column=%d,review_text=%s,updated_at=%s WHERE id=%d AND booking_status='completed' AND $column IS NULL",(int)$value,$review,Database::now(),$booking->id));
        if ($count!==1) throw new \RuntimeException('Оценка уже сохранена или статус занятия изменился. Обновите страницу.');
    }

    public static function form(object $booking,bool $tutor): string {
        if ($tutor) return '<p>Оценка ученика: '.($booking->tutor_rating!==null?(int)$booking->tutor_rating.' из 5':'пока нет').'</p>';
        $mine=$booking->tutor_rating;$out='<div><h4>Отзыв о занятии</h4>';
        if ($mine!==null) return $out.'<p>Ваша оценка: '.(int)$mine.' из 5.</p>'.self::text($booking).'</div>';
        $id=(int)$booking->id;
        $out.='<form class="tcs-schedule" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_schedule"><input type="hidden" name="op" value="rate"><input type="hidden" name="booking" value="'.$id.'">'
            .wp_nonce_field('tcs_schedule_byn','nonce',false,false).'<label for="tcs-rating-'.$id.'">Оценить '.'преподавателя'.'</label> '
            .'<select id="tcs-rating-'.$id.'" name="rating" required><option value="">Выберите оценку</option>';
        foreach ([1=>'1 — Плохо',2=>'2 — Неудовлетворительно',3=>'3 — Удовлетворительно',4=>'4 — Хорошо',5=>'5 — Отлично'] as $value=>$label) {
            $out.='<option value="'.$value.'">'.esc_html($label).'</option>';
        }
        return $out.'</select><label>Текст отзыва — необязательно<textarea name="review" maxlength="2000" rows="4"></textarea></label><p>Текст виден 90 дней после завершения занятия; оценка сохраняется.</p><p>Оценку можно поставить один раз. После сохранения изменить её нельзя.</p><button>Сохранить оценку</button><p role="status" aria-live="polite"></p></form></div>';
    }

    public static function text(object $booking): string {
        if ($booking->booking_status!=='completed' || !$booking->completed_at || strtotime($booking->completed_at.' UTC')+90*86400<=time() || !$booking->review_text) return '';
        return '<p class="mv-review-text">'.nl2br(esc_html($booking->review_text)).'</p>';
    }
    public static function reviews(int $tutor): string {
        global $wpdb;$b=Database::table('bookings');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $b WHERE tutor_id=%d AND booking_status='completed' AND tutor_rating BETWEEN 1 AND 5 ORDER BY completed_at DESC LIMIT 20",$tutor));
        $out='<section class="mv-reviews"><h2>Отзывы учеников</h2>';
        if (!$rows) return $out.'<p>Пока нет отзывов. Они появятся после завершённых занятий.</p></section>';
        foreach ($rows as $row) {$student=get_userdata((int)$row->student_id);$out.='<article><p><strong>'.esc_html($student?$student->display_name:'Ученик').'</strong> · '.(int)$row->tutor_rating.' из 5</p>'.self::text($row).'</article>';}
        return $out.'</section>';
    }

    public static function summaries(array $tutors): array {
        global $wpdb;
        $tutors=array_values(array_unique(array_filter(array_map('absint',$tutors))));
        if (!$tutors) return [];
        $table=Database::table('bookings');
        $placeholders=implode(',',array_fill(0,count($tutors),'%d'));
        $rows=$wpdb->get_results($wpdb->prepare("SELECT tutor_id,AVG(tutor_rating) AS average,COUNT(*) AS votes FROM $table WHERE booking_status='completed' AND tutor_rating BETWEEN 1 AND 5 AND tutor_id IN ($placeholders) GROUP BY tutor_id",...$tutors));
        $result=[];
        foreach ($rows as $row) $result[(int)$row->tutor_id]=['average'=>(float)$row->average,'votes'=>(int)$row->votes];
        return $result;
    }

    public static function summary(?array $rating): string {
        if (!$rating || !$rating['votes']) return '<p>Рейтинг: пока нет оценок.</p>';
        return '<p>Рейтинг: <strong>'.esc_html(number_format($rating['average'],1,',','')).' из 5</strong> · Оценок: '.(int)$rating['votes'].'</p>';
    }
}

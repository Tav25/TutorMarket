<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Ratings {
    // The booking row is locked by Schedule inside the same transaction.
    public static function save(object $booking,int $user): void {
        global $wpdb;
        if ($booking->booking_status!=='completed' || $booking->end_at>Database::now()
            || ((!$booking->student_confirmed_at || !$booking->tutor_confirmed_at) && (!$booking->resolved_by || !$booking->resolved_at))) {
            throw new \RuntimeException('Оценка доступна только после проведения и подтверждения занятия обеими сторонами.');
        }
        if ($user===(int)$booking->student_id && Auth::role($user,'student')) $column='tutor_rating';
        elseif ($user===(int)$booking->tutor_id && Auth::role($user,'tutor')) $column='student_rating';
        else throw new \RuntimeException('Вы не можете оценить это занятие.');
        $value=Auth::value('rating');
        if (!preg_match('/^[1-5]$/D',$value)) throw new \RuntimeException('Выберите целую оценку от 1 до 5.');
        if ($booking->$column!==null) throw new \RuntimeException('Вы уже оценили это занятие. Изменить оценку нельзя.');
        $table=Database::table('bookings');
        $count=Database::query($wpdb->prepare("UPDATE $table SET $column=%d,updated_at=%s WHERE id=%d AND booking_status='completed' AND $column IS NULL",(int)$value,Database::now(),$booking->id));
        if ($count!==1) throw new \RuntimeException('Оценка уже сохранена или статус занятия изменился. Обновите страницу.');
    }

    public static function form(object $booking,bool $tutor): string {
        $mine=$tutor?$booking->student_rating:$booking->tutor_rating;
        $received=$tutor?$booking->tutor_rating:$booking->student_rating;
        $out='<div><h4>Оценка занятия</h4>';
        if ($received!==null) $out.='<p>Ваша оценка от '.($tutor?'ученика':'репетитора').': '.(int)$received.' из 5.</p>';
        if ($mine!==null) return $out.'<p>Вы оценили '.($tutor?'ученика':'репетитора').': '.(int)$mine.' из 5.</p></div>';
        $id=(int)$booking->id;
        $out.='<form class="tcs-schedule" method="post" action="'.esc_url(wp_make_link_relative(admin_url('admin-ajax.php'))).'">'
            .'<input type="hidden" name="action" value="tcs_schedule"><input type="hidden" name="op" value="rate"><input type="hidden" name="booking" value="'.$id.'">'
            .wp_nonce_field('tcs_schedule','nonce',false,false).'<label for="tcs-rating-'.$id.'">Оценить '.($tutor?'ученика':'репетитора').'</label> '
            .'<select id="tcs-rating-'.$id.'" name="rating" required><option value="">Выберите оценку</option>';
        foreach ([1=>'1 — Плохо',2=>'2 — Неудовлетворительно',3=>'3 — Удовлетворительно',4=>'4 — Хорошо',5=>'5 — Отлично'] as $value=>$label) {
            $out.='<option value="'.$value.'">'.esc_html($label).'</option>';
        }
        return $out.'</select><p>Оценку можно поставить один раз. После сохранения изменить её нельзя.</p><button>Сохранить оценку</button><p role="status" aria-live="polite"></p></form></div>';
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

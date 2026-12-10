<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

/** Private WordPress records; no new financial schema or public content. */
final class AdminHistory {
    public const TYPE='mv_admin_event';
    public const ACTIONS=['approve'=>'Анкета опубликована','reject'=>'Анкета отклонена / снята','grant_manager'=>'Выданы права администратора','revoke_manager'=>'Сняты права администратора','suspend'=>'Доступ приостановлен','restore'=>'Доступ восстановлен','resolve_refund'=>'Спор: возврат ученику','resolve_complete'=>'Спор: выплата преподавателю','reverse'=>'Исправлено начисление'];
    public static function hooks(): void {
        add_action('init',static function(){register_post_type(self::TYPE,['public'=>false,'show_ui'=>false,'show_in_rest'=>false,'exclude_from_search'=>true,'rewrite'=>false,'supports'=>[]]);},1);
    }
    public static function record(string $action,string $object,int $id,string $reason='',array $data=[]): void {
        if(!AdminPanel::allowed()||!isset(self::ACTIONS[$action]))throw new \RuntimeException('Недопустимая запись административного журнала.');
        $label=match($object){'user'=>'Пользователь','profile'=>'Анкета','booking'=>'Занятие',default=>'Объект'};
        $name=$object==='user'?(get_userdata($id)?->display_name??''):($object==='profile'?(get_post($id)?->post_title??''):'');
        $payload=['action'=>$action,'object'=>$object,'id'=>$id,'reason'=>sanitize_textarea_field($reason),'data'=>$data];
        $event=wp_insert_post(wp_slash(['post_type'=>self::TYPE,'post_status'=>'private','post_author'=>get_current_user_id(),'post_title'=>self::ACTIONS[$action].' · '.$label.' #'.$id.($name!==''?' · '.$name:''),'post_excerpt'=>sanitize_textarea_field($reason),'post_content'=>wp_json_encode($payload),'post_date_gmt'=>Database::now(),'meta_input'=>['_mv_admin_action'=>$action,'_mv_admin_object'=>$object,'_mv_admin_object_id'=>$id]]),true);
        if(is_wp_error($event)||!$event)throw new \RuntimeException('Не удалось записать административное действие.');
    }
}

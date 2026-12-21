<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Dashboard {
    public static function allowed(int $user,string $role): bool {
        return $user===get_current_user_id() && Auth::role($user,$role);
    }
    public static function link(string $role,string $tab,array $args=[]): string {
        return add_query_arg(array_merge([$role.'_tab'=>$tab],$args),home_url('/dashboard/'));
    }
    public static function icon(string $name): string {
        if ($name==='messages') return '<span class="mv-msg-nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H5l1.8-3.1A7.5 7.5 0 1 1 20 11.5Z"/><path d="M9 10h7M9 13h5"/></svg></span>';
        if (!in_array($name,['brand','overview','schedule','lessons','finance','profile','site','catalog','logout'],true)) return '';
        return '<img class="tcs-icon" src="'.esc_url(plugins_url('assets/icon-'.$name.'.png',dirname(__DIR__).'/tutor-core-system.php')).'" width="20" height="20" alt="" aria-hidden="true">';
    }
    public static function frame(int $user,string $role,array $tabs,string $tab,string $body): string {
        if (!self::allowed($user,$role)) return '<p>Нет доступа к кабинету.</p>';
        $account=get_userdata($user);$name=$account->display_name;$photo='';
        if ($role==='tutor') {
            $data=Profiles::values($user);$name=$data['title']?:$name;
            if ($data['photo_id']) $photo=wp_get_attachment_image($data['photo_id'],'thumbnail',false,['alt'=>'','class'=>'tcs-cabinet-avatar']);
        }
        $initial=preg_match('/[\p{L}\p{N}]/u',$name,$m)?mb_strtoupper($m[0],'UTF-8'):'М';
        $out='<style>'.file_get_contents(dirname(__DIR__).'/assets/tutor-dashboard.css').'</style><div class="tcs-tutor-shell mv-'.$role.'-shell"><aside class="tcs-tutor-sidebar">'
            .'<a class="tcs-workspace-brand" href="'.esc_url(self::link($role,'overview')).'">'.self::icon('brand').'<span>ЛингВокс</span></a>'
            .'<div class="tcs-tutor-identity">'.($photo?:'<span class="tcs-cabinet-initial" aria-hidden="true">'.esc_html($initial).'</span>').'<div><strong>'.esc_html($name).'</strong><small>'.($role==='student'?'Кабинет ученика':'Кабинет репетитора').'</small></div></div><nav aria-label="Разделы личного кабинета">';
        foreach ($tabs as $key=>$label) $out.='<a href="'.esc_url(self::link($role,$key)).'" '.($key===$tab?'aria-current="page"':'').'>'.self::icon($key==='packages'?'lessons':$key) .'<span>'.esc_html($label).'</span>'.($key==='messages'?'<span data-mv-unread class="mv-msg-count" hidden></span>':'').'</a>';
        $out.='</nav><div class="tcs-sidebar-bottom"><a href="'.esc_url(home_url('/')).'">'.self::icon('site').'<span>На сайт</span></a><a href="'.esc_url(home_url('/tutors/')).'">'.self::icon('catalog').'<span>Выбрать преподавателя</span></a><a href="'.esc_url(wp_logout_url(home_url('/login/'))).'">'.self::icon('logout').'<span>Выйти</span></a><small>ЛингВокс '.esc_html(VERSION).'</small></div></aside><div class="tcs-tutor-content" id="tcs-workspace-content"><header class="tcs-workspace-top"><h1>'.esc_html($tabs[$tab]).'</h1><span data-local-zone>Время UTC</span></header>';
        return $out.$body.'</div></div>'.Calendar::script().(class_exists(Messenger::class)&&Messenger::role($user)!==''?Messenger::assets():'');
    }
    public static function summary(int $user,string $role): array {
        if (!self::allowed($user,$role)) return [];
        global $wpdb;$w=Database::table('wallets');$b=Database::table('bookings');$p=Database::table('packages');$column=$role==='student'?'student_id':'tutor_id';
        $available=$wpdb->get_var($wpdb->prepare("SELECT balance_cents FROM $w WHERE user_id=%d",$user));
        $held=$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE $column=%d AND payment_status='held' AND booking_status IN ('scheduled','disputed')",$user));
        $disputed=$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(price_cents),0) FROM $b WHERE $column=%d AND payment_status='held' AND booking_status='disputed'",$user));
        $packages=$role==='student'?$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(remaining_units*unit_cents),0) FROM $p WHERE student_id=%d AND remaining_units>0",$user)):'0.00';
        return ['available'=>Wallet::money((int)$available),'held'=>Wallet::money((int)$held),'disputed'=>Wallet::money((int)$disputed),'packages'=>Wallet::money((int)$packages)];
    }
    public static function stats(array $items): string {
        $out='<div class="tcs-stats">';
        foreach ($items as [$label,$value,$hint]) $out.='<article class="tcs-stat"><p>'.esc_html($label).'</p><strong>'.esc_html($value).'</strong><small>'.esc_html($hint).'</small></article>';
        return $out.'</div>';
    }
    public static function date(string $value): string {
        return Calendar::time($value);
    }
    public static function contacts(int $tutor): string {
        $out='';$links=get_user_meta($tutor,'_tcs_meetings',true);
        foreach (['google_meet'=>'Google Meet','zoom'=>'Zoom','telegram'=>'Telegram'] as $key=>$label) {
            $value=is_array($links)?(string)($links[$key]??''):'';
            if ($value!=='' && Profiles::validMeeting($key,$value)) $out.='<a class="mv-meeting-link" href="'.esc_url($value).'" target="_blank" rel="noopener noreferrer">Открыть '.esc_html($label).' →</a>';
        }
        return $out;
    }
}

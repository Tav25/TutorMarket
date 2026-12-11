<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class TutorPhotos {
    public const MAX_BYTES=2097152;
    public static function hooks(): void {
        add_action('wp_ajax_tcs_profile_photo',[self::class,'upload']);
        add_action('wp_ajax_nopriv_tcs_profile_photo',static function(){wp_send_json_error(['message'=>'Войдите под аккаунтом репетитора.'],401);});
    }
    public static function owns(int $photo,int $user,int $profile=0): bool {
        if (!$photo) return true;
        $post=get_post($photo);
        if (!$post || $post->post_type!=='attachment' || !wp_attachment_is_image($photo)) return false;
        if ($profile && (int)get_post_field('post_author',$profile)===$user && (int)get_post_thumbnail_id($profile)===$photo) return true;
        return (int)$post->post_author===$user && (int)get_post_meta($photo,'_tcs_tutor_photo_owner',true)===$user;
    }
    // Source validation is separate so it can also be exercised with local fixtures.
    public static function validate(array $file): void {
        if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new \RuntimeException('Файл не загружен. Выберите изображение до 2 МБ.');
        $path=$file['tmp_name']??'';
        if (!is_string($path) || !is_readable($path) || !is_file($path)) throw new \RuntimeException('Не удалось прочитать фотографию.');
        $size=filesize($path);
        if (!$size || $size>self::MAX_BYTES) throw new \RuntimeException('Размер фотографии должен быть не больше 2 МБ.');
        $mimes=['jpg|jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
        $type=wp_check_filetype_and_ext($path,(string)($file['name']??''),$mimes);
        $mime=wp_get_image_mime($path);
        if (empty($type['ext']) || empty($type['type']) || !in_array($mime,$mimes,true) || $type['type']!==$mime) throw new \RuntimeException('Подойдёт настоящее изображение JPG, PNG или WebP. SVG и другие файлы не принимаются.');
        $image=wp_getimagesize($path);
        if (!$image || min($image[0],$image[1])<200 || max($image[0],$image[1])>3000) throw new \RuntimeException('Размер изображения: от 200×200 до 3000×3000 пикселей.');
    }
    public static function demoIndex(int $profile): ?int {
        $post=get_post($profile);if(!$post || get_post_meta($profile,'_tcs_demo_batch',true)!=='tm-demo-v1')return null;
        $user=get_userdata((int)$post->post_author);
        if(!$user || get_user_meta($user->ID,'_tcs_demo_batch',true)!=='tm-demo-v1' || !preg_match('/^tm_demo_tutor_(0[1-9]|1[0-2])$/D',$user->user_login,$match))return null;
        return (int)$match[1]-1;
    }
    public static function demoHtml(int $profile,string $class): string {
        $index=self::demoIndex($profile);if($index===null)return '';
        $x=($index%4)*100/3;$y=intdiv($index,4)*50;
        $asset=$index===0?'assets/elena-sokolova-blonde.png':'assets/demo-tutors.png';
        $size=$index===0?'cover':'400% 300%';
        $position=$index===0?'center':$x.'% '.$y.'%';
        $style='display:inline-block;width:var(--mv-portrait-size,96px);height:var(--mv-portrait-size,96px);flex-shrink:0;background-image:url('.plugins_url($asset,dirname(__DIR__).'/tutor-core-system.php').');background-size:'.$size.';background-position:'.$position.';background-repeat:no-repeat;';
        return '<span class="'.esc_attr($class).' mv-demo-portrait" role="img" aria-label="'.esc_attr('Демонстрационный портрет: '.get_post_field('post_title',$profile)).'" style="'.esc_attr($style).'"></span>';
    }
    public static function upload(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_send_json_error(['message'=>'Используйте загрузку фотографии в анкете.'],405);
        if (!Auth::role(get_current_user_id(),'tutor') || !check_ajax_referer('tcs_profile_photo','nonce',false)) wp_send_json_error(['message'=>'Нет доступа. Войдите репетитором и обновите страницу.'],403);
        $temps=[];$photo=0;
        try {
            $file=$_FILES['photo']??[];
            if (!is_array($file) || !is_string($file['tmp_name']??null) || !is_uploaded_file($file['tmp_name'])) throw new \RuntimeException('Выберите файл фотографии через форму.');
            require_once ABSPATH.'wp-admin/includes/file.php';
            require_once ABSPATH.'wp-admin/includes/media.php';
            require_once ABSPATH.'wp-admin/includes/image.php';
            self::validate($file);
            $editor=wp_get_image_editor($file['tmp_name']);
            if (is_wp_error($editor)) throw new \RuntimeException('Не удалось обработать изображение. Попробуйте другое фото.');
            if (method_exists($editor,'maybe_exif_rotate')) $editor->maybe_exif_rotate();
            $dimensions=$editor->get_size();
            $edge=min(600,(int)$dimensions['width'],(int)$dimensions['height']);
            $resized=$editor->resize($edge,$edge,true);
            if (is_wp_error($resized)) throw new \RuntimeException('Не удалось подготовить квадратную фотографию.');
            $editor->set_quality(85);
            $temp=wp_tempnam('tutor-photo.jpg');$temps[]=$temp;
            $saved=$editor->save($temp,'image/jpeg');
            if (is_wp_error($saved)) throw new \RuntimeException('Не удалось сохранить обработанное фото.');
            $temps[]=$saved['path'];
            $user=get_current_user_id();
            $photo=media_handle_sideload(['name'=>'tutor-'.$user.'.jpg','tmp_name'=>$saved['path'],'error'=>UPLOAD_ERR_OK,'size'=>filesize($saved['path'])],0,'Фотография репетитора',['post_author'=>$user]);
            if (is_wp_error($photo)) {$photo=0;throw new \RuntimeException('Не удалось загрузить фото. Проверьте свободное место и настройки загрузок WordPress.');}
            update_post_meta($photo,'_tcs_tutor_photo_owner',$user);
            $url=wp_get_attachment_image_url($photo,'medium');
            if (!$url || !self::owns((int)$photo,$user)) throw new \RuntimeException('Не удалось подготовить фотографию для анкеты.');
        } catch (\Throwable $e) {
            if ($photo) wp_delete_attachment((int)$photo,true);
            $failed=true;$message=$e instanceof \RuntimeException?$e->getMessage():'Не удалось обработать фотографию. Попробуйте другой файл.';
        } finally {
            foreach (array_unique($temps) as $temp) if ($temp && is_file($temp)) wp_delete_file($temp);
        }
        if (!empty($failed)) wp_send_json_error(['message'=>$message],422);
        wp_send_json_success(['id'=>(int)$photo,'url'=>$url,'message'=>'Фото загружено. Сохраните изменения анкеты.']);
    }
}

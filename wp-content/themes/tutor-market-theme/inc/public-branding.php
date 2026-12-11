<?php
defined('ABSPATH') || exit;

// Presentation only: keep the saved site name, database and internal identifiers.
function tm_design_public_brand(string $text): string {
    return str_replace(['MarleVox','MARLEVOX','Marlevox'],'ЛингВокс',$text);
}
add_filter('bloginfo',static function($value,$show) {
    return !is_admin() && in_array($show,['name','description'],true)?tm_design_public_brand($value):$value;
},10,2);
add_filter('document_title_parts',static function($parts) {
    foreach ($parts as $key=>$part) $parts[$key]=tm_design_public_brand($part);
    return $parts;
});
// Render saved page text with the public name without rewriting posts or URLs.
function tm_design_public_brand_html(string $html): string {
    if (is_admin()) return $html;
    $tokens=wp_html_split($html);$skip=false;
    foreach ($tokens as &$token) {
        if (str_starts_with($token,'<')) {
            if (preg_match('~^<(script|style|textarea)\b~i',$token)) $skip=true;
            elseif (preg_match('~^</(script|style|textarea)\b~i',$token)) $skip=false;
        } elseif (!$skip) $token=tm_design_public_brand($token);
    }
    unset($token);
    return implode('',$tokens);
}
add_filter('the_content','tm_design_public_brand_html',99);
add_filter('the_excerpt','tm_design_public_brand_html',99);
add_filter('the_title',static function($title) {return is_admin()?$title:tm_design_public_brand($title);},99);

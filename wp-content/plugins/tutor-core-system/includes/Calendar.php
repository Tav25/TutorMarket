<?php
namespace TutorMarket;
defined('ABSPATH') || exit;

final class Calendar {
    public static function parseStart(string $value): string {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$value) throw new \RuntimeException('Укажите корректное местное время и обновите страницу.');
        if ($date->getTimestamp()<=time()) throw new \RuntimeException('Выберите время в будущем.');
        return $date->format('Y-m-d H:i:s');
    }
    public static function time(string $value): string {
        $utc=(new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        return '<time data-local-time datetime="'.esc_attr($utc).'">'.esc_html(str_replace('T',' ',substr($utc,0,16))).' UTC</time>';
    }
    public static function script(): string {
        return '<script src="'.esc_url(plugins_url('assets/calendar.js',dirname(__DIR__).'/tutor-core-system.php')).'?v='.VERSION.'"></script>';
    }
}

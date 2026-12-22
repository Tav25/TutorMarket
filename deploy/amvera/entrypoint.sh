#!/bin/sh
set -eu

if [ "${1:-}" = 'apache2-marlevox' ] || [ "${1:-}" = 'apache2-foreground' ]; then
    # Only the two Git-managed directories are replaced. Uploads and other plugins stay intact.
    source_root=/usr/src/wordpress/wp-content
    web_root=/var/www/html/wp-content
    test -f "$source_root/plugins/tutor-core-system/tutor-core-system.php"
    test -f "$source_root/themes/tutor-market-theme/style.css"
    mkdir -p "$web_root/plugins" "$web_root/themes" "$web_root/uploads"
    for managed in plugins/tutor-core-system themes/tutor-market-theme; do
        rm -rf "$web_root/$managed"
        cp -a "$source_root/$managed" "$web_root/$managed"
    done
    chown www-data:www-data "$web_root/uploads"
fi

# Retain the official image's database configuration, initial core copy and Apache setup.
if [ "${1:-}" = 'apache2-marlevox' ]; then
    export MARLEVOX_BACKGROUND_CRON=1
fi
exec docker-entrypoint.sh "$@"

#!/bin/sh
set -eu

# The WordPress entrypoint has prepared the web root and wp-config.php.
# Run due jobs over CLI, without taking an Apache worker or a public HTTP connection.
(
    while sleep 60; do
        if [ -f /var/www/html/wp-config.php ]; then
            if ! nice -n 10 timeout -k 10s 600s runuser -u www-data -- php /var/www/html/wp-cron.php; then
                echo 'MarleVox: scheduled WordPress jobs did not finish normally.' >&2
            fi
        fi
    done
) &
echo 'MarleVox: WordPress scheduler started (CLI, every 60 seconds).'

exec apache2-foreground "$@"

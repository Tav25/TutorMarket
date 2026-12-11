#!/bin/sh
# Execute only as root in a disposable PHP container with an empty /var/www/html.
set -eu
[ "${MV_DEPLOY_TEST_ALLOW_FIXTURES:-}" = '1' ] || { echo 'Disposable container opt-in required.' >&2; exit 2; }
[ "$(id -u)" = '0' ] || exit 2
[ ! -e /usr/src/wordpress ] || { echo 'Existing source tree; refusing fixtures.' >&2; exit 2; }
[ -z "$(find /var/www/html -mindepth 1 -maxdepth 1 -print -quit)" ] || { echo 'Existing site; refusing fixtures.' >&2; exit 2; }
test_root=$(mktemp -d)
cleanup() { rm -rf /usr/src/wordpress /var/www/html/wp-content "$test_root"; }
trap cleanup EXIT HUP INT TERM
mkdir -p /usr/src/wordpress/wp-content/plugins/tutor-core-system /usr/src/wordpress/wp-content/themes/tutor-market-theme /var/www/html/wp-content/uploads /var/www/html/wp-content/plugins/other-plugin "$test_root/bin"
printf 'v1\n' > /usr/src/wordpress/wp-content/plugins/tutor-core-system/tutor-core-system.php
printf 'old asset\n' > /usr/src/wordpress/wp-content/plugins/tutor-core-system/old.js
printf 'theme v1\n' > /usr/src/wordpress/wp-content/themes/tutor-market-theme/style.css
printf 'user photo\n' > /var/www/html/wp-content/uploads/portrait.jpg
printf 'other plugin\n' > /var/www/html/wp-content/plugins/other-plugin/data.txt
cat > "$test_root/bin/docker-entrypoint.sh" <<'STUB'
#!/bin/sh
printf '%s\n' "$*" > "$MV_TEST_CAPTURE"
STUB
chmod 755 "$test_root/bin/docker-entrypoint.sh"
export PATH="$test_root/bin:$PATH" MV_TEST_CAPTURE="$test_root/called"
sh /app/deploy/amvera/entrypoint.sh apache2-foreground
cmp /usr/src/wordpress/wp-content/plugins/tutor-core-system/tutor-core-system.php /var/www/html/wp-content/plugins/tutor-core-system/tutor-core-system.php
grep -qx 'apache2-foreground' "$MV_TEST_CAPTURE"
echo 'PASS: Git-managed code copied and official entrypoint receives Apache command'
printf 'v2\n' > /usr/src/wordpress/wp-content/plugins/tutor-core-system/tutor-core-system.php
rm /usr/src/wordpress/wp-content/plugins/tutor-core-system/old.js
printf 'theme v2\n' > /usr/src/wordpress/wp-content/themes/tutor-market-theme/style.css
sh /app/deploy/amvera/entrypoint.sh apache2-foreground
grep -qx 'v2' /var/www/html/wp-content/plugins/tutor-core-system/tutor-core-system.php
grep -qx 'theme v2' /var/www/html/wp-content/themes/tutor-market-theme/style.css
test ! -e /var/www/html/wp-content/plugins/tutor-core-system/old.js
grep -qx 'user photo' /var/www/html/wp-content/uploads/portrait.jpg
grep -qx 'other plugin' /var/www/html/wp-content/plugins/other-plugin/data.txt
echo 'PASS: update removes stale managed files and preserves uploads and unrelated plugins'
mv /usr/src/wordpress/wp-content/plugins/tutor-core-system/tutor-core-system.php "$test_root/main.php"
if sh /app/deploy/amvera/entrypoint.sh apache2-foreground; then echo 'Missing source was accepted' >&2; exit 1; fi
grep -qx 'v2' /var/www/html/wp-content/plugins/tutor-core-system/tutor-core-system.php
echo 'PASS: incomplete source fails before changing the site'
sh /app/deploy/amvera/entrypoint.sh php --version
grep -qx 'php --version' "$MV_TEST_CAPTURE"
echo 'PASS: non-server commands pass through without touching the site'
echo 'ALL DEPLOYMENT COPY CHECKS PASSED'

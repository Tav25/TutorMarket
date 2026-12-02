# Run from any directory; does not delete containers, volumes or data.
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')
docker compose up -d
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
docker compose exec -T wordpress sh -c 'find /var/www/html/wp-content/plugins/tutor-core-system -name "*.php" -print0 | xargs -0 -r -n1 php -l'
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
docker compose exec -T wordpress php /var/www/html/wp-content/plugins/tutor-core-system/tests/installation.php --activate
exit $LASTEXITCODE

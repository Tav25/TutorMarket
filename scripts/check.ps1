# Run from any directory; preserve the WordPress and database volumes.
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')
$testPath = '/var/www/html/wp-content/plugins/tutor-core-system/tests'
docker compose up -d
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
docker compose exec -T wordpress php "$testPath/lint.php"
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
# Separate processes: activation after init cannot register shortcodes for that same request.
docker compose exec -T wordpress php "$testPath/installation.php" --activate
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
docker compose exec -T wordpress php "$testPath/installation.php" --repair-pages
exit $LASTEXITCODE

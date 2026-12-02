# Read-only local performance checks. No restart, cache clearing or database changes.
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')
$ids = @(docker compose ps -q)
if ($LASTEXITCODE -ne 0 -or $ids.Count -eq 0) { throw 'Docker Compose containers not running.' }
docker stats --no-stream $ids
if ($LASTEXITCODE -ne 0) { Write-Warning 'Docker stats unavailable.' }
$port = docker compose port wordpress 80
if ($LASTEXITCODE -ne 0 -or $port -notmatch ':(\d+)$') { throw 'Cannot determine WordPress port.' }
$base = "http://127.0.0.1:$($Matches[1])"
Write-Host "`n=== Windows -> Docker HTTP (seconds) ==="
foreach ($path in @('/','/login/','/tutors/')) {
  for ($i=1; $i -le 2; $i++) {
    curl.exe --noproxy '*' -sS -o NUL --connect-timeout 4 --max-time 12 -w "$path #${i}: HTTP %{http_code} connect=%{time_connect} TTFB=%{time_starttransfer} total=%{time_total}`n" "$base$path"
    if ($LASTEXITCODE -ne 0) { Write-Warning "HTTP request failed: $path" }
  }
}
Write-Host "`n=== Inside WordPress container ==="
docker compose exec -T wordpress php /var/www/html/wp-content/themes/tutor-market-theme/tools/performance.php
exit $LASTEXITCODE

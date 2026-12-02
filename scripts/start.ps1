$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')
if (!(Test-Path '.env')) {
  $a = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
  $b = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
  @("DB_PASSWORD=$a","DB_ROOT_PASSWORD=$b","WP_PORT=8080") | Set-Content -Encoding ascii '.env'
}
docker compose config --quiet
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
docker compose up -d
exit $LASTEXITCODE

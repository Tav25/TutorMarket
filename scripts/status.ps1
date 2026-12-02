Set-Location (Join-Path $PSScriptRoot '..')
docker compose ps
exit $LASTEXITCODE

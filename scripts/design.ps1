[CmdletBinding()]
param([switch]$Restore)
# Run after git pull on design. Back up the shared database before changing the theme.
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')
docker compose up -d
if ($LASTEXITCODE -ne 0) { throw 'Docker Compose не запустился.' }
$backupFolder = Join-Path (Get-Location) 'backups'
New-Item -ItemType Directory -Force -Path $backupFolder | Out-Null
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$dumpName = "tutormarket-before-design-$stamp.sql"
$backupPath = Join-Path $backupFolder $dumpName
# Password assignment is expanded in the container; it is not printed or passed in argv.
$dumpCommand = 'MYSQL_PWD=$MYSQL_PASSWORD exec mysqldump --user=tutormarket --single-transaction --set-gtid-purged=OFF --no-tablespaces --result-file=/tmp/' + $dumpName + ' tutormarket'
docker compose exec -T db sh -c $dumpCommand
if ($LASTEXITCODE -ne 0) { throw 'Резервная копия не создана. Тема не переключена.' }
docker compose cp "db:/tmp/$dumpName" $backupPath
if ($LASTEXITCODE -ne 0 -or !(Test-Path $backupPath) -or (Get-Item $backupPath).Length -eq 0) { throw 'Не удалось сохранить резервную копию. Тема не переключена.' }
docker compose exec -T db rm -f "/tmp/$dumpName"
Write-Host "Резервная копия: $backupPath"
$tool = '/var/www/html/wp-content/themes/tutor-market-theme/tools/activate.php'
if ($Restore) {
    docker compose exec -T wordpress php $tool --restore
    if ($LASTEXITCODE -ne 0) { throw 'Не удалось вернуть прежнюю тему.' }
    exit 0
}
docker compose exec -T wordpress php $tool --switch
if ($LASTEXITCODE -ne 0) { throw 'Не удалось активировать тему.' }
# A fresh PHP process loads the selected theme and the normal after_switch_theme hook.
docker compose exec -T wordpress php $tool --seed
if ($LASTEXITCODE -ne 0) { throw 'Проверьте отчёт импорта материалов выше.' }
Write-Host 'Готово. Откройте http://127.0.0.1:8080/'

[CmdletBinding()]
param(
    [string]$ContainerName,
    [string]$OutputDirectory = (Join-Path $env:LOCALAPPDATA 'MarleVox\Exports')
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0

function Invoke-Docker {
    param([string[]]$Arguments)
    $result = & docker @Arguments
    if ($LASTEXITCODE -ne 0) { throw "Docker command failed (exit $LASTEXITCODE): $($Arguments[0])" }
    return $result
}

function Get-ContainerInfo([string]$Id) {
    return @(((Invoke-Docker @('inspect','--type','container',$Id)) -join "`n") | ConvertFrom-Json)[0]
}

function Get-EnvMap($Info) {
    $map = @{}
    foreach ($entry in $Info.Config.Env) {
        $eq = $entry.IndexOf('=')
        if ($eq -gt 0) { $map[$entry.Substring(0,$eq)] = $entry.Substring($eq+1) }
    }
    return $map
}

function Write-ShellFile([string]$Path,[string]$Content) {
    [IO.File]::WriteAllText($Path,($Content -replace "`r`n","`n") + "`n",(New-Object System.Text.UTF8Encoding($false)))
}

$staging = $null; $wp = $null; $db = $null; $archive = $null; $finished = $false
$nonce = [Guid]::NewGuid().ToString('N')
$remote = "/tmp/marlevox-export-$nonce"
try {
    foreach ($program in @('docker','tar.exe')) {
        if (!(Get-Command $program -ErrorAction SilentlyContinue)) { throw "$program is required. Start Docker Desktop and use Windows 10/11." }
    }
    $repo = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '..')).FullName
    $output = [IO.Path]::GetFullPath($OutputDirectory)
    if ($output.TrimEnd('\') -ieq $repo.TrimEnd('\') -or $output.StartsWith($repo.TrimEnd('\')+'\',[StringComparison]::OrdinalIgnoreCase)) {
        throw 'Export outside the Git checkout: the archive contains private database contents.'
    }
    Write-Host '[1/5] Finding the running MarleVox WordPress and its MySQL container...'
    $ids = if ($ContainerName) { @($ContainerName) } else { @(Invoke-Docker @('ps','-q','--filter','label=com.docker.compose.service=wordpress')) }
    $candidates = @()
    foreach ($id in $ids) {
        $info = Get-ContainerInfo $id
        $plugin = @($info.Mounts | Where-Object { $_.Destination -eq '/var/www/html/wp-content/plugins/tutor-core-system' })
        $theme = @($info.Mounts | Where-Object { $_.Destination -eq '/var/www/html/wp-content/themes/tutor-market-theme' })
        if ($info.State.Running -and $plugin.Count -eq 1 -and $theme.Count -eq 1) { $candidates += $info }
    }
    if ($candidates.Count -ne 1) { throw 'Expected exactly one running MarleVox WordPress. Use -ContainerName if several exist.' }
    $wp = $candidates[0]
    $project = $wp.Config.Labels.'com.docker.compose.project'
    if (!$project) { throw 'WordPress must belong to a Compose project.' }
    $dbIds = @(Invoke-Docker @('ps','-q','--filter',"label=com.docker.compose.project=$project",'--filter','label=com.docker.compose.service=db'))
    if ($dbIds.Count -ne 1) { throw 'Expected exactly one running db service in the same Compose project.' }
    $db = Get-ContainerInfo $dbIds[0]
    $wpEnv = Get-EnvMap $wp; $dbEnv = Get-EnvMap $db
    if ($wpEnv['WORDPRESS_DB_HOST'] -notin @('db','db:3306') -or !$wpEnv['WORDPRESS_DB_NAME'] -or
        $wpEnv['WORDPRESS_DB_NAME'] -cne $dbEnv['MYSQL_DATABASE'] -or !$dbEnv['MYSQL_ROOT_PASSWORD'] -or
        !$wpEnv['WORDPRESS_DB_USER'] -or $wpEnv['WORDPRESS_DB_USER'] -cne $dbEnv['MYSQL_USER']) {
        throw 'WordPress database configuration does not match the discovered local MySQL service.'
    }
    $wpEnv.Clear(); $dbEnv.Clear()
    Write-Host "Compose project: $project"
    Write-Host 'Pause any edits, messages or bookings until the export is complete for a consistent media/database snapshot.'
    $null = New-Item -ItemType Directory -Force -Path $output
    $name = 'MarleVox-local-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + $nonce.Substring(0,8)
    $staging = Join-Path $output ($name+'.partial')
    $null = New-Item -ItemType Directory -Path $staging
    $archive = Join-Path $output ($name+'.tar.gz')
    $dumpTool = Join-Path $staging 'dump.sh'; $mediaTool = Join-Path $staging 'media.sh'
    Write-ShellFile $dumpTool @'
set -eu
umask 077
export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
mysql --user=root --batch --skip-column-names "$MYSQL_DATABASE" -e 'SELECT 1' >/dev/null
mysqldump --user=root --single-transaction --quick --hex-blob --default-character-set=utf8mb4 --no-tablespaces --set-gtid-purged=OFF --routines --events --triggers "$MYSQL_DATABASE" > "$1"
'@
    Write-ShellFile $mediaTool @'
set -eu
umask 077
if [ -d /var/www/html/wp-content/uploads ]; then
    tar -czf "$1" -C /var/www/html/wp-content/uploads .
else
    tar -czf "$1" --files-from /dev/null
fi
tar -tzf "$1" >/dev/null
'@
    Write-Host '[2/5] Exporting the full application database (read-only MySQL dump)...'
    Invoke-Docker @('cp',$dumpTool,"$($db.Id):$remote-dump.sh") | Out-Null
    Invoke-Docker @('exec',$db.Id,'sh',"$remote-dump.sh","$remote-database.sql") | Out-Null
    $sql = Join-Path $staging 'database.sql'
    Invoke-Docker @('cp',"$($db.Id):$remote-database.sql",$sql) | Out-Null
    if ((Get-Item -LiteralPath $sql).Length -lt 100 -or ((Get-Content -LiteralPath $sql -Tail 6) -join "`n") -notmatch '-- Dump completed on') { throw 'SQL dump is missing or incomplete.' }
    Write-Host '[3/5] Exporting WordPress uploads...'
    Invoke-Docker @('cp',$mediaTool,"$($wp.Id):$remote-media.sh") | Out-Null
    Invoke-Docker @('exec',$wp.Id,'sh',"$remote-media.sh","$remote-uploads.tar.gz") | Out-Null
    $uploads = Join-Path $staging 'uploads.tar.gz'
    Invoke-Docker @('cp',"$($wp.Id):$remote-uploads.tar.gz",$uploads) | Out-Null
    Remove-Item -LiteralPath $dumpTool,$mediaTool
    Write-Host '[4/5] Recording integrity checks...'
    $header = (Invoke-Docker @('exec',$wp.Id,'grep','-m1','Version:','/var/www/html/wp-content/plugins/tutor-core-system/tutor-core-system.php')) -join ''
    $manifest = [ordered]@{
        format = 'marlevox-local-export-v1'; exportedUtc = [DateTime]::UtcNow.ToString('o'); composeProject = $project; pluginVersion = $header.Trim();
        files = @(@{ name='database.sql'; bytes=(Get-Item -LiteralPath $sql).Length; sha256=(Get-FileHash -LiteralPath $sql -Algorithm SHA256).Hash },
                  @{ name='uploads.tar.gz'; bytes=(Get-Item -LiteralPath $uploads).Length; sha256=(Get-FileHash -LiteralPath $uploads -Algorithm SHA256).Hash })
    }
    $manifest | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath (Join-Path $staging 'manifest.json') -Encoding UTF8
    Write-Host '[5/5] Packaging and checking the archive...'
    & tar.exe -czf $archive -C $staging database.sql uploads.tar.gz manifest.json
    if ($LASTEXITCODE -ne 0) { throw 'Archive creation failed.' }
    $entries = @(& tar.exe -tzf $archive)
    if ($LASTEXITCODE -ne 0 -or $entries.Count -ne 3 -or @('database.sql','uploads.tar.gz','manifest.json' | Where-Object { $_ -notin $entries }).Count -ne 0) { throw 'Archive verification failed.' }
    $finished = $true
    Write-Host "SUCCESS: $archive" -ForegroundColor Green
    Write-Host "SHA256: $((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash)"
    Write-Host 'Keep this file private. Do not commit it to GitHub, upload it to public WordPress uploads, or share it publicly.'
    Write-Host 'Nothing was imported, restarted, or deleted in WordPress or MySQL.'
} catch {
    Write-Host "EXPORT FAILED: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
} finally {
    if ($null -ne $db) { & docker exec $db.Id rm -f -- "$remote-dump.sh" "$remote-database.sql" 2>$null | Out-Null }
    if ($null -ne $wp) { & docker exec $wp.Id rm -f -- "$remote-media.sh" "$remote-uploads.tar.gz" 2>$null | Out-Null }
    if ($staging -and (Test-Path -LiteralPath $staging)) { Remove-Item -LiteralPath $staging -Recurse -Force -ErrorAction SilentlyContinue }
    if (!$finished -and $archive -and (Test-Path -LiteralPath $archive)) { Remove-Item -LiteralPath $archive -Force -ErrorAction SilentlyContinue }
}

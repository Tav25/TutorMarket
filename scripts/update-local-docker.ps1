[CmdletBinding()]
param(
    [string]$ContainerName
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0
$repoRoot = (Get-Item -LiteralPath (Join-Path $PSScriptRoot '..')).FullName
$pluginPath = '/var/www/html/wp-content/plugins/tutor-core-system'
$themePath = '/var/www/html/wp-content/themes/tutor-market-theme'

function Invoke-Checked {
    param([string]$Program, [string[]]$Arguments)
    $output = & $Program @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "$Program failed (exit $LASTEXITCODE): $($Arguments -join ' ')"
    }
    return $output
}

function Get-WindowsBindPath {
    param([string]$Source)
    # Docker Desktop reports Windows drives as Linux mount paths.
    $path = $Source -replace '\\', '/'
    if ($path -match '^[A-Za-z]:/') {
        $windowsPath = $path -replace '/', '\'
    } elseif ($path -match '^/(?:run/desktop/mnt/host|host_mnt|mnt)/([A-Za-z])(?:/(.*))?$') {
        $drive = $Matches[1].ToUpperInvariant()
        $suffix = if ($Matches.ContainsKey(2)) { $Matches[2] -replace '/', '\' } else { '' }
        $windowsPath = "${drive}:\$suffix"
    } else {
        throw "Cannot map Docker bind source to a Windows directory: $Source"
    }
    if (!(Test-Path -LiteralPath $windowsPath -PathType Container)) {
        throw "Mounted Windows directory does not exist: $windowsPath"
    }
    return (Get-Item -LiteralPath $windowsPath).FullName
}

function Get-CodeMount {
    param($Container, [string]$Destination)
    $mounts = @($Container.Mounts | Where-Object { $_.Destination -eq $Destination -and $_.Type -eq 'bind' -and $_.RW })
    if ($mounts.Count -ne 1) { return $null }
    return $mounts[0]
}

function Get-PluginVersion {
    param([string]$Content)
    if ($Content -notmatch '(?m)^\s*\*\s*Version:\s*([^\r\n]+)') {
        throw 'Plugin version header not found.'
    }
    return $Matches[1].Trim()
}

function Copy-CodeDirectory {
    param([string]$Source, [string]$Destination)
    if ($Source -ieq $Destination) {
        Write-Host "Already mounted from Git checkout: $Source"
        return
    }
    Write-Host "Copying $Source -> $Destination"
    # No /MIR or /PURGE: do not delete any destination-only files.
    & robocopy $Source $Destination /E /IS /IT /XJ /R:2 /W:1 /NP /NFL /NDL /NJH
    $copyExit = $LASTEXITCODE
    if ($copyExit -ge 8) { throw "Robocopy failed with exit code $copyExit." }
}

function Assert-ContainerFile {
    param([string]$ContainerId, [string]$LocalFile, [string]$ContainerFile)
    $expectedHash = (Get-FileHash -LiteralPath $LocalFile -Algorithm SHA256).Hash
    $line = (Invoke-Checked -Program 'docker' -Arguments @('exec', $ContainerId, 'sha256sum', $ContainerFile)) -join ''
    if (!($line -match '^([a-fA-F0-9]{64})\s') -or $Matches[1] -ine $expectedHash) {
        throw "File verification failed: $ContainerFile"
    }
}

$lock = $null
Push-Location -LiteralPath $repoRoot
try {
    foreach ($program in @('git', 'docker', 'robocopy')) {
        if (!(Get-Command $program -ErrorAction SilentlyContinue)) { throw "$program is required. Start Docker Desktop and install Git if needed." }
    }
    $branch = (Invoke-Checked -Program 'git' -Arguments @('branch', '--show-current')) -join ''
    if ($branch -ne 'local-docker') { throw 'Switch to local-docker first: git switch local-docker' }
    $gitDir = (Invoke-Checked -Program 'git' -Arguments @('rev-parse', '--absolute-git-dir')) -join ''
    $lockPath = Join-Path $gitDir 'update-local-docker.lock'
    try {
        $lock = [System.IO.File]::Open($lockPath, [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::None)
    } catch [System.IO.IOException] {
        throw 'Another update is running. Wait for it to finish.'
    }
    $dirty = @(Invoke-Checked -Program 'git' -Arguments @('status', '--porcelain', '--untracked-files=no'))
    if ($dirty.Count -gt 0) { throw 'Tracked local changes found. Commit or stash them before updating. Nothing was copied.' }

    Write-Host '[1/5] Finding the running WordPress container...'
    if ($ContainerName) {
        $ids = @($ContainerName)
    } else {
        $ids = @(Invoke-Checked -Program 'docker' -Arguments @('ps', '-q', '--filter', 'label=com.docker.compose.service=wordpress'))
        # Also support a standalone WordPress container if no Compose service is running.
        if ($ids.Count -eq 0) { $ids = @(Invoke-Checked -Program 'docker' -Arguments @('ps', '-q')) }
    }
    $candidates = @()
    foreach ($id in $ids) {
        $details = (Invoke-Checked -Program 'docker' -Arguments @('inspect', '--type', 'container', $id)) -join "`n"
        $parsed = $details | ConvertFrom-Json
        $info = @($parsed)[0]
        if ($info.State.Running -and (Get-CodeMount $info $pluginPath) -and (Get-CodeMount $info $themePath)) {
            $candidates += $info
        }
    }
    if ($candidates.Count -ne 1) {
        throw 'Expected exactly one running WordPress with the MarleVox plugin and theme bind mounts. Start it, or pass -ContainerName <name> if several exist.'
    }
    $container = $candidates[0]
    $containerId = $container.Id
    Write-Host "Container: $($container.Name.TrimStart('/'))"
    $pluginMount = Get-CodeMount $container $pluginPath
    $themeMount = Get-CodeMount $container $themePath
    $pluginDest = Get-WindowsBindPath -Source $pluginMount.Source
    $themeDest = Get-WindowsBindPath -Source $themeMount.Source
    if (!(Test-Path -LiteralPath (Join-Path $pluginDest 'tutor-core-system.php') -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $themeDest 'style.css') -PathType Leaf)) {
        throw 'Mounted folders do not look like the existing MarleVox plugin and theme. Nothing was copied.'
    }

    Write-Host '[2/5] Updating local-docker from GitHub...'
    Invoke-Checked -Program 'git' -Arguments @('pull', '--ff-only', 'origin', 'local-docker') | Out-Host
    $head = (Invoke-Checked -Program 'git' -Arguments @('rev-parse', 'HEAD')) -join ''
    $remoteHead = (Invoke-Checked -Program 'git' -Arguments @('rev-parse', 'FETCH_HEAD')) -join ''
    if ($head -ne $remoteHead) { throw 'Local commits differ from GitHub. Nothing was copied; resolve the Git history first.' }

    $pluginSource = (Get-Item -LiteralPath (Join-Path $repoRoot 'wp-content/plugins/tutor-core-system')).FullName
    $themeSource = (Get-Item -LiteralPath (Join-Path $repoRoot 'wp-content/themes/tutor-market-theme')).FullName
    $mainFile = Join-Path $pluginSource 'tutor-core-system.php'
    $expectedVersion = Get-PluginVersion (Get-Content -LiteralPath $mainFile -Raw)
    Write-Host "GitHub version: $expectedVersion"

    Write-Host '[3/5] Copying plugin and theme into the active bind mounts...'
    Copy-CodeDirectory $pluginSource $pluginDest
    Copy-CodeDirectory $themeSource $themeDest

    Write-Host '[4/5] Restarting WordPress only...'
    Invoke-Checked -Program 'docker' -Arguments @('restart', $containerId) | Out-Host

    Write-Host '[5/5] Checking the running container...'
    $containerCode = (Invoke-Checked -Program 'docker' -Arguments @('exec', $containerId, 'cat', "$pluginPath/tutor-core-system.php")) -join "`n"
    $actualVersion = Get-PluginVersion $containerCode
    if ($actualVersion -ne $expectedVersion) {
        throw "Version mismatch: expected $expectedVersion, Docker has $actualVersion."
    }
    Assert-ContainerFile $containerId $mainFile "$pluginPath/tutor-core-system.php"
    Assert-ContainerFile $containerId (Join-Path $themeSource 'single-tutor_profile.php') "$themePath/single-tutor_profile.php"
    Write-Host "SUCCESS: WordPress Docker version $actualVersion ($($head.Substring(0,7)))." -ForegroundColor Green
    Write-Host 'Refresh the site with Ctrl+F5. Database and Docker volumes were not replaced.'
} catch {
    Write-Host "UPDATE FAILED: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host 'Do not assume the site was updated. Correct the error and rerun the script.'
    exit 1
} finally {
    if ($null -ne $lock) { $lock.Dispose() }
    Pop-Location
}

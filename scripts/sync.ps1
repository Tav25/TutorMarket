[CmdletBinding()]
param(
    [switch]$Watch,
    [ValidateRange(30, 3600)][int]$IntervalSeconds = 60
)
$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

function Invoke-SyncGit {
    param([string[]]$Arguments)
    $result = & git @Arguments
    if ($LASTEXITCODE -ne 0) { throw "Git failed: $($Arguments -join ' ')" }
    return $result
}

function Restart-UpdatedWordPress {
    param([string]$Marker)
    if (!(Test-Path -LiteralPath $Marker)) { return }
    if (!(Get-Command docker -ErrorAction SilentlyContinue)) {
        throw 'Code updated; Docker is unavailable. The WordPress restart remains pending.'
    }
    $running = & docker compose ps --status running -q wordpress
    if ($LASTEXITCODE -ne 0) { throw 'Docker Compose is unavailable. The WordPress restart remains pending.' }
    if ($running) {
        & docker compose restart wordpress
        if ($LASTEXITCODE -ne 0) { throw 'WordPress restart failed; it will be retried on the next sync.' }
        Write-Host 'WordPress restarted with the updated code.'
    } else {
        Write-Host 'WordPress is stopped. The updated code will be used at its next start.'
    }
    Remove-Item -LiteralPath $Marker
}

function Sync-MarleVox {
    $gitDirectory = (Invoke-SyncGit -Arguments @('rev-parse', '--absolute-git-dir')).Trim()
    $lockPath = Join-Path $gitDirectory 'marlevox-sync.lock'
    $lock = $null
    try {
        try {
            $lock = [System.IO.File]::Open($lockPath, [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::None)
        } catch [System.IO.IOException] {
            Write-Warning 'Another sync is running. Skipping this check.'
            return
        }
        $branch = Invoke-SyncGit -Arguments @('symbolic-ref', '--quiet', '--short', 'HEAD')
        if ($branch -ne 'marlevox') { Write-Warning 'Switch to marlevox first. No files were changed.'; return }
        $dirty = Invoke-SyncGit -Arguments @('status', '--porcelain')
        if ($dirty) { Write-Warning 'Local changes found. Commit or save them before syncing; no files were changed.'; return }
        $marker = Join-Path $gitDirectory 'marlevox-restart-needed'
        Restart-UpdatedWordPress -Marker $marker
        Invoke-SyncGit -Arguments @('fetch', '--no-tags', 'origin', 'marlevox') | Out-Null
        $head = Invoke-SyncGit -Arguments @('rev-parse', 'HEAD')
        $target = Invoke-SyncGit -Arguments @('rev-parse', 'FETCH_HEAD')
        if ($head -eq $target) { Write-Host 'marlevox is up to date.'; return }
        & git merge-base --is-ancestor HEAD $target
        if ($LASTEXITCODE -ne 0) {
            if ($LASTEXITCODE -ne 1) { throw 'Could not verify Git history.' }
            & git merge-base --is-ancestor $target HEAD
            if ($LASTEXITCODE -eq 0) { Write-Warning 'Local commits are ahead of GitHub. Push them after checking; no files were changed.'; return }
            throw 'Local and remote histories diverged. Resolve this manually; automatic merge is disabled.'
        }
        Invoke-SyncGit -Arguments @('merge', '--ff-only', $target) | Out-Host
        Set-Content -LiteralPath $marker -Value $target -Encoding ascii
        Restart-UpdatedWordPress -Marker $marker
    } finally {
        if ($null -ne $lock) { $lock.Dispose() }
    }
}

do {
    try { Sync-MarleVox } catch {
        if (!$Watch) { throw }
        Write-Warning $_.Exception.Message
    }
    if ($Watch) { Start-Sleep -Seconds $IntervalSeconds }
} while ($Watch)

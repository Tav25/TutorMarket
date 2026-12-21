[CmdletBinding()]
param(
    [string] $ProjectDir = (Get-Location).Path,
    [string] $LanIp,
    [string] $PublicHost
)

$ErrorActionPreference = 'Stop'
$root = (Get-Item -LiteralPath $ProjectDir).FullName
$repoRoot = Split-Path -Parent $PSScriptRoot
$overlay = Join-Path $repoRoot 'compose.keenetic.yaml'
$httpsOverlay = Join-Path $repoRoot 'compose.keenetic-https.yaml'
if ($PublicHost -and ($PublicHost.Length -gt 253 -or $PublicHost -notmatch '^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}
if (-not (Test-Path -LiteralPath $overlay -PathType Leaf)) {
    throw 'Keep compose.keenetic.yaml next to the scripts directory from local-docker.'
}

if (-not $LanIp) {
    $ips = @(Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } |
        ForEach-Object { $_.IPv4Address.IPAddress } | Sort-Object -Unique)
    if ($ips.Count -ne 1) { throw 'More than one LAN address, or none. Run again with -LanIp and the IPv4 from Keenetic.' }
    $LanIp = $ips[0]
}
$address = $null
if (-not [System.Net.IPAddress]::TryParse($LanIp, [ref]$address) -or
    $address.AddressFamily -ne [System.Net.Sockets.AddressFamily]::InterNetwork) {
    throw 'Specify a valid private IPv4 address with -LanIp.'
}
$octets = $address.GetAddressBytes()
if (-not ($octets[0] -eq 10 -or
    ($octets[0] -eq 192 -and $octets[1] -eq 168) -or
    ($octets[0] -eq 172 -and $octets[1] -ge 16 -and $octets[1] -le 31))) {
    throw 'The listener must use a private IPv4 address, not a public address.'
}
$LanIp = $address.ToString()
if (-not (Get-NetIPAddress -AddressFamily IPv4 -IPAddress $LanIp -ErrorAction SilentlyContinue)) {
    throw "This Windows computer does not own $LanIp. Use its IPv4 address from Keenetic."
}

$ids = @(docker ps -q --filter 'label=com.docker.compose.service=wordpress')
if ($LASTEXITCODE -ne 0) { throw 'Start Docker Desktop and make sure Docker responds.' }
if ($ids.Count -eq 0) { throw 'Start the existing WordPress container before running this script.' }
$raw = docker inspect @ids
if ($LASTEXITCODE -ne 0) { throw 'Could not inspect containers.' }
$running = @($raw | Out-String | ConvertFrom-Json | Where-Object {
    $workingDir = $_.Config.Labels.'com.docker.compose.project.working_dir'
    $workingDir -and (Test-Path -LiteralPath $workingDir -PathType Container) -and
        (Get-Item -LiteralPath $workingDir).FullName -eq $root
})
if ($running.Count -ne 1) { throw "Expected one running WordPress Compose service under $root. Nothing changed." }
$current = $running[0]
$labels = $current.Config.Labels
$project = $labels.'com.docker.compose.project'
$port = @($current.NetworkSettings.Ports.'80/tcp' | ForEach-Object { $_.HostPort } | Sort-Object -Unique)
if (-not $project -or $port.Count -ne 1 -or $port[0] -notmatch '^[0-9]+$') {
    throw 'Could not determine the current project name or a single WordPress host port.'
}
$previousFiles = @($labels.'com.docker.compose.project.config_files' -split ',')
if (-not $PublicHost -and @($previousFiles | Where-Object { [System.IO.Path]::GetFileName($_) -eq 'compose.keenetic-https.yaml' }).Count -gt 0) {
    throw 'This export already uses the HTTPS overlay. Pass the same -PublicHost to keep it enabled.'
}
$knownFiles = @($previousFiles | Where-Object {
    $_ -and [System.IO.Path]::GetFileName($_) -notin @('compose.keenetic.yaml','compose.keenetic-https.yaml')
})
if ($knownFiles.Count -eq 0) { throw 'The running project does not have a known Compose file.' }
$composeArgs = @('compose', '--project-directory', $root, '-p', $project)
foreach ($file in $knownFiles) {
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw "Missing Compose file: $file" }
    $composeArgs += @('-f', $file)
}
$composeArgs += @('-f', $overlay)
if ($PublicHost) {
    if (-not (Test-Path -LiteralPath $httpsOverlay -PathType Leaf)) { throw 'Missing compose.keenetic-https.yaml.' }
    $composeArgs += @('-f', $httpsOverlay)
}
$previousBind = $env:WP_BIND_IP
$previousPort = $env:WP_PORT
$previousPublicHost = $env:MARLEVOX_KEENETIC_PUBLIC_HOST
$previousConfigDir = $env:MARLEVOX_KEENETIC_CONFIG_DIR
try {
    $env:WP_BIND_IP = $LanIp
    $env:WP_PORT = $port[0]
    if ($PublicHost) {
        $env:MARLEVOX_KEENETIC_PUBLIC_HOST = $PublicHost.ToLowerInvariant()
        $env:MARLEVOX_KEENETIC_CONFIG_DIR = (Join-Path $repoRoot 'docker/keenetic').Replace('\', '/')
    }
    $rendered = docker @composeArgs config --format json
    if ($LASTEXITCODE -ne 0) { throw 'Compose validation failed. Docker Compose v2.24.4 or newer is required.' }
    $service = ($rendered | Out-String | ConvertFrom-Json).services.wordpress
    $ips = @($service.ports | Where-Object { $_.target -eq 80 -and $_.published -eq $port[0] } |
        ForEach-Object { $_.host_ip })
    if ($ips.Count -ne 2 -or $ips -notcontains '127.0.0.1' -or $ips -notcontains $LanIp -or
        @($service.ports).Count -ne 2) {
        throw 'Unexpected port mappings. Nothing changed.'
    }
    # The existing export may have been started with a custom .env file.
    $oldEnv = @{}
    foreach ($entry in $current.Config.Env) {
        $parts = $entry -split '=', 2
        if ($parts.Count -eq 2) { $oldEnv[$parts[0]] = $parts[1] }
    }
    foreach ($key in @('WORDPRESS_DB_HOST','WORDPRESS_DB_NAME','WORDPRESS_DB_USER','WORDPRESS_DB_PASSWORD')) {
        if ($oldEnv.ContainsKey($key) -and [string]$service.environment.$key -cne $oldEnv[$key]) {
            throw "Database setting $key differs from the running container. Nothing changed."
        }
    }

    docker @composeArgs up -d --no-deps wordpress
    if ($LASTEXITCODE -ne 0) { throw 'WordPress did not start. See the Docker error above.' }
    $id = docker @composeArgs ps -q --status running wordpress
    if ($LASTEXITCODE -ne 0 -or -not $id) { throw 'WordPress is not in the running state.' }
    $bindings = @(docker port $id '80/tcp')
    if ($LASTEXITCODE -ne 0 -or $bindings -notcontains ("${LanIp}:" + $port[0])) {
        throw 'WordPress is running, but the LAN listener was not confirmed.'
    }
    Write-Host "Docker listener confirmed: http://${LanIp}:$($port[0])/"
    Write-Host 'Open it from a second device on your home Wi-Fi before publishing it in Keenetic.'
}
finally {
    $env:WP_BIND_IP = $previousBind
    $env:WP_PORT = $previousPort
    $env:MARLEVOX_KEENETIC_PUBLIC_HOST = $previousPublicHost
    $env:MARLEVOX_KEENETIC_CONFIG_DIR = $previousConfigDir
}
)) {
    throw 'Specify only the public DNS hostname with -PublicHost (no https://, path or port).'
}
if (-not (Test-Path -LiteralPath $overlay -PathType Leaf)) {
    throw 'Keep compose.keenetic.yaml next to the scripts directory from local-docker.'
}

if (-not $LanIp) {
    $ips = @(Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } |
        ForEach-Object { $_.IPv4Address.IPAddress } | Sort-Object -Unique)
    if ($ips.Count -ne 1) { throw 'More than one LAN address, or none. Run again with -LanIp and the IPv4 from Keenetic.' }
    $LanIp = $ips[0]
}
$address = $null
if (-not [System.Net.IPAddress]::TryParse($LanIp, [ref]$address) -or
    $address.AddressFamily -ne [System.Net.Sockets.AddressFamily]::InterNetwork) {
    throw 'Specify a valid private IPv4 address with -LanIp.'
}
$octets = $address.GetAddressBytes()
if (-not ($octets[0] -eq 10 -or
    ($octets[0] -eq 192 -and $octets[1] -eq 168) -or
    ($octets[0] -eq 172 -and $octets[1] -ge 16 -and $octets[1] -le 31))) {
    throw 'The listener must use a private IPv4 address, not a public address.'
}
$LanIp = $address.ToString()
if (-not (Get-NetIPAddress -AddressFamily IPv4 -IPAddress $LanIp -ErrorAction SilentlyContinue)) {
    throw "This Windows computer does not own $LanIp. Use its IPv4 address from Keenetic."
}

$ids = @(docker ps -q --filter 'label=com.docker.compose.service=wordpress')
if ($LASTEXITCODE -ne 0) { throw 'Start Docker Desktop and make sure Docker responds.' }
if ($ids.Count -eq 0) { throw 'Start the existing WordPress container before running this script.' }
$raw = docker inspect @ids
if ($LASTEXITCODE -ne 0) { throw 'Could not inspect containers.' }
$running = @($raw | Out-String | ConvertFrom-Json | Where-Object {
    $workingDir = $_.Config.Labels.'com.docker.compose.project.working_dir'
    $workingDir -and (Test-Path -LiteralPath $workingDir -PathType Container) -and
        (Get-Item -LiteralPath $workingDir).FullName -eq $root
})
if ($running.Count -ne 1) { throw "Expected one running WordPress Compose service under $root. Nothing changed." }
$current = $running[0]
$labels = $current.Config.Labels
$project = $labels.'com.docker.compose.project'
$port = @($current.NetworkSettings.Ports.'80/tcp' | ForEach-Object { $_.HostPort } | Sort-Object -Unique)
if (-not $project -or $port.Count -ne 1 -or $port[0] -notmatch '^[0-9]+$') {
    throw 'Could not determine the current project name or a single WordPress host port.'
}
$knownFiles = @($labels.'com.docker.compose.project.config_files' -split ',' | Where-Object {
    $_ -and [System.IO.Path]::GetFileName($_) -ne 'compose.keenetic.yaml'
})
if ($knownFiles.Count -eq 0) { throw 'The running project does not have a known Compose file.' }
$composeArgs = @('compose', '--project-directory', $root, '-p', $project)
foreach ($file in $knownFiles) {
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw "Missing Compose file: $file" }
    $composeArgs += @('-f', $file)
}
$composeArgs += @('-f', $overlay)
$previousBind = $env:WP_BIND_IP
$previousPort = $env:WP_PORT
try {
    $env:WP_BIND_IP = $LanIp
    $env:WP_PORT = $port[0]
    $rendered = docker @composeArgs config --format json
    if ($LASTEXITCODE -ne 0) { throw 'Compose validation failed. Docker Compose v2.24.4 or newer is required.' }
    $service = ($rendered | Out-String | ConvertFrom-Json).services.wordpress
    $ips = @($service.ports | Where-Object { $_.target -eq 80 -and $_.published -eq $port[0] } |
        ForEach-Object { $_.host_ip })
    if ($ips.Count -ne 2 -or $ips -notcontains '127.0.0.1' -or $ips -notcontains $LanIp -or
        @($service.ports).Count -ne 2) {
        throw 'Unexpected port mappings. Nothing changed.'
    }
    # The existing export may have been started with a custom .env file.
    $oldEnv = @{}
    foreach ($entry in $current.Config.Env) {
        $parts = $entry -split '=', 2
        if ($parts.Count -eq 2) { $oldEnv[$parts[0]] = $parts[1] }
    }
    foreach ($key in @('WORDPRESS_DB_HOST','WORDPRESS_DB_NAME','WORDPRESS_DB_USER','WORDPRESS_DB_PASSWORD')) {
        if ($oldEnv.ContainsKey($key) -and [string]$service.environment.$key -cne $oldEnv[$key]) {
            throw "Database setting $key differs from the running container. Nothing changed."
        }
    }

    docker @composeArgs up -d --no-deps wordpress
    if ($LASTEXITCODE -ne 0) { throw 'WordPress did not start. See the Docker error above.' }
    $id = docker @composeArgs ps -q --status running wordpress
    if ($LASTEXITCODE -ne 0 -or -not $id) { throw 'WordPress is not in the running state.' }
    $bindings = @(docker port $id '80/tcp')
    if ($LASTEXITCODE -ne 0 -or $bindings -notcontains ("${LanIp}:" + $port[0])) {
        throw 'WordPress is running, but the LAN listener was not confirmed.'
    }
    Write-Host "Docker listener confirmed: http://${LanIp}:$($port[0])/"
    Write-Host 'Open it from a second device on your home Wi-Fi before publishing it in Keenetic.'
}
finally {
    $env:WP_BIND_IP = $previousBind
    $env:WP_PORT = $previousPort
}

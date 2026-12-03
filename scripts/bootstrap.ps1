#Requires -Version 5.1
<#
.SYNOPSIS
  One-command local bootstrap for the API misuse prevention platform.

.DESCRIPTION
  Steps: create shared network -> create .env if missing -> start the stack ->
  wait for health -> register crAPI routes in APISIX -> run migrations.

  The script only reports what it observes. It cannot prove the full platform
  works end-to-end; see README.md for the manual verification checklist.
#>
[CmdletBinding()]
param(
    [string]$EnvFile = ".env",
    [int]$WaitTimeout = 600
)

$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$dockerBin = Join-Path $env:ProgramFiles "Docker\Docker\resources\bin"
if ((Test-Path -LiteralPath (Join-Path $dockerBin "docker.exe")) -and
    -not (Get-Command docker -ErrorAction SilentlyContinue)) {
    $env:Path = $dockerBin + [IO.Path]::PathSeparator + $env:Path
}

$ComposeFile = "infra/docker-compose.yml"
$ComposeArgs = @("--env-file", $EnvFile, "-f", $ComposeFile, "--compatibility")

function Import-DotEnv {
    param([string]$Path)

    if (-not (Test-Path -LiteralPath $Path)) { return }

    foreach ($line in Get-Content -LiteralPath $Path) {
        $trimmed = $line.Trim()
        if ([string]::IsNullOrWhiteSpace($trimmed) -or $trimmed.StartsWith("#")) { continue }

        $index = $trimmed.IndexOf("=")
        if ($index -lt 1) { continue }

        $key = $trimmed.Substring(0, $index).Trim()
        $value = $trimmed.Substring($index + 1).Trim()

        if (($value.StartsWith('"') -and $value.EndsWith('"')) -or
            ($value.StartsWith("'") -and $value.EndsWith("'"))) {
            $value = $value.Substring(1, $value.Length - 2)
        }

        if ([string]::IsNullOrEmpty([Environment]::GetEnvironmentVariable($key, "Process"))) {
            [Environment]::SetEnvironmentVariable($key, $value, "Process")
        }
    }
}

function Set-LocalEnvValue {
    param(
        [string]$Path,
        [string]$Key,
        [string]$Value
    )

    $contents = Get-Content -LiteralPath $Path -Raw
    $pattern = "(?m)^" + [regex]::Escape($Key) + "=.*$"
    if ([regex]::IsMatch($contents, $pattern)) {
        $contents = [regex]::Replace($contents, $pattern, "$Key=$Value")
    } else {
        $contents = $contents.TrimEnd() + [Environment]::NewLine + "$Key=$Value" + [Environment]::NewLine
    }

    [System.IO.File]::WriteAllText((Resolve-Path -LiteralPath $Path).Path, $contents)
    [Environment]::SetEnvironmentVariable($Key, $Value, "Process")
}

function New-RandomHex {
    param([int]$ByteCount = 32)

    $bytes = New-Object byte[] $ByteCount
    $generator = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $generator.GetBytes($bytes)
    } finally {
        $generator.Dispose()
    }

    return ([BitConverter]::ToString($bytes) -replace '-', '').ToLowerInvariant()
}

function New-Base64Key {
    $bytes = New-Object byte[] 32
    $generator = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $generator.GetBytes($bytes)
    } finally {
        $generator.Dispose()
    }

    return "base64:" + [Convert]::ToBase64String($bytes)
}

function Get-HttpCode {
    param(
        [string]$Url,
        [string]$ApiKey
    )

    $curlArgs = @("-s", "-o", "NUL", "-w", "%{http_code}", "--max-time", "5")
    if (-not [string]::IsNullOrWhiteSpace($ApiKey)) {
        $curlArgs += @("-H", "X-API-KEY: $ApiKey")
    }
    $curlArgs += $Url

    $code = & curl.exe @curlArgs 2>$null
    if ($LASTEXITCODE -ne 0) { return "000" }
    return (($code | Out-String).Trim())
}

function Wait-Container {
    param(
        [string]$Service,
        [int]$TimeoutSeconds
    )

    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    Write-Host -NoNewline "Waiting for container $Service"
    $status = "missing"

    while ((Get-Date) -lt $deadline) {
        $cid = (& docker compose @ComposeArgs ps -q $Service 2>$null | Out-String).Trim()
        if (-not [string]::IsNullOrWhiteSpace($cid)) {
            $status = (& docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' $cid 2>$null | Out-String).Trim()
            if ($status -eq "healthy" -or $status -eq "running") {
                Write-Host " $status"
                return $true
            }
        }
        Write-Host -NoNewline "."
        Start-Sleep -Seconds 5
    }

    Write-Host ""
    Write-Warning "Timed out waiting for container '$Service' (last status: $status)."
    return $false
}

function Wait-Http {
    param(
        [string]$Label,
        [string]$Url,
        [string]$Expect,
        [string]$ApiKey,
        [int]$TimeoutSeconds
    )

    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    Write-Host -NoNewline "Waiting for $Label"
    $code = "000"

    while ((Get-Date) -lt $deadline) {
        $code = Get-HttpCode -Url $Url -ApiKey $ApiKey

        if ($Expect -eq "200" -and $code -eq "200") {
            Write-Host " ready (HTTP $code)"
            return $true
        }

        # "any" is a liveness check: a non-5xx HTTP response means the app is up.
        # "000" is curl's connection-failure sentinel and must not count as ready.
        if ($Expect -eq "any" -and $code -ne "000" -and $code -match '^\d+$' -and [int]$code -lt 500) {
            Write-Host " ready (HTTP $code)"
            return $true
        }

        Write-Host -NoNewline "."
        Start-Sleep -Seconds 5
    }

    Write-Host ""
    Write-Warning "Timed out waiting for $Label (last HTTP code: $code)."
    return $false
}

function Stop-WithError {
    param([string]$Message)

    # Write-Error would terminate under ErrorActionPreference=Stop before the
    # diagnostic compose status runs.
    [Console]::Error.WriteLine("ERROR: $Message")
    & docker compose @ComposeArgs ps | Out-Host
    exit 1
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw "docker CLI not found on PATH"
}
& docker compose version *> $null
if ($LASTEXITCODE -ne 0) {
    throw "Docker Compose v2 is required (docker compose)"
}
if (-not (Get-Command curl.exe -ErrorAction SilentlyContinue)) {
    throw "curl.exe not found on PATH (required for HTTP readiness checks)"
}

if (-not (Test-Path -LiteralPath $EnvFile)) {
    Write-Host "==> Creating $EnvFile from .env.example"
    Copy-Item -LiteralPath ".env.example" -Destination $EnvFile
}

Import-DotEnv -Path $EnvFile

$dbHost = if (-not [string]::IsNullOrWhiteSpace($env:DB_HOST)) { $env:DB_HOST } else { "host.docker.internal" }
$dbPort = if (-not [string]::IsNullOrWhiteSpace($env:DB_PORT)) { [int]$env:DB_PORT } else { 3306 }
if ($dbHost -eq "host.docker.internal" -and
    -not (Test-NetConnection -ComputerName "127.0.0.1" -Port $dbPort -InformationLevel Quiet)) {
    throw "MySQL is not listening on 127.0.0.1:$dbPort. Start MySQL in the XAMPP Control Panel, then rerun bootstrap."
}

$mysqlPassword = [Environment]::GetEnvironmentVariable("MYSQL_PASSWORD", "Process")
if ([string]::IsNullOrWhiteSpace($mysqlPassword) -or $mysqlPassword -match 'replace-me|change-me') {
    throw "Set MYSQL_PASSWORD in $EnvFile, then create the matching XAMPP MySQL user before running bootstrap."
}

$secretKeys = @(
    "APISIX_ADMIN_KEY",
    "APISIX_VIEWER_KEY",
    "MYSQL_ROOT_PASSWORD",
    "INTERNAL_WORKER_TOKEN"
)
foreach ($key in $secretKeys) {
    $value = [Environment]::GetEnvironmentVariable($key, "Process")
    if ([string]::IsNullOrWhiteSpace($value) -or $value -match 'replace-me|change-me') {
        Set-LocalEnvValue -Path $EnvFile -Key $key -Value (New-RandomHex)
    }
}

$appKey = [Environment]::GetEnvironmentVariable("APP_KEY", "Process")
if ([string]::IsNullOrWhiteSpace($appKey)) {
    Set-LocalEnvValue -Path $EnvFile -Key "APP_KEY" -Value (New-Base64Key)
}

$envText = Get-Content -LiteralPath $EnvFile -Raw
if ($envText -match 'replace-me|change-me') {
    Write-Warning "$EnvFile still contains replace-me/change-me placeholders. Replace APISIX_*_KEY, DB passwords, and INTERNAL_WORKER_TOKEN."
}
if ($envText -match '(?m)^APP_KEY=[ \t\r]*$') {
    Write-Warning "APP_KEY is empty. Run 'php artisan key:generate' in the backend before using encrypted settings or authenticated sessions."
}

Write-Host "==> Ensuring shared Docker network"
& "$PSScriptRoot/create-network.ps1" -EnvFile $EnvFile
if ($LASTEXITCODE -ne 0) {
    Stop-WithError "could not create the Docker network"
}

Write-Host "==> Starting stack (build + pull; this can take a while)"
& docker compose @ComposeArgs up -d --build
if ($LASTEXITCODE -ne 0) {
    Stop-WithError "docker compose up failed"
}

Write-Host "==> Waiting for services"
$adminPort = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_ADMIN_PORT)) { $env:APISIX_ADMIN_PORT } else { "9180" }
$gatewayPort = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_GATEWAY_PORT)) { $env:APISIX_GATEWAY_PORT } else { "9080" }
$crapiPort = if (-not [string]::IsNullOrWhiteSpace($env:CRAPI_WEB_PORT)) { $env:CRAPI_WEB_PORT } else { "8888" }
$backendPort = if (-not [string]::IsNullOrWhiteSpace($env:BACKEND_PORT)) { $env:BACKEND_PORT } else { "8000" }
$frontendPort = if (-not [string]::IsNullOrWhiteSpace($env:FRONTEND_PORT)) { $env:FRONTEND_PORT } else { "5173" }
$mailhogPort = if (-not [string]::IsNullOrWhiteSpace($env:MAILHOG_UI_PORT)) { $env:MAILHOG_UI_PORT } else { "8025" }

if (-not (Wait-Container -Service "redis" -TimeoutSeconds $WaitTimeout)) {
    Stop-WithError "Redis did not become ready"
}
if (-not (Wait-Http -Label "APISIX Admin API" -Url "http://127.0.0.1:$adminPort/apisix/admin/routes?page=1&page_size=10" -Expect "200" -ApiKey $env:APISIX_ADMIN_KEY -TimeoutSeconds $WaitTimeout)) {
    Stop-WithError "APISIX Admin API did not become ready"
}
if (-not (Wait-Http -Label "crAPI web health" -Url "http://127.0.0.1:$crapiPort/health" -Expect "200" -ApiKey "" -TimeoutSeconds $WaitTimeout)) {
    Stop-WithError "crAPI web did not become healthy"
}
if (-not (Wait-Http -Label "Backend HTTP" -Url "http://127.0.0.1:$backendPort/up" -Expect "any" -ApiKey "" -TimeoutSeconds $WaitTimeout)) {
    Stop-WithError "backend did not start listening on port $backendPort"
}

Write-Host "==> Registering crAPI routes in APISIX"
try {
    & "$PSScriptRoot/register-crapi-routes.ps1" -EnvFile $EnvFile
}
catch {
    Write-Warning "Route registration failed: $($_.Exception.Message)"
}

Write-Host "==> Running database migrations"
& docker compose @ComposeArgs exec -T backend php artisan migrate --seed --force
if ($LASTEXITCODE -ne 0) {
    Stop-WithError "database migrations or seeders failed"
}

@"

Bootstrap steps completed.

Next steps (manual):
  1. Frontend:        http://127.0.0.1:$frontendPort
  2. Backend API:     http://127.0.0.1:$backendPort
  3. Gateway health:  http://127.0.0.1:$gatewayPort/health
  4. APISIX Admin:    http://127.0.0.1:$adminPort/apisix/admin/routes
  5. crAPI direct:    http://127.0.0.1:$crapiPort
  6. MailHog UI:      http://127.0.0.1:$mailhogPort

Inspect logs with:
  docker compose --env-file $EnvFile -f $ComposeFile --compatibility logs -f

Runtime verification is NOT complete: confirm endpoints in a browser/curl and
record results. See README.md and docs/DEVELOPMENT_SETUP.md.
"@ | Write-Host

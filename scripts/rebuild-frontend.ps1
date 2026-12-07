param(
    [switch]$NoBuildCache
)

$ErrorActionPreference = "Stop"

$projectRoot = Split-Path -Parent $PSScriptRoot
$docker = "C:\Program Files\Docker\Docker\resources\bin\docker.exe"

if (-not (Test-Path $docker)) {
    $docker = "docker"
}

Set-Location $projectRoot

$args = @(
    "compose",
    "--env-file", ".env",
    "-f", "infra/docker-compose.yml",
    "up", "-d", "--build", "frontend"
)

if ($NoBuildCache) {
    Write-Host "Rebuilding frontend without cache..."
    & $docker compose --env-file .env -f infra/docker-compose.yml build --no-cache frontend
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    & $docker compose --env-file .env -f infra/docker-compose.yml up -d frontend
    exit $LASTEXITCODE
}

Write-Host "Rebuilding frontend container..."
& $docker @args
exit $LASTEXITCODE

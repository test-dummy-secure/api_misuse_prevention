#Requires -Version 5.1
<#
.SYNOPSIS
  Register the crAPI demo routes in APISIX through the Admin API.

.DESCRIPTION
  Idempotent: uses stable route IDs with PUT. Prints each Admin API response and
  performs a best-effort GET /health through APISIX. It does not assert that the
  routes work end-to-end because that depends on crAPI being fully healthy.
#>
[CmdletBinding()]
param(
    [string]$EnvFile = ".env"
)

$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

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

        # Real environment variables take precedence over .env.
        if ([string]::IsNullOrEmpty([Environment]::GetEnvironmentVariable($key, "Process"))) {
            [Environment]::SetEnvironmentVariable($key, $value, "Process")
        }
    }
}

Import-DotEnv -Path $EnvFile

$adminBase = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_ADMIN_URL)) {
    $env:APISIX_ADMIN_URL
} else {
    $adminPort = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_ADMIN_PORT)) { $env:APISIX_ADMIN_PORT } else { "9180" }
    "http://127.0.0.1:$adminPort"
}
$adminBase = $adminBase.TrimEnd("/")

$gatewayBase = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_GATEWAY_URL)) {
    $env:APISIX_GATEWAY_URL
} else {
    $gatewayPort = if (-not [string]::IsNullOrWhiteSpace($env:APISIX_GATEWAY_PORT)) { $env:APISIX_GATEWAY_PORT } else { "9080" }
    "http://127.0.0.1:$gatewayPort"
}
$gatewayBase = $gatewayBase.TrimEnd("/")

$adminKey = $env:APISIX_ADMIN_KEY
if ([string]::IsNullOrWhiteSpace($adminKey)) {
    throw "APISIX_ADMIN_KEY is empty. Set it in $EnvFile or the environment."
}

$labels = @{
    env     = "local"
    source  = "crapi"
    project = "api-misuse-prevention"
}

$routes = @(
    @{
        id   = "crapi-health"
        body = @{
            name    = "crapi-health"
            desc    = "crAPI web health endpoint exposed through APISIX (local dev)"
            uri     = "/health"
            methods = @("GET")
            plugins = @{
                "limit-req" = @{
                    rate          = 10
                    burst         = 5
                    key_type      = "var"
                    key           = "remote_addr"
                    rejected_code = 429
                }
            }
            upstream = @{
                type      = "roundrobin"
                scheme    = "http"
                pass_host = "node"
                nodes     = @{ "crapi-web:80" = 1 }
            }
            labels  = $labels
            status  = 1
        }
    },
    @{
        id   = "crapi-identity"
        body = @{
            name     = "crapi-identity"
            desc     = "crAPI identity service (prefix preserved)"
            uri      = "/identity/*"
            upstream = @{
                type      = "roundrobin"
                scheme    = "http"
                pass_host = "node"
                nodes     = @{ "crapi-identity:8080" = 1 }
            }
            labels   = $labels
            status   = 1
        }
    },
    @{
        id   = "crapi-community"
        body = @{
            name     = "crapi-community"
            desc     = "crAPI community service (prefix preserved)"
            uri      = "/community/*"
            upstream = @{
                type      = "roundrobin"
                scheme    = "http"
                pass_host = "node"
                nodes     = @{ "crapi-community:8087" = 1 }
            }
            labels   = $labels
            status   = 1
        }
    },
    @{
        id   = "crapi-workshop"
        body = @{
            name     = "crapi-workshop"
            desc     = "crAPI workshop service (prefix preserved)"
            uri      = "/workshop/*"
            upstream = @{
                type      = "roundrobin"
                scheme    = "http"
                pass_host = "node"
                nodes     = @{ "crapi-workshop:8000" = 1 }
            }
            labels   = $labels
            status   = 1
        }
    }
)

foreach ($route in $routes) {
    $uri = "$adminBase/apisix/admin/routes/$($route.id)"
    $json = $route.body | ConvertTo-Json -Depth 10
    Write-Host "PUT $uri"

    try {
        $response = Invoke-RestMethod -Method Put -Uri $uri `
            -Headers @{ "X-API-KEY" = $adminKey } `
            -ContentType "application/json" `
            -Body $json `
            -TimeoutSec 15
        $response | ConvertTo-Json -Depth 8 | Write-Host
    }
    catch {
        Write-Warning "PUT for route '$($route.id)' failed: $($_.Exception.Message)"
    }

    Write-Host ""
}

Write-Host "Best-effort verification: GET $gatewayBase/health through APISIX"
Write-Host "(a 200 depends on crapi-web being healthy; this script does not assert it)"
try {
    $health = Invoke-WebRequest -UseBasicParsing -Uri "$gatewayBase/health" -TimeoutSec 10
    Write-Host "HTTP $($health.StatusCode)"
    Write-Host $health.Content
}
catch {
    Write-Warning "Verification request failed (gateway or upstream not ready): $($_.Exception.Message)"
}

Write-Host ""
Write-Host "Route registration requests complete. Inspect the output above."

#Requires -Version 5.1
<#
.SYNOPSIS
  Create the external Docker bridge network shared by the local stack.

.DESCRIPTION
  Reads NETWORK_NAME from the environment or the root .env file and defaults
  to "api-discovery". Safe to re-run.
#>
[CmdletBinding()]
param(
    [string]$EnvFile = ".env"
)

$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

function Get-DotEnvValue {
    param(
        [string]$Path,
        [string]$Key
    )

    if (-not (Test-Path -LiteralPath $Path)) { return $null }

    foreach ($line in Get-Content -LiteralPath $Path) {
        $trimmed = $line.Trim()
        if ([string]::IsNullOrWhiteSpace($trimmed) -or $trimmed.StartsWith("#")) { continue }

        $parts = $trimmed.Split("=", 2)
        if ($parts.Count -ne 2) { continue }

        if ($parts[0].Trim() -eq $Key) {
            $value = $parts[1].Trim()
            if (($value.StartsWith('"') -and $value.EndsWith('"')) -or
                ($value.StartsWith("'") -and $value.EndsWith("'"))) {
                $value = $value.Substring(1, $value.Length - 2)
            }
            return $value
        }
    }

    return $null
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw "docker CLI not found on PATH"
}

if ([string]::IsNullOrWhiteSpace($env:NETWORK_NAME)) {
    $fromFile = Get-DotEnvValue -Path $EnvFile -Key "NETWORK_NAME"
    if (-not [string]::IsNullOrWhiteSpace($fromFile)) {
        $env:NETWORK_NAME = $fromFile
    }
}

$networkName = if ([string]::IsNullOrWhiteSpace($env:NETWORK_NAME)) { "api-discovery" } else { $env:NETWORK_NAME }

& docker network inspect $networkName 2>$null | Out-Null
if ($LASTEXITCODE -eq 0) {
    Write-Host "Docker network '$networkName' already exists."
    return
}

Write-Host "Creating Docker bridge network '$networkName'..."
& docker network create --driver bridge $networkName | Out-Host
if ($LASTEXITCODE -ne 0) {
    throw "Failed to create Docker network '$networkName' (exit $LASTEXITCODE)."
}

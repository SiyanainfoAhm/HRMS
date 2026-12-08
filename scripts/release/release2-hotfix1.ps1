<#
CIRT Payroll Release 2 - hotfix 1: "Custom CPF" (e.g. 082 fixed 0) now also applies in months that use an older
master version (a DA past period such as Apr-Jun 2026). One backend file, no migration, no frontend build.
Run on the server from the extracted hotfix folder, in an ELEVATED PowerShell:
  powershell -ExecutionPolicy Bypass -File .\hotfix.ps1
Backs up the live file first; on any error it puts the old file back.
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackupRoot = 'D:\CIRT-release-backups',
    [string]$ApiPool = 'CIRT Payroll API',
    [string]$PhpExe = 'php',
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
$Rel = 'backend\app\Services\PayrollMasterService.php'
$ExpectedLive = 'D8C677A3DF5C9AD4768F7DC1E7DDB61B4A9C8B7CD8F324DBA0F694ED14FF1755'   # as deployed by Release 2
$NewHash = '53A46E9ED9581E29F947397BE4D2BBEB4F818E741E02755DA85E19EECB992DB4'
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this from an elevated PowerShell (Run as administrator).' }
Import-Module WebAdministration

$src = Join-Path $PSScriptRoot $Rel
$live = Join-Path $AppRoot $Rel
$backend = Join-Path $AppRoot 'backend'
if ((Get-FileHash -LiteralPath $src -Algorithm SHA256).Hash -ne $NewHash) { throw 'Hotfix file damaged in transfer (hash mismatch). Copy the zip again.' }
Ok 'Hotfix file verified'
$liveHash = (Get-FileHash -LiteralPath $live -Algorithm SHA256).Hash
if ($liveHash -eq $NewHash) { Write-Host 'Hotfix is already applied. Nothing to do.' -ForegroundColor Green; return }
if ($liveHash -ne $ExpectedLive -and -not $Force) { throw "Live $Rel is not the Release 2 version (hash $liveHash). Nothing changed. Send a screenshot." }
Ok 'Live file is the Release 2 version'

$backup = Join-Path $BackupRoot ('release2-hotfix1-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
[IO.Directory]::CreateDirectory($backup) | Out-Null
$saved = Join-Path $backup 'PayrollMasterService.php'
[IO.File]::Copy($live, $saved, $true)
Ok "Live file backed up to $saved"

try {
    [IO.File]::Copy($src, $live, $true)
    $out = & $PhpExe -l $live
    if ($LASTEXITCODE -ne 0) { throw "Syntax check failed: $out" }
    Ok 'Copied; php -l: no syntax errors'
    Push-Location -LiteralPath $backend
    try {
        & $PhpExe artisan optimize:clear | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'optimize:clear failed' }
        & $PhpExe artisan config:cache | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'config:cache failed' }
    } finally { Pop-Location }
    Ok 'Laravel caches rebuilt'
} catch {
    Write-Host "  [FAIL] $($_.Exception.Message)" -ForegroundColor Red
    [IO.File]::Copy($saved, $live, $true)
    Push-Location -LiteralPath $backend
    try { & $PhpExe artisan optimize:clear | Out-Null; & $PhpExe artisan config:cache | Out-Null } finally { Pop-Location }
    Write-Host 'Old file put back. Nothing else changed.' -ForegroundColor Yellow
    exit 1
}
Restart-WebAppPool $ApiPool
Ok "API app pool restarted ($ApiPool)"
Write-Host ''
Write-Host 'DONE. Open Run Payroll for a month in Apr-Jun 2026 and check 082 Devendra Singh: CPF 0.' -ForegroundColor Green
Write-Host "Undo if ever needed: copy `"$saved`" back to `"$live`"" -ForegroundColor Green

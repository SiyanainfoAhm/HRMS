<#
CIRT Payroll Release 2 - hotfix 3 (no migration, no database change)
  1. Payroll Master > Deactivate (or Status retired / resigned / deceased): the Gratuity + Leave Encashment Excel of
     that employee downloads straight away. No Run Payroll month is needed.
  2. Run Payroll > Post-payroll reports > Gratuity & Leave Encashment: a month-year picker for ANY month (not only
     months with generated payroll); usable even before any payroll has been generated.
  3. Search: the cursor goes back into the search box each time the list finishes refreshing
     (Payroll Master, Run Payroll, Settings > Payroll Configuration).

Run on the server from the extracted hotfix folder, in an ELEVATED PowerShell:
  powershell -ExecutionPolicy Bypass -File .\hotfix.ps1
Order: checks -> back up the live files and frontend\.next -> stop pools -> copy -> php -l -> Laravel caches ->
npm run build -> start pools. Any failure puts the old files and .next back (and removes the new files) and starts
the pools again.
MANIFEST.txt (next to this script): new-file-hash <TAB> accepted live hashes before (norm:, comma separated) or "new" <TAB> path
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackupRoot = 'D:\CIRT-release-backups',
    [string]$ApiPool = 'CIRT Payroll API',
    [string]$FrontendPool = 'CIRT Payroll Frontend',
    [string]$PhpExe = 'php',
    [string]$NpmCmd = 'npm',
    [switch]$Force
)
$ErrorActionPreference = 'Stop'

function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Warn([string]$t) { Write-Host "  [WARN] $t" -ForegroundColor Yellow }
function Bad([string]$t) { Write-Host "  [FAIL] $t" -ForegroundColor Red }
function Copy-File([string]$from, [string]$to) {
    [IO.Directory]::CreateDirectory((Split-Path -Parent $to)) | Out-Null
    [IO.File]::Copy($from, $to, $true)   # .NET copy: PowerShell 5.1 Copy-Item mishandles [ ] in paths
}
$latin1 = [Text.Encoding]::GetEncoding(28591)
function Get-RawHash([string]$path) { (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash }
function Get-NormHash([string]$path) {
    $text = $latin1.GetString([IO.File]::ReadAllBytes($path)).Replace("`r", '')
    $sha = [Security.Cryptography.SHA256]::Create()
    ([BitConverter]::ToString($sha.ComputeHash($latin1.GetBytes($text)))).Replace('-', '')
}
function Run([string]$exe, [string[]]$argList, [string]$what, [string]$cwd) {
    Push-Location -LiteralPath $cwd
    try {
        & $exe @argList
        if ($LASTEXITCODE -ne 0) { throw "$what failed (exit $LASTEXITCODE)." }
    } finally { Pop-Location }
    Ok $what
}

Step '1. Checks (nothing is changed here)'
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this from an elevated PowerShell (Run as administrator).' }
Import-Module WebAdministration
foreach ($p in @($ApiPool, $FrontendPool)) { if (-not (Test-Path "IIS:\AppPools\$p")) { throw "App pool not found: $p" } }
$phpOut = @(& $PhpExe -v)
if ($LASTEXITCODE -ne 0) { throw 'php not runnable: pass -PhpExe <full path to php.exe>.' }
Ok $phpOut[0]
$npmVer = & $NpmCmd --version
if ($LASTEXITCODE -ne 0) { throw 'npm not runnable: pass -NpmCmd <full path to npm.cmd>.' }
Ok "npm $npmVer"

$Files = @()
foreach ($line in [IO.File]::ReadAllLines((Join-Path $PSScriptRoot 'MANIFEST.txt'))) {
    if ($line.Trim() -eq '') { continue }
    $parts = $line.Split("`t")
    $Files += @{ New = $parts[0]; Before = @($parts[1].Split(',') | Where-Object { $_ }); Rel = $parts[2]; IsNew = $false }
}
Ok "$($Files.Count) files in the hotfix"

$todo = @()
foreach ($f in $Files) {
    $src = Join-Path $PSScriptRoot $f.Rel
    $live = Join-Path $AppRoot $f.Rel
    if (-not (Test-Path -LiteralPath $src) -or (Get-RawHash $src) -ne $f.New) { throw "$($f.Rel): hotfix file missing or damaged in transfer. Copy the zip again." }
    if (-not (Test-Path -LiteralPath $live)) {
        if ($f.Before -contains 'new') { Ok "$($f.Rel): new file, will be added"; $f.IsNew = $true; $todo += $f; continue }
        throw "$($f.Rel) not found under $AppRoot. Nothing changed."
    }
    $norm = Get-NormHash $live
    if ($norm -eq (Get-NormHash $src)) { Ok "$($f.Rel): already up to date"; continue }
    if ($f.Before -contains "norm:$norm") { Ok "$($f.Rel): live file is the expected version" }
    elseif ($Force) { Warn "$($f.Rel): unexpected live version, replacing because of -Force" }
    else { throw "$($f.Rel): live file is not the expected version. Nothing changed. Send a screenshot." }
    $todo += $f
}
if ($todo.Count -eq 0) { Write-Host ''; Write-Host 'Everything is already applied. Nothing to do.' -ForegroundColor Green; return }
$frontendChanged = @($todo | Where-Object { $_.Rel.StartsWith('frontend\') }).Count -gt 0

Step '2. Backup'
$backup = Join-Path $BackupRoot ('release2-hotfix3-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
[IO.Directory]::CreateDirectory($backup) | Out-Null
foreach ($f in $todo) { if (-not $f.IsNew) { Copy-File (Join-Path $AppRoot $f.Rel) (Join-Path $backup ('files\' + $f.Rel)) } }
Ok "Live files saved to $backup\files"
$liveNext = Join-Path $AppRoot 'frontend\.next'
if ($frontendChanged -and (Test-Path -LiteralPath $liveNext)) {
    robocopy $liveNext (Join-Path $backup 'next') /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw 'Backing up frontend\.next failed: nothing was changed.' }
    Ok 'frontend\.next saved'
}

function Restore-All {
    foreach ($f in $todo) {
        $live = Join-Path $AppRoot $f.Rel
        if ($f.IsNew) {
            if (Test-Path -LiteralPath $live) { [IO.File]::Delete($live) }
            continue
        }
        $saved = Join-Path $backup ('files\' + $f.Rel)
        if (Test-Path -LiteralPath $saved) { Copy-File $saved $live }
    }
    Ok 'Old files put back, new files removed'
    $savedNext = Join-Path $backup 'next'
    if (Test-Path -LiteralPath $savedNext) {
        if (Test-Path -LiteralPath $liveNext) { Remove-Item -LiteralPath $liveNext -Recurse -Force }
        robocopy $savedNext $liveNext /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
        if ($LASTEXITCODE -ge 8) { Bad "Restoring .next failed (robocopy $LASTEXITCODE). Copy $savedNext to $liveNext by hand." } else { Ok 'frontend\.next restored' }
    }
    Push-Location -LiteralPath (Join-Path $AppRoot 'backend')
    try { & $PhpExe artisan optimize:clear | Out-Null; & $PhpExe artisan config:cache | Out-Null } finally { Pop-Location }
}
function Start-Pools {
    foreach ($p in @($ApiPool, $FrontendPool)) { if ((Get-WebAppPoolState $p).Value -ne 'Started') { Start-WebAppPool $p } }
    Ok ('App pools: ' + (($ApiPool, $FrontendPool | ForEach-Object { "$_=" + (Get-WebAppPoolState $_).Value }) -join ', '))
}

Write-Host ''
Write-Host 'The application will be unavailable for a few minutes (frontend build).' -ForegroundColor Yellow
$answer = Read-Host 'Type YES to apply the hotfix'
if ($answer -ne 'YES') { Write-Host 'Cancelled. Nothing changed.'; return }

Step '3. Apply'
try {
    foreach ($p in @($FrontendPool, $ApiPool)) { if ((Get-WebAppPoolState $p).Value -ne 'Stopped') { Stop-WebAppPool $p } }
    Start-Sleep -Seconds 3
    Ok 'App pools stopped'
    foreach ($f in $todo) {
        $live = Join-Path $AppRoot $f.Rel
        Copy-File (Join-Path $PSScriptRoot $f.Rel) $live
        if ($f.Rel.EndsWith('.php')) {
            $out = & $PhpExe -l $live
            if ($LASTEXITCODE -ne 0) { throw "Syntax check failed for $($f.Rel): $out" }
        }
        Ok ("{0} {1}" -f $(if ($f.IsNew) { 'Added' } else { 'Copied' }), $f.Rel)
    }
    # optimize:clear also clears the route cache, so the new download route is picked up.
    Run $PhpExe @('artisan', 'optimize:clear') 'Laravel optimize:clear' (Join-Path $AppRoot 'backend')
    Run $PhpExe @('artisan', 'config:cache') 'Laravel config:cache' (Join-Path $AppRoot 'backend')
    $routes = & $PhpExe (Join-Path $AppRoot 'backend\artisan') route:list --path=retirement-benefits/download | Out-String
    if ($routes -notmatch 'retirement-benefits/download') { throw 'The new route payroll/master/{id}/retirement-benefits/download is not registered.' }
    Ok 'Route payroll/master/{id}/retirement-benefits/download registered'
    if ($frontendChanged) { Run $NpmCmd @('run', 'build') 'Frontend build (npm run build)' (Join-Path $AppRoot 'frontend') }
    Start-Pools
} catch {
    Bad $_.Exception.Message
    Write-Host 'Rolling back...' -ForegroundColor Yellow
    Restore-All
    Start-Pools
    Write-Host 'ROLLED BACK. The application is as before the hotfix. Send a screenshot of this window.' -ForegroundColor Yellow
    exit 1
}

Write-Host ''
Write-Host 'DONE. Refresh the browser with Ctrl+F5, then check:' -ForegroundColor Green
Write-Host '  1. Payroll Master > Deactivate an employee (date + earned leave) -> Gratuity_Leave_Encashment_<code>_<date>.xlsx downloads.' -ForegroundColor Green
Write-Host '  2. Run Payroll > Post-payroll reports > Gratuity & Leave Encashment -> month-year picker, pick the deactivation month -> Download.' -ForegroundColor Green
Write-Host '  3. Payroll Master / Run Payroll / Settings > Payroll Configuration: type in Search -> the cursor stays in the box after the list refreshes.' -ForegroundColor Green
Write-Host "Backup of the replaced files: $backup" -ForegroundColor Green

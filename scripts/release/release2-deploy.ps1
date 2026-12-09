<#
CIRT Payroll Release 2 deploy. Runs on the server from the folder the release zip was extracted to.
Server: Windows + IIS, D:\CIRT Payroll (backend\, frontend\), app pools "CIRT Payroll API" and "CIRT Payroll Frontend".
Windows PowerShell 5.1 compatible. Run from an ELEVATED PowerShell:

  cd D:\CIRT-RELEASE2-2026-12
  powershell -ExecutionPolicy Bypass -File .\deploy.ps1                    # checks, backup, ONE "YES", deploy
  powershell -ExecutionPolicy Bypass -File .\deploy.ps1 -PreflightOnly     # checks only, changes nothing
  powershell -ExecutionPolicy Bypass -File .\deploy.ps1 -Rollback -BackupDir D:\CIRT-release-backups\release2-<time>

Database login: read from D:\CIRT Payroll\backend\.env (DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD) and given
to pg_dump for this run only. Nothing is asked for, printed or saved.

Order: 1 preflight (zip files vs MANIFEST, live files vs the expected version, pools, php, npm, pg_dump, no other
pending migration) -> type YES -> 2 backup (full pg_dump verified with pg_restore --list, live copy of every replaced
file, frontend\.next) -> 3 stop pools, copy, php -l, migrate --force, optimize:clear, config:cache,
payroll:schema-check, npm run build, start pools. Any failure in step 3 rolls the (add-only) migration back, restores
the files and .next, and starts the pools again.
The migration only CREATES one new table (cirt_retirement_benefits); it changes no existing table or row.
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackupRoot = 'D:\CIRT-release-backups',
    [string]$ApiPool = 'CIRT Payroll API',
    [string]$FrontendPool = 'CIRT Payroll Frontend',
    [string]$PhpExe = 'php',
    [string]$NpmCmd = 'npm',
    [string]$PgDumpExe,
    [switch]$PreflightOnly,
    [switch]$Rollback,
    [string]$BackupDir
)
$ErrorActionPreference = 'Stop'
$Migration = '2026_12_08_100000_create_retirement_benefits'
$Stage = $PSScriptRoot

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run this from an elevated PowerShell (Run as administrator).'
}
Import-Module WebAdministration

function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Warn([string]$t) { Write-Host "  [WARN] $t" -ForegroundColor Yellow }
function Bad([string]$t) { Write-Host "  [FAIL] $t" -ForegroundColor Red }
function Run([string]$exe, [string[]]$argList, [string]$what, [string]$cwd) {
    Push-Location -LiteralPath $cwd
    try {
        & $exe @argList
        if ($LASTEXITCODE -ne 0) { throw "$what failed (exit $LASTEXITCODE)." }
    } finally { Pop-Location }
    Ok $what
}
function Copy-File([string]$from, [string]$to) {
    # .NET copy: PowerShell 5.1 Copy-Item mishandles [id] in paths.
    [IO.Directory]::CreateDirectory((Split-Path -Parent $to)) | Out-Null
    [IO.File]::Copy($from, $to, $true)
}
$latin1 = [Text.Encoding]::GetEncoding(28591)
function Get-NormHash([string]$path) {
    $text = $latin1.GetString([IO.File]::ReadAllBytes($path)).Replace("`r", '')
    $sha = [Security.Cryptography.SHA256]::Create()
    return ([BitConverter]::ToString($sha.ComputeHash($latin1.GetBytes($text)))).Replace('-', '')
}
function Find-PgDump {
    if ($PgDumpExe) { return $PgDumpExe }
    $c = Get-Command pg_dump -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    return Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending |
        ForEach-Object { Join-Path $_.FullName 'bin\pg_dump.exe' } | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
}
function Read-DotEnv([string]$path) {
    $vals = @{}
    foreach ($line in [IO.File]::ReadAllLines($path)) {
        $l = $line.Trim()
        if ($l -eq '' -or $l.StartsWith('#') -or -not $l.Contains('=')) { continue }
        $k, $v = $l -split '=', 2
        $v = $v.Trim()
        if ($v.Length -ge 2 -and (($v.StartsWith('"') -and $v.EndsWith('"')) -or ($v.StartsWith("'") -and $v.EndsWith("'")))) {
            $v = $v.Substring(1, $v.Length - 2)
        }
        $vals[$k.Trim()] = $v
    }
    return $vals
}
function Stop-Pools {
    foreach ($p in @($FrontendPool, $ApiPool)) { if ((Get-WebAppPoolState $p).Value -ne 'Stopped') { Stop-WebAppPool $p } }
    Start-Sleep -Seconds 3
    Ok 'App pools stopped'
}
function Start-Pools {
    foreach ($p in @($ApiPool, $FrontendPool)) { if ((Get-WebAppPoolState $p).Value -ne 'Started') { Start-WebAppPool $p } }
    Ok ('App pools: ' + (($ApiPool, $FrontendPool | ForEach-Object { "$_=" + (Get-WebAppPoolState $_).Value }) -join ', '))
}
function Restore-Code([string]$dir) {
    $list = Get-Content -LiteralPath (Join-Path $dir 'files.txt')
    foreach ($rel in $list) {
        $live = Join-Path $AppRoot $rel
        $saved = Join-Path $dir ('files\' + $rel)
        if (Test-Path -LiteralPath $saved) { Copy-File $saved $live }
        elseif (Test-Path -LiteralPath $live) { Remove-Item -LiteralPath $live -Force }   # file was new in the release
    }
    Ok "Files restored ($($list.Count))"
    $next = Join-Path $dir 'next'
    if (Test-Path -LiteralPath $next) {
        $liveNext = Join-Path $AppRoot 'frontend\.next'
        if (Test-Path -LiteralPath $liveNext) { Remove-Item -LiteralPath $liveNext -Recurse -Force }
        robocopy $next $liveNext /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
        if ($LASTEXITCODE -ge 8) { throw "Restoring .next failed (robocopy $LASTEXITCODE)." }
        Ok 'frontend\.next restored'
    }
    Push-Location -LiteralPath (Join-Path $AppRoot 'backend')
    try { & $PhpExe artisan optimize:clear | Out-Null; & $PhpExe artisan config:cache | Out-Null } finally { Pop-Location }
    Ok 'Laravel caches rebuilt'
}

# ---------------------------------------------------------------- manual rollback
if ($Rollback) {
    if (-not $BackupDir -or -not (Test-Path -LiteralPath (Join-Path $BackupDir 'files.txt'))) { throw 'Give -BackupDir: the release2-<time> folder printed by the deploy.' }
    Step "ROLLBACK code from $BackupDir (database left as it is: the old code ignores the new table)"
    Stop-Pools
    try { Restore-Code $BackupDir } finally { Start-Pools }
    Write-Host ''; Write-Host 'Rollback done. Database untouched (full dump db.dump is in the same folder if ever needed).' -ForegroundColor Green
    return
}

$t = Get-Date -Format 'yyyyMMdd-HHmmss'
$backup = Join-Path $BackupRoot "release2-$t"
$backend = Join-Path $AppRoot 'backend'

# ---------------------------------------------------------------- 1. preflight
Step '1. PREFLIGHT (changes nothing)'
$manifestPath = Join-Path $Stage 'MANIFEST.txt'
if (-not (Test-Path -LiteralPath $manifestPath)) { throw "MANIFEST.txt not found next to deploy.ps1 ($Stage). Extract the whole zip and run deploy.ps1 from that folder." }
$entries = @()
foreach ($line in (Get-Content -LiteralPath $manifestPath | Where-Object { $_.Trim() -ne '' })) {
    $hash, $base, $rel = $line -split "`t", 3
    $f = Join-Path $Stage $rel
    if (-not (Test-Path -LiteralPath $f)) { throw "Release folder is missing $rel" }
    if ((Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash -ne $hash) { throw "Hash mismatch (file damaged in transfer): $rel" }
    $entries += [pscustomobject]@{ Rel = $rel; Base = $base }
}
Ok "$($entries.Count) files match MANIFEST.txt"

foreach ($d in @('backend\artisan', 'backend\.env', 'frontend\package.json')) {
    if (-not (Test-Path -LiteralPath (Join-Path $AppRoot $d))) { throw "Not found: $AppRoot\$d" }
}
foreach ($p in @($ApiPool, $FrontendPool)) { if (-not (Test-Path "IIS:\AppPools\$p")) { throw "App pool not found: $p" } }
Ok 'App folders and both app pools exist'

# Live files: are they the version this release was built on?
$differ = @(); $already = 0
foreach ($e in $entries) {
    $live = Join-Path $AppRoot $e.Rel
    $exists = Test-Path -LiteralPath $live
    if ($e.Base -eq 'NEW') {
        if ($exists) { $differ += "$($e.Rel)  (new in this release but already on the server: will be replaced)" }
        continue
    }
    if (-not $exists) { $differ += "$($e.Rel)  (missing on the server: will be added)"; continue }
    $now = Get-NormHash $live
    if (($e.Base -split ',') -notcontains $now) {
        if ($now -eq (Get-NormHash (Join-Path $Stage $e.Rel))) { $already++ }
        else { $differ += "$($e.Rel)  (live copy differs from the expected version: will be replaced, old copy goes to the backup)" }
    }
}
if ($differ.Count -eq 0) { Ok 'Every live file is the expected version' } else { $differ | ForEach-Object { Warn $_ } }
if ($already -gt 0) { Ok "$already file(s) already identical to the release" }

# Read all output before looking at it: piping into Select-Object -First stops php early and gives a false exit code;
# quoted -r code is mangled by PowerShell 5.1.
$phpOut = @(& $PhpExe -v)
if ($LASTEXITCODE -ne 0 -or $phpOut.Count -eq 0) { throw "php not runnable (exit $LASTEXITCODE): pass -PhpExe <full path to php.exe>." }
Ok "$($phpOut[0])"
$npmVer = & $NpmCmd --version
if ($LASTEXITCODE -ne 0) { throw "npm not runnable: pass -NpmCmd <full path to npm.cmd>." }
Ok "npm $npmVer"

$envVals = Read-DotEnv (Join-Path $backend '.env')
if ($envVals['DB_CONNECTION'] -and $envVals['DB_CONNECTION'] -ne 'pgsql') { throw "DB_CONNECTION is '$($envVals['DB_CONNECTION'])', expected pgsql." }
$dbName = $envVals['DB_DATABASE']
if (-not $dbName) { throw 'DB_DATABASE missing in backend\.env' }
if ($envVals['APP_TIMEZONE'] -ne 'Asia/Kolkata') { Warn "APP_TIMEZONE in .env is '$($envVals['APP_TIMEZONE'])', not Asia/Kolkata (payroll:schema-check will stop the deploy)." }
$pgDump = Find-PgDump
if (-not $pgDump) { throw 'pg_dump not found: pass -PgDumpExe <full path to pg_dump.exe>.' }
$pgRestore = Join-Path (Split-Path $pgDump) 'pg_restore.exe'
Ok "pg_dump: $pgDump   database: $dbName"

$status = & { Push-Location -LiteralPath $backend; try { & $PhpExe artisan migrate:status } finally { Pop-Location } }
if ($LASTEXITCODE -ne 0) { throw 'php artisan migrate:status failed (database not reachable?).' }
$pending = @($status | Select-String 'Pending' | ForEach-Object { $_.Line.Trim() })
if ($pending.Count -gt 0) { $pending | ForEach-Object { Bad $_ }; throw 'Migrations are already pending on the server before this release: stop and check them first.' }
if ($status | Select-String $Migration) { Warn "$Migration is already recorded as run: migrate will have nothing to do." }
else { Ok "No pending migrations; this release adds $Migration (new table only)" }

if ($PreflightOnly) { Write-Host ''; Write-Host 'Preflight passed. Nothing live changed.' -ForegroundColor Green; return }

Write-Host ''
Write-Host 'Next: full database backup + file backup, then the site is stopped for the copy, migration and frontend build (a few minutes).' -ForegroundColor White
if ((Read-Host 'Type YES to deploy') -ne 'YES') { Write-Host 'Stopped by you. Nothing live changed.' -ForegroundColor Yellow; return }

# ---------------------------------------------------------------- 2. backup
Step "2. BACKUP -> $backup"
[IO.Directory]::CreateDirectory((Join-Path $backup 'files')) | Out-Null
$pgVars = @{ PGHOST = $envVals['DB_HOST']; PGPORT = $envVals['DB_PORT']; PGUSER = $envVals['DB_USERNAME']; PGPASSWORD = $envVals['DB_PASSWORD'] }
try {
    foreach ($k in $pgVars.Keys) { if ($pgVars[$k]) { Set-Item -Path "Env:$k" -Value $pgVars[$k] } }
    & $pgDump -Fc -d $dbName -f (Join-Path $backup 'db.dump')
    if ($LASTEXITCODE -ne 0) { throw 'pg_dump failed: nothing was changed.' }
} finally {
    foreach ($k in $pgVars.Keys) { Remove-Item -Path "Env:$k" -ErrorAction SilentlyContinue }
}
$listed = & $pgRestore --list (Join-Path $backup 'db.dump')
if ($LASTEXITCODE -ne 0 -or -not ($listed | Select-String 'cirt_payroll_master')) { throw 'Backup dump could not be verified: nothing was changed.' }
Ok ('Database dump verified (' + [math]::Round((Get-Item -LiteralPath (Join-Path $backup 'db.dump')).Length / 1MB, 1) + ' MB)')
$entries | ForEach-Object { $_.Rel } | Set-Content -LiteralPath (Join-Path $backup 'files.txt')
foreach ($e in $entries) {
    $live = Join-Path $AppRoot $e.Rel
    if (Test-Path -LiteralPath $live) { Copy-File $live (Join-Path $backup ('files\' + $e.Rel)) }
}
Ok 'Live copies of the replaced files saved'
$liveNext = Join-Path $AppRoot 'frontend\.next'
if (Test-Path -LiteralPath $liveNext) {
    robocopy $liveNext (Join-Path $backup 'next') /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw 'Backing up frontend\.next failed: nothing was changed.' }
    Ok 'frontend\.next saved'
}

# ---------------------------------------------------------------- 3. deploy
Step '3. DEPLOY'
$migrated = $false
try {
    Stop-Pools
    foreach ($e in $entries) { Copy-File (Join-Path $Stage $e.Rel) (Join-Path $AppRoot $e.Rel) }
    Ok "$($entries.Count) files copied"
    foreach ($e in ($entries | Where-Object { $_.Rel -like '*.php' })) {
        $out = & $PhpExe -l (Join-Path $AppRoot $e.Rel)   # result is on stdout; no 2>&1 (PS 5.1 + Stop turns stderr into a failure)
        if ($LASTEXITCODE -ne 0) { throw "Syntax error in $($e.Rel): $out" }
    }
    Ok 'php -l: no syntax errors'
    $migrated = $true
    Run $PhpExe @('artisan', 'migrate', '--force') 'Migration' $backend
    Run $PhpExe @('artisan', 'optimize:clear') 'optimize:clear' $backend
    Run $PhpExe @('artisan', 'config:cache') 'config:cache' $backend
    Run $PhpExe @('artisan', 'payroll:schema-check') 'payroll:schema-check' $backend
    $routes = & { Push-Location -LiteralPath $backend; try { & $PhpExe artisan route:list --path=retirement-benefits } finally { Pop-Location } }
    if (-not ($routes | Select-String 'retirement-benefits')) { throw 'New API route not registered.' }
    Ok 'API route payroll/master/{id}/retirement-benefits registered'
    Run $NpmCmd @('run', 'build') 'Frontend build (npm run build)' (Join-Path $AppRoot 'frontend')
    Start-Pools
} catch {
    Bad $_.Exception.Message
    Step 'AUTOMATIC ROLLBACK'
    try {
        if ($migrated) {
            Push-Location -LiteralPath $backend
            try {
                $ran = & $PhpExe artisan migrate:status | Select-String $Migration | Select-String 'Ran'
                if ($ran) { & $PhpExe artisan migrate:rollback --step=1 --force; Ok 'Add-only migration rolled back (the new table was still empty)' }
            } finally { Pop-Location }
        }
        Restore-Code $backup
    } finally { Start-Pools }
    Write-Host ''; Write-Host "Deploy FAILED and was rolled back. Backup kept in $backup" -ForegroundColor Red
    exit 1
}

Step 'DONE'
Push-Location -LiteralPath $backend
try { & $PhpExe artisan migrate:status | Select-String $Migration } finally { Pop-Location }
Write-Host "Backup folder (keep it until December payroll is closed): $backup" -ForegroundColor Green
Write-Host "Code rollback if needed:  powershell -ExecutionPolicy Bypass -File `"$Stage\deploy.ps1`" -Rollback -BackupDir `"$backup`"" -ForegroundColor Green
Write-Host ''
Write-Host 'Now in the browser (admin):' -ForegroundColor White
Write-Host '  1. Settings: DA 60, "Only for a past period", 01-04-2026 to 30-06-2026, Save (Apr-Jun at 60, Jul onwards stays 63).'
Write-Host '  2. Payroll Master 082 Devendra Singh: Custom CPF, fixed 0 (transport already 0).'
Write-Host '  3. Payroll Master 077 Rupali Vishal Lokhande: Transport 0 if she is not paid transport.'
Write-Host '  4. Sign out and sign in with an employee code (e.g. 065) to check code login.'
Write-Host '  5. Payroll Master > Deactivate on any employee: the dialog shows gratuity and leave encashment; Cancel (do not save).'

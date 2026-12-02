<#
CIRT Payroll Release 1 deploy (Run Payroll drafts follow the current Payroll Master).
Server: Windows + IIS, D:\CIRT Payroll (backend\, frontend\), app pools "CIRT Payroll API" and "CIRT Payroll Frontend".
Windows PowerShell 5.1 compatible. Run from an ELEVATED PowerShell. The database password is never asked for or printed:
pg_dump uses PGPASSFILE (or the default %APPDATA%\postgresql\pgpass.conf).

  .\release1-deploy.ps1 -ReleaseZip D:\CIRT-RELEASE1-2026-12.zip -DatabaseName <live db> -PreflightOnly   # checks only
  .\release1-deploy.ps1 -ReleaseZip D:\CIRT-RELEASE1-2026-12.zip -DatabaseName <live db>                  # deploy
  .\release1-deploy.ps1 -Rollback -BackupDir D:\CIRT-release-backups\release1-<time>                       # code rollback

Deploy order: 1 preflight (zip hashes vs MANIFEST, pools, php, npm, pg_dump) -> 2 backup (full pg_dump verified with
pg_restore --list, the live copy of every file the release replaces, frontend\.next) -> 3 migrate --pretend, type YES ->
4 stop pools, copy files, php -l, migrate --force, optimize:clear, config:cache, payroll:schema-check, npm run build,
start pools. Any failure in step 4 restores the files and .next, rolls the (add-only) migration back if it ran, and
starts the pools again.
The migration only ADDS two nullable columns and one new table; it writes no existing row.
#>
[CmdletBinding()]
param(
    [string]$ReleaseZip = 'D:\CIRT-RELEASE1-2026-12.zip',
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$StageRoot = 'D:\CIRT-release-stage',
    [string]$BackupRoot = 'D:\CIRT-release-backups',
    [string]$DatabaseName,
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
Import-Module WebAdministration
function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Bad([string]$t) { Write-Host "  [FAIL] $t" -ForegroundColor Red }
function Run([string]$exe, [string[]]$argList, [string]$what, [string]$cwd) {
    Push-Location $cwd
    try {
        & $exe @argList
        if ($LASTEXITCODE -ne 0) { throw "$what failed (exit $LASTEXITCODE)." }
    } finally { Pop-Location }
    Ok $what
}
function Find-PgDump {
    if ($PgDumpExe) { return $PgDumpExe }
    $c = Get-Command pg_dump -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    $hit = Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object Name -Descending |
        ForEach-Object { Join-Path $_.FullName 'bin\pg_dump.exe' } | Where-Object { Test-Path $_ } | Select-Object -First 1
    return $hit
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
    $list = Get-Content (Join-Path $dir 'files.txt')
    foreach ($rel in $list) {
        $live = Join-Path $AppRoot $rel
        $saved = Join-Path $dir ('files\' + $rel)
        if (Test-Path -LiteralPath $saved) { Copy-Item -LiteralPath $saved -Destination $live -Force }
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
    Push-Location (Join-Path $AppRoot 'backend')
    try { & $PhpExe artisan optimize:clear | Out-Null; & $PhpExe artisan config:cache | Out-Null } finally { Pop-Location }
    Ok 'Laravel caches rebuilt'
}

# ---------------------------------------------------------------- manual rollback
if ($Rollback) {
    if (-not $BackupDir -or -not (Test-Path (Join-Path $BackupDir 'files.txt'))) { throw 'Give -BackupDir: the release1-<time> folder printed by the deploy.' }
    Step "ROLLBACK code from $BackupDir (the database is left as it is: the old code works with the added column/table)"
    Stop-Pools
    Restore-Code $BackupDir
    Start-Pools
    Write-Host ''; Write-Host 'Rollback done. Database untouched (full dump is in the same folder if ever needed).' -ForegroundColor Green
    return
}

if (-not $DatabaseName) { throw 'Give -DatabaseName <live database name>.' }
$t = Get-Date -Format 'yyyyMMdd-HHmmss'
$stage = Join-Path $StageRoot "release1-$t"
$backup = Join-Path $BackupRoot "release1-$t"

# ---------------------------------------------------------------- 1. preflight
Step '1. PREFLIGHT (changes nothing)'
if (-not (Test-Path -LiteralPath $ReleaseZip)) { throw "Zip not found: $ReleaseZip" }
Ok ("Zip SHA-256 " + (Get-FileHash -LiteralPath $ReleaseZip -Algorithm SHA256).Hash + '  (must equal the hash printed on the build PC)')
New-Item -ItemType Directory -Force -Path $stage | Out-Null
Expand-Archive -LiteralPath $ReleaseZip -DestinationPath $stage
$manifest = Get-Content (Join-Path $stage 'MANIFEST.txt') | Where-Object { $_.Trim() -ne '' }
$files = @()
foreach ($line in $manifest) {
    $hash, $rel = $line -split '  ', 2
    $f = Join-Path $stage $rel
    if (-not (Test-Path -LiteralPath $f)) { throw "Zip is missing $rel" }
    if ((Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash -ne $hash) { throw "Hash mismatch: $rel" }
    $files += $rel
}
Ok "$($files.Count) files match MANIFEST.txt"
foreach ($p in @($ApiPool, $FrontendPool)) { if (-not (Test-Path "IIS:\AppPools\$p")) { throw "App pool not found: $p" } }
Ok 'Both app pools exist'
foreach ($d in @('backend\artisan', 'frontend\package.json')) { if (-not (Test-Path (Join-Path $AppRoot $d))) { throw "Not found: $AppRoot\$d" } }
& $PhpExe -r 'echo PHP_VERSION, PHP_EOL;'; & $NpmCmd --version
$pgDump = Find-PgDump
if (-not $pgDump) { throw 'pg_dump not found: pass -PgDumpExe.' }
$pgRestore = Join-Path (Split-Path $pgDump) 'pg_restore.exe'
Ok "pg_dump: $pgDump"
Push-Location (Join-Path $AppRoot 'backend')
try { & $PhpExe artisan migrate:status | Select-String '2026_12_01_100000|Pending' } finally { Pop-Location }
if ($PreflightOnly) { Write-Host ''; Write-Host "Preflight passed. Stage: $stage (nothing live changed)." -ForegroundColor Green; return }

# ---------------------------------------------------------------- 2. backup
Step "2. BACKUP -> $backup"
New-Item -ItemType Directory -Force -Path (Join-Path $backup 'files') | Out-Null
& $pgDump -Fc -d $DatabaseName -f (Join-Path $backup 'db.dump')
if ($LASTEXITCODE -ne 0) { throw 'pg_dump failed: nothing was changed.' }
$listed = & $pgRestore --list (Join-Path $backup 'db.dump')
if ($LASTEXITCODE -ne 0 -or -not ($listed | Select-String 'cirt_payroll_drafts')) { throw 'Backup dump could not be verified: nothing was changed.' }
Ok ('Database dump verified (' + [math]::Round((Get-Item (Join-Path $backup 'db.dump')).Length / 1MB, 1) + ' MB)')
$files | Set-Content (Join-Path $backup 'files.txt')
foreach ($rel in $files) {
    $live = Join-Path $AppRoot $rel
    if (Test-Path -LiteralPath $live) {
        $dest = Join-Path $backup ('files\' + $rel)
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $dest) | Out-Null
        Copy-Item -LiteralPath $live -Destination $dest
    }
}
Ok 'Live copies of the replaced files saved'
$liveNext = Join-Path $AppRoot 'frontend\.next'
if (Test-Path -LiteralPath $liveNext) {
    robocopy $liveNext (Join-Path $backup 'next') /E /R:2 /W:2 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw 'Backing up frontend\.next failed: nothing was changed.' }
    Ok 'frontend\.next saved'
}

# ---------------------------------------------------------------- 3. migration preview
Step '3. MIGRATION PREVIEW (add-only)'
$stageMigration = Join-Path $stage 'backend\database\migrations'
Push-Location (Join-Path $AppRoot 'backend')
try {
    Copy-Item (Join-Path $stageMigration '2026_12_01_100000_draft_master_sync_release1.php') 'database\migrations\' -Force
    & $PhpExe artisan migrate --pretend
} finally { Pop-Location }
if ((Read-Host 'Type YES to deploy (pools will be stopped)') -ne 'YES') {
    Remove-Item (Join-Path $AppRoot 'backend\database\migrations\2026_12_01_100000_draft_master_sync_release1.php') -Force
    Write-Host 'Stopped by you. Nothing live changed.' -ForegroundColor Yellow
    return
}

# ---------------------------------------------------------------- 4. deploy
Step '4. DEPLOY'
$migrated = $false
try {
    Stop-Pools
    foreach ($rel in $files) {
        $dest = Join-Path $AppRoot $rel
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $dest) | Out-Null
        Copy-Item -LiteralPath (Join-Path $stage $rel) -Destination $dest -Force
    }
    Ok "$($files.Count) files copied"
    foreach ($rel in ($files | Where-Object { $_ -like '*.php' })) {
        $out = & $PhpExe -l (Join-Path $AppRoot $rel) 2>&1
        if ($LASTEXITCODE -ne 0) { throw "Syntax error in ${rel}: $out" }
    }
    Ok 'php -l: no syntax errors'
    $backend = Join-Path $AppRoot 'backend'
    $migrated = $true
    Run $PhpExe @('artisan', 'migrate', '--force') 'Migration' $backend
    Run $PhpExe @('artisan', 'optimize:clear') 'optimize:clear' $backend
    Run $PhpExe @('artisan', 'config:cache') 'config:cache' $backend
    Run $PhpExe @('artisan', 'payroll:schema-check') 'payroll:schema-check' $backend
    Run $NpmCmd @('run', 'build') 'Frontend build (npm run build)' (Join-Path $AppRoot 'frontend')
    Start-Pools
} catch {
    Bad $_.Exception.Message
    Step 'AUTOMATIC ROLLBACK'
    try {
        if ($migrated) {
            Push-Location (Join-Path $AppRoot 'backend')
            try {
                $ran = & $PhpExe artisan migrate:status | Select-String '2026_12_01_100000_draft_master_sync_release1' | Select-String 'Ran'
                if ($ran) { & $PhpExe artisan migrate:rollback --step=1 --force; Ok 'Add-only migration rolled back (nothing had been written to it yet)' }
            } finally { Pop-Location }
        }
        Restore-Code $backup
    } finally { Start-Pools }
    Write-Host ''; Write-Host "Deploy FAILED and was rolled back. Backup kept in $backup" -ForegroundColor Red
    exit 1
}

Step 'DONE'
Push-Location (Join-Path $AppRoot 'backend')
try { & $PhpExe artisan migrate:status | Select-String '2026_12_01_100000' } finally { Pop-Location }
Write-Host "Backup folder (keep it until December payroll is closed): $backup" -ForegroundColor Green
Write-Host "Code rollback if needed:  .\release1-deploy.ps1 -Rollback -BackupDir `"$backup`"" -ForegroundColor Green

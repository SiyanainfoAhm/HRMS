<#
CIRT Payroll release deploy: server = Windows + IIS, D:\CIRT Payroll (backend\, frontend\),
app pools "CIRT Payroll API" and "CIRT Payroll Frontend". Windows PowerShell 5.1 compatible. Run from an ELEVATED PowerShell.

  .\deploy-release.ps1 -ReleaseZip D:\CIRT-RELEASE-2026-11.zip -PreflightOnly     # checks only, changes nothing
  .\deploy-release.ps1 -ReleaseZip D:\CIRT-RELEASE-2026-11.zip -BackupOnly        # preflight + full database dump + verification, then stops
  .\deploy-release.ps1 -ReleaseZip D:\CIRT-RELEASE-2026-11.zip                    # the real deploy
  .\deploy-release.ps1 -ReleaseZip D:\CIRT-RELEASE-2026-11.zip -FoldJulySpecialPay # the real deploy, with the July Special Pay fold after the backup

What it does, in this order (it stops at the first problem; before the pools are stopped nothing live has changed except one
read-only command file that is removed again if the run is abandoned):
  1. PREFLIGHT   zip + SHA-256 of every file against MANIFEST.txt, app pools exist, PHP >= 8.4 and Node/npm versions printed, .env has
                 APP_KEY and a non-default AUTH_SECRET (presence only, values are never printed), pg_dump / pg_restore / pgpass present.
  2. BACKUP      changed + deleted files, frontend\.next, and a FULL pg_dump of the live database (custom format) verified with
                 pg_restore --list. Any backup failure stops the run.
  2b. FOLD       (only with -FoldJulySpecialPay) moves the July 2026 draft's Special Pay into Special Allowance with the OLD code still running:
                 dry run shown (employee code, old -> new), you type FOLD to apply; stored gross / earnings / deductions / net are unchanged;
                 audit entries are written for admin@cirtindia.com. The change stays applied even if the deploy later stops before the migrations.
  3. AUDIT       php artisan payroll:retired-fields-audit (Special Pay, Std Licence Fee, Telephone Allowance): stops if anything is non-zero.
                 Skipped when neither the release nor the live server has the command.
  4. MIGRATIONS  php artisan migrate --pretend is shown; you must type YES to continue.
  5. DEPLOY      stop both pools, copy files, remove DELETE.txt files, composer install --no-dev (only if composer.json is in the release),
                 npm ci (only if package.json is in the release), php -l on every changed PHP file, php artisan migrate --force,
                 optimize:clear, config:cache, npm run build, start both pools.
  6. ROLLBACK    on ANY failure after the pools were stopped: files and .next restored from the backup, the database restored from the dump
                 (pg_restore --clean) if the migrations had started, caches cleared, pools started, and what was restored is printed.
  7. REPORT      php artisan migrate:status and the app pool status.
The data rollout (Quarters, October draft) is NOT part of this script.

The database password is never read, printed or put on a command line: use PGPASSFILE (or the default %APPDATA%\postgresql\pgpass.conf) or PGSERVICE.
#>
[CmdletBinding()]
param(
    [string]$ReleaseZip = 'D:\CIRT-RELEASE-2026-11.zip',
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$StageRoot = 'D:\CIRT-release-stage',
    [string]$BackupRoot = 'D:\CIRT-release-backups',
    [string]$ApiPool = 'CIRT Payroll API',
    [string]$FrontendPool = 'CIRT Payroll Frontend',
    [string]$PhpExe = 'php',
    [string]$NodeExe = 'node',
    [string]$NpmCmd = 'npm',
    [string]$ComposerCmd = 'composer',
    [string]$PgDumpExe,
    [string]$PgRestoreExe,
    [string]$ExpectedZipSha256,
    [switch]$PreflightOnly,
    [switch]$BackupOnly,
    [switch]$FoldJulySpecialPay,
    [switch]$SkipNpmCi
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0
if ($PreflightOnly -and $BackupOnly) { throw 'Choose -PreflightOnly or -BackupOnly, not both.' }
if ($FoldJulySpecialPay -and ($PreflightOnly -or $BackupOnly)) { throw '-FoldJulySpecialPay belongs to the real deploy: do not combine it with -PreflightOnly or -BackupOnly.' }

$script:RunId = Get-Date -Format 'yyyyMMdd-HHmmss'
$script:State = @{
    Backup = $null; Stage = $null; Index = @(); NextBacked = $false; PoolsStopped = $false; FilesCopied = $false
    MigrateStarted = $false; ComposerRan = $false; NpmRan = $false; TempAdded = (New-Object System.Collections.ArrayList); FoldApplied = $false; DumpFile = $null
    Db = $null; Manifest = @(); Delete = @()
}

# ------------------------------------------------------------------ helpers

function Say([string]$Text, [string]$Color = 'Gray') { Write-Host $Text -ForegroundColor $Color }
function Step([string]$Text) { Write-Host ''; Write-Host "== $Text" -ForegroundColor Cyan }
function Ok([string]$Text) { Write-Host "  [ OK ] $Text" -ForegroundColor Green }
function Warn([string]$Text) { Write-Host "  [WARN] $Text" -ForegroundColor Yellow }
function Bad([string]$Text) { Write-Host "  [FAIL] $Text" -ForegroundColor Red }

function Find-Tool([string]$Given, [string]$Exe) {
    if ($Given) { if (Test-Path -LiteralPath $Given -PathType Leaf) { return $Given } else { return $null } }
    $cmd = Get-Command $Exe -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    foreach ($base in @("$env:ProgramFiles\PostgreSQL", "${env:ProgramFiles(x86)}\PostgreSQL")) {
        if (Test-Path -LiteralPath $base) {
            $hit = Get-ChildItem -LiteralPath $base -Directory | Sort-Object Name -Descending | ForEach-Object { Join-Path (Join-Path $_.FullName 'bin') $Exe } | Where-Object { Test-Path -LiteralPath $_ } | Select-Object -First 1
            if ($hit) { return $hit }
        }
    }
    return $null
}

# Runs a native command, streams its output, returns @{ Code; Output }. Never throws on a non-zero exit: the caller decides.
function Run([string]$File, [string[]]$Arguments, [string]$WorkDir, [switch]$Quiet) {
    $lines = New-Object System.Collections.ArrayList
    $prev = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    if ($WorkDir) { Push-Location -LiteralPath $WorkDir }
    $code = -1
    try {
        & $File @Arguments 2>&1 | ForEach-Object {
            $t = "$_"
            [void]$lines.Add($t)
            if (-not $Quiet) { Write-Host "    $t" }
        }
        $code = $LASTEXITCODE
    } catch {
        [void]$lines.Add($_.Exception.Message)   # e.g. the tool was not found: reported as exit code -1
        $code = -1
    } finally {
        if ($WorkDir) { Pop-Location }
        $ErrorActionPreference = $prev
    }
    return @{ Code = $code; Output = ($lines -join "`n") }
}

function Need([hashtable]$Result, [string]$What) {
    if ($Result.Code -ne 0) { throw "$What failed (exit code $($Result.Code))." }
}

function RelPath([string]$Rel) { return ($Rel -replace '/', '\') }

# KEY=value from an env file, or $null. The value is returned to the caller and never printed here.
function Get-EnvValue([string]$File, [string]$Key) {
    if (-not (Test-Path -LiteralPath $File -PathType Leaf)) { return $null }
    $line = Get-Content -LiteralPath $File | Where-Object { $_ -match ('^\s*' + [regex]::Escape($Key) + '\s*=') } | Select-Object -Last 1
    if (-not $line) { return $null }
    return (($line -split '=', 2)[1]).Trim().Trim('"').Trim("'")
}

function Test-PoolExists([string]$Name) {
    try { [void](Get-WebAppPoolState -Name $Name -ErrorAction Stop); return $true } catch { return $false }
}

function Wait-Pool([string]$Name, [string]$State, [int]$Seconds = 90) {
    $end = (Get-Date).AddSeconds($Seconds)
    while ((Get-WebAppPoolState -Name $Name).Value -ne $State) {
        if ((Get-Date) -gt $end) { throw "App pool '$Name' did not reach state $State within $Seconds s." }
        Start-Sleep -Seconds 1
    }
}

function Stop-Pools {
    foreach ($p in @($FrontendPool, $ApiPool)) {
        if ((Get-WebAppPoolState -Name $p).Value -ne 'Stopped') { Stop-WebAppPool -Name $p }
    }
    foreach ($p in @($FrontendPool, $ApiPool)) { Wait-Pool $p 'Stopped' }
}

function Start-Pools {
    foreach ($p in @($ApiPool, $FrontendPool)) {
        if ((Get-WebAppPoolState -Name $p).Value -ne 'Started') { Start-WebAppPool -Name $p }
    }
    foreach ($p in @($ApiPool, $FrontendPool)) { Wait-Pool $p 'Started' }
}

function Show-Pools {
    foreach ($p in @($ApiPool, $FrontendPool)) { Say ("  {0,-24} {1}" -f $p, (Get-WebAppPoolState -Name $p).Value) }
}

$Backend = Join-Path $AppRoot 'backend'
$Frontend = Join-Path $AppRoot 'frontend'

# The full database backup, identical for the real deploy and for -BackupOnly: pg_dump (custom format), verified by
# pg_restore --list. Returns @{ Path; Hash; SizeMB }. Throws if the dump fails or cannot be read back.
function Backup-Database([string]$Dir) {
    $dump = Join-Path $Dir ("$($script:State.Db)-before-release.dump")
    Say "pg_dump -> $dump" 'Gray'
    $r = Run $script:PgDump @('--no-password', '--format=custom', '--no-owner', '--file', $dump, '--dbname', $script:State.Db) $null
    if ($r.Code -ne 0 -or -not (Test-Path -LiteralPath $dump) -or (Get-Item -LiteralPath $dump).Length -lt 1024) { throw 'The database backup failed. NOTHING was changed.' }
    $list = Run $script:PgRestore @('--list', $dump) $null -Quiet
    if ($list.Code -ne 0 -or $list.Output.Length -lt 100) { throw 'The database dump could not be read back (pg_restore --list failed). NOTHING was changed.' }
    $hash = (Get-FileHash -LiteralPath $dump -Algorithm SHA256).Hash
    $mb = (Get-Item -LiteralPath $dump).Length / 1MB
    Ok ("database dump verified: {0:N1} MB, SHA-256 {1}" -f $mb, $hash)
    return @{ Path = $dump; Hash = $hash; SizeMB = $mb }
}

# A command file of the release that must run BEFORE the new code is deployed (the old code is still live): install just that file,
# remember it if it was not there, and take it out again if the run is abandoned or rolled back.
function Install-TempCommand([string]$Rel) {
    $stageFile = Join-Path $script:State.Stage (RelPath $Rel)
    $live = Join-Path $AppRoot (RelPath $Rel)
    if (-not (Test-Path -LiteralPath $stageFile)) { throw "The release does not contain $Rel." }
    if (-not (Test-Path -LiteralPath $live)) { [void]$script:State.TempAdded.Add($live) }
    $dir = Split-Path -Parent $live
    if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    Copy-Item -LiteralPath $stageFile -Destination $live -Force
}

function Remove-TempCommands {
    foreach ($f in @($script:State.TempAdded)) { if (Test-Path -LiteralPath $f) { Remove-Item -LiteralPath $f -Force } }
    $script:State.TempAdded.Clear()
}

# ------------------------------------------------------------------ rollback

function Invoke-Rollback([string]$Reason) {
    Write-Host ''
    Write-Host "################ ROLLBACK ################" -ForegroundColor Red
    Say "Reason: $Reason" 'Red'
    $done = New-Object System.Collections.ArrayList
    $problems = New-Object System.Collections.ArrayList
    try { Stop-Pools } catch { [void]$problems.Add("could not stop the pools cleanly: $($_.Exception.Message)") }

    # 1. files
    try {
        $restored = 0; $removed = 0
        foreach ($e in $script:State.Index) {
            $live = Join-Path $AppRoot (RelPath $e.Path)
            if ($e.Existed) {
                $src = Join-Path (Join-Path $script:State.Backup 'files') (RelPath $e.Path)
                $dir = Split-Path -Parent $live
                if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
                Copy-Item -LiteralPath $src -Destination $live -Force
                $restored++
            } elseif (Test-Path -LiteralPath $live -PathType Leaf) {
                Remove-Item -LiteralPath $live -Force
                $removed++
            }
        }
        Remove-TempCommands
        [void]$done.Add("files: $restored restored from the backup, $removed newly added file(s) removed")
    } catch { [void]$problems.Add("FILES NOT FULLY RESTORED: $($_.Exception.Message)") }

    # 2. frontend\.next
    if ($script:State.NextBacked) {
        try {
            $next = Join-Path $Frontend '.next'
            if (Test-Path -LiteralPath $next) { Remove-Item -LiteralPath $next -Recurse -Force }
            $rc = Run 'robocopy' @((Join-Path $script:State.Backup 'next'), $next, '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/R:1', '/W:1') $null -Quiet
            if ($rc.Code -ge 8) { throw "robocopy exit code $($rc.Code)" }
            [void]$done.Add('frontend\.next restored from the backup')
        } catch { [void]$problems.Add("FRONTEND .next NOT RESTORED: $($_.Exception.Message)") }
    }

    # 3. dependencies (only if this run changed them)
    if ($script:State.ComposerRan) {
        $r = Run $ComposerCmd @('install', '--no-dev', '--no-interaction', '--optimize-autoloader') $Backend
        if ($r.Code -eq 0) { [void]$done.Add('composer install re-run with the restored composer.lock') } else { [void]$problems.Add('composer install FAILED during rollback') }
    }
    if ($script:State.NpmRan) {
        $r = Run $NpmCmd @('ci') $Frontend
        if ($r.Code -eq 0) { [void]$done.Add('npm ci re-run with the restored package-lock.json') } else { [void]$problems.Add('npm ci FAILED during rollback') }
    }

    # 4. database: only if the migrations had started (otherwise the database was never touched)
    if ($script:State.MigrateStarted) {
        try {
            Say "Restoring the database from $($script:State.DumpFile) ..." 'Yellow'
            $r = Run $script:PgRestore @('--no-password', '--clean', '--if-exists', '--no-owner', '--no-privileges', '--single-transaction', '--dbname', $script:State.Db, $script:State.DumpFile) $null
            if ($r.Code -ne 0) { throw "pg_restore exit code $($r.Code)" }
            [void]$done.Add("database '$($script:State.Db)' restored from the pre-deploy dump")
            if ($script:State.FoldApplied) { [void]$done.Add('the July Special Pay fold was undone too (the dump was taken before it): run the deploy with -FoldJulySpecialPay again') }
        } catch { [void]$problems.Add("DATABASE NOT RESTORED: $($_.Exception.Message). Restore it by hand from $($script:State.DumpFile)") }
    } else {
        [void]$done.Add('database: not restored because the migrations had not started (it was never changed)')
    }

    # 5. caches + pools
    try {
        [void](Run $PhpExe @('artisan', 'optimize:clear') $Backend -Quiet)
        [void](Run $PhpExe @('artisan', 'config:cache') $Backend -Quiet)
        [void]$done.Add('Laravel caches cleared and config re-cached')
    } catch { [void]$problems.Add("caches: $($_.Exception.Message)") }
    try { Start-Pools; [void]$done.Add('both app pools started') } catch { [void]$problems.Add("POOLS NOT STARTED: $($_.Exception.Message). Start them in IIS Manager.") }

    Write-Host ''
    Write-Host 'WHAT WAS RESTORED:' -ForegroundColor Yellow
    foreach ($d in $done) { Write-Host "  - $d" -ForegroundColor Yellow }
    if ($problems.Count -gt 0) {
        Write-Host 'PROBLEMS DURING ROLLBACK (act on these):' -ForegroundColor Red
        foreach ($p in $problems) { Write-Host "  ! $p" -ForegroundColor Red }
    }
    Write-Host "Backup folder (keep it): $($script:State.Backup)" -ForegroundColor Yellow
    Show-Pools
}

# ------------------------------------------------------------------ main

$failures = New-Object System.Collections.ArrayList
$script:AuditCmdRel = 'backend\app\Console\Commands\RetiredPayrollFieldsAudit.php'

try {
    # ============================================================== 1. PREFLIGHT
    Step '1. Preflight (changes nothing)'
    Say "Run id $script:RunId. Make sure NOBODY is editing payroll during this release (maintenance window)." 'Yellow'

    if (-not (Test-Path -LiteralPath $ReleaseZip -PathType Leaf)) { throw "Release zip not found: $ReleaseZip" }
    $zipHash = (Get-FileHash -LiteralPath $ReleaseZip -Algorithm SHA256).Hash
    Ok "zip found, SHA-256 $zipHash"
    if ($ExpectedZipSha256) {
        if ($zipHash -ieq $ExpectedZipSha256.Trim()) { Ok 'zip SHA-256 matches the expected value' } else { Bad 'zip SHA-256 does NOT match the expected value'; [void]$failures.Add('zip hash mismatch') }
    } else { Warn 'no -ExpectedZipSha256 given: compare the hash above with the one printed when the zip was built' }

    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $stage = Join-Path $StageRoot ("release-$script:RunId")
    if (-not (Test-Path -LiteralPath $StageRoot)) { New-Item -ItemType Directory -Path $StageRoot | Out-Null }
    [IO.Compression.ZipFile]::ExtractToDirectory($ReleaseZip, $stage)
    $script:State.Stage = $stage
    Ok "extracted to $stage"

    $manifestFile = Join-Path $stage 'MANIFEST.txt'
    $deleteFile = Join-Path $stage 'DELETE.txt'
    if (-not (Test-Path -LiteralPath $manifestFile)) { throw 'MANIFEST.txt is missing from the release.' }
    $manifest = @()
    foreach ($line in Get-Content -LiteralPath $manifestFile) {
        if ($line -match '^\s*(#|$)') { continue }
        if ($line -notmatch '^([0-9A-Fa-f]{64})  (.+)$') { throw "Unreadable MANIFEST line: $line" }
        $manifest += [pscustomobject]@{ Hash = $Matches[1].ToUpper(); Path = $Matches[2].Trim() }
    }
    $delete = @()
    if (Test-Path -LiteralPath $deleteFile) { foreach ($line in Get-Content -LiteralPath $deleteFile) { if ($line -match '^\s*(#|$)') { continue }; $delete += $line.Trim() } }
    foreach ($p in ($manifest.Path + $delete)) {
        if ($p -match '(^|[\\/])\.\.([\\/]|$)' -or $p -match '^[A-Za-z]:' -or $p -match '^[\\/]' -or $p -notmatch '^((backend|frontend)[\\/]|database[\\/]sql[\\/][A-Za-z0-9_.-]+\.sql$)') { throw "Path outside backend\ / frontend\ / database\sql\ in the release: $p" }
    }
    $script:State.Manifest = $manifest
    $script:State.Delete = $delete

    $bad = 0
    foreach ($m in $manifest) {
        $f = Join-Path $stage (RelPath $m.Path)
        if (-not (Test-Path -LiteralPath $f -PathType Leaf)) { Bad "missing in the zip: $($m.Path)"; $bad++; continue }
        if ((Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash -ne $m.Hash) { Bad "hash mismatch: $($m.Path)"; $bad++ }
    }
    $listed = @{}; foreach ($m in $manifest) { $listed[(RelPath $m.Path).ToLower()] = 1 }
    foreach ($f in (Get-ChildItem -LiteralPath $stage -Recurse -File)) {
        $rel = $f.FullName.Substring($stage.Length).TrimStart('\')
        if ($rel -in @('MANIFEST.txt', 'DELETE.txt')) { continue }
        if (-not $listed.ContainsKey($rel.ToLower())) { Bad "file in the zip but not in MANIFEST.txt: $rel"; $bad++ }
    }
    if ($bad -eq 0) { Ok "all $($manifest.Count) files match MANIFEST.txt; $($delete.Count) file(s) to delete" } else { [void]$failures.Add("$bad manifest problem(s)") }

    foreach ($d in @($AppRoot, $Backend, $Frontend)) {
        if (Test-Path -LiteralPath $d -PathType Container) { Ok "found $d" } else { Bad "missing $d"; [void]$failures.Add("missing $d") }
    }

    try {
        Import-Module WebAdministration -ErrorAction Stop
        foreach ($p in @($ApiPool, $FrontendPool)) {
            if (Test-PoolExists $p) { Ok "app pool '$p' exists ($((Get-WebAppPoolState -Name $p).Value))" } else { Bad "app pool '$p' not found"; [void]$failures.Add("pool $p") }
        }
    } catch { Bad "IIS module / pools: $($_.Exception.Message) (run elevated, IIS management scripts installed)"; [void]$failures.Add('IIS') }

    $phpV = Run $PhpExe @('-r', 'echo PHP_VERSION;') $null -Quiet
    if ($phpV.Code -ne 0) { Bad "cannot run '$PhpExe'"; [void]$failures.Add('php') }
    else {
        $v = $phpV.Output.Trim()
        if ([version]($v -replace '^(\d+\.\d+(\.\d+)?).*$', '$1') -ge [version]'8.4') { Ok "PHP $v" } else { Bad "PHP $v is below 8.4"; [void]$failures.Add('php version') }
    }
    $nodeV = Run $NodeExe @('-v') $null -Quiet
    if ($nodeV.Code -eq 0) { Ok "Node $($nodeV.Output.Trim())" } else { Bad "cannot run '$NodeExe'"; [void]$failures.Add('node') }
    $npmV = Run $NpmCmd @('-v') $null -Quiet
    if ($npmV.Code -eq 0) { Ok "npm $($npmV.Output.Trim())" } else { Bad "cannot run '$NpmCmd'"; [void]$failures.Add('npm') }

    # .env checks: presence only, values are never printed
    $beEnv = Join-Path $Backend '.env'
    $appKey = Get-EnvValue $beEnv 'APP_KEY'
    if ($appKey) { Ok 'backend\.env has an APP_KEY' } else { Bad 'backend\.env has no APP_KEY'; [void]$failures.Add('APP_KEY') }
    $tz = Get-EnvValue $beEnv 'APP_TIMEZONE'
    if ($tz -eq 'Asia/Kolkata') { Ok 'APP_TIMEZONE is Asia/Kolkata' } else { Warn 'APP_TIMEZONE is not Asia/Kolkata (quarter / effective dates use the server date)' }
    $secret = $null; $secretFile = $null
    foreach ($n in @('.env.local', '.env.production.local', '.env.production', '.env')) {
        $s = Get-EnvValue (Join-Path $Frontend $n) 'AUTH_SECRET'
        if ($s) { $secret = $s; $secretFile = $n; break }
    }
    if (-not $secret) { Bad 'no AUTH_SECRET in frontend\.env.local (or .env.production*): sessions would not work'; [void]$failures.Add('AUTH_SECRET') }
    elseif ($secret -eq 'hrms-dev-session-secret-only' -or $secret -match '^(changeme|secret|password|test|dev)') { Bad "AUTH_SECRET in frontend\$secretFile is a default / placeholder value"; [void]$failures.Add('AUTH_SECRET default') }
    elseif ($secret.Length -lt 16) { Bad "AUTH_SECRET in frontend\$secretFile is shorter than 16 characters"; [void]$failures.Add('AUTH_SECRET short') }
    else { Ok "frontend\$secretFile has a non-default AUTH_SECRET" }

    $script:PgDump = Find-Tool $PgDumpExe 'pg_dump.exe'
    $script:PgRestore = Find-Tool $PgRestoreExe 'pg_restore.exe'
    if ($script:PgDump) { Ok "pg_dump: $script:PgDump" } else { Bad 'pg_dump.exe not found (pass -PgDumpExe)'; [void]$failures.Add('pg_dump') }
    if ($script:PgRestore) { Ok "pg_restore: $script:PgRestore" } else { Bad 'pg_restore.exe not found (pass -PgRestoreExe)'; [void]$failures.Add('pg_restore') }
    $db = Get-EnvValue $beEnv 'DB_DATABASE'
    if (-not $db) { Bad 'DB_DATABASE not found in backend\.env'; [void]$failures.Add('DB_DATABASE') } else { $script:State.Db = $db; Ok "database name from backend\.env: $db" }
    if (-not $env:PGHOST) { $h = Get-EnvValue $beEnv 'DB_HOST'; if ($h) { $env:PGHOST = $h } }
    if (-not $env:PGPORT) { $p = Get-EnvValue $beEnv 'DB_PORT'; if ($p) { $env:PGPORT = $p } }
    if (-not $env:PGUSER) { $u = Get-EnvValue $beEnv 'DB_USERNAME'; if ($u) { $env:PGUSER = $u } }
    $pgpass = if ($env:PGPASSFILE) { $env:PGPASSFILE } else { Join-Path $env:APPDATA 'postgresql\pgpass.conf' }
    if ($env:PGSERVICE) { Ok 'PGSERVICE is set (password handled by the service file)' }
    elseif (Test-Path -LiteralPath $pgpass -PathType Leaf) { Ok "pgpass file present: $pgpass (contents not read)" }
    else { Bad "no pgpass file ($pgpass) and no PGSERVICE: the backup cannot authenticate without a password on the command line"; [void]$failures.Add('pgpass') }
    if ($env:PGPASSWORD -and -not $env:PGPASSFILE -and -not $env:PGSERVICE) { Warn 'PGPASSWORD is set; it is never printed, but prefer PGPASSFILE' }
    Ok "database connection: host=$($env:PGHOST) port=$($env:PGPORT) user=$($env:PGUSER)"

    $needComposer = $manifest.Path -contains 'backend/composer.json' -or $manifest.Path -contains 'backend\composer.json'
    $needNpm = ($manifest.Path -contains 'frontend/package.json' -or $manifest.Path -contains 'frontend\package.json') -and -not $SkipNpmCi
    if ($needComposer) { if (Get-Command $ComposerCmd -ErrorAction SilentlyContinue) { Ok 'composer found (composer.json is in the release)' } else { Bad 'composer.json is in the release but composer was not found'; [void]$failures.Add('composer') } } else { Ok 'composer.json unchanged: composer install will be skipped' }
    if ($needNpm) { Ok 'package.json is in the release: npm ci will run (needs access to the npm registry)' } elseif ($SkipNpmCi) { Warn 'npm ci will be SKIPPED (-SkipNpmCi) although package.json is in the release' } else { Ok 'package.json unchanged: npm ci will be skipped' }

    foreach ($drive in @($AppRoot, $BackupRoot)) {
        try { $letter = (Split-Path -Qualifier $drive).TrimEnd(':'); $free = [math]::Round((Get-PSDrive -Name $letter).Free / 1GB, 1); if ($free -lt 2) { Warn "only $free GB free on ${letter}:" } else { Ok "$free GB free on ${letter}:" } } catch { }
    }

    if ($failures.Count -gt 0) { throw ("Preflight failed: " + ($failures -join '; ')) }
    Ok 'preflight passed'
    Say ("Release: {0} file(s) to copy, {1} to delete, composer {2}, npm ci {3}." -f $manifest.Count, $delete.Count, $(if ($needComposer) { 'yes' } else { 'no' }), $(if ($needNpm) { 'yes' } else { 'no' }))
    if ($PreflightOnly) { Say 'Preflight only: nothing was changed.' 'Green'; return }

    if ($BackupOnly) {
        # Same dump and same verification as the real deploy, then stop: no file backup, no audit, no pools, no copy, no migration.
        Step 'Backup only: full database dump (nothing else is done)'
        $dbBackupDir = Join-Path $BackupRoot ("db-backup-$script:RunId")
        New-Item -ItemType Directory -Path $dbBackupDir -Force | Out-Null
        $res = Backup-Database $dbBackupDir
        Write-Host ''
        Write-Host 'DATABASE BACKUP DONE' -ForegroundColor Green
        Write-Host "  file   : $($res.Path)"
        Write-Host "  SHA-256: $($res.Hash)"
        Write-Host ("  size   : {0:N1} MB" -f $res.SizeMB)
        Say 'Nothing else was done: no file replaced, no app pool touched, no migration run. (The preflight extracted the release zip into the stage folder, which is harmless.)' 'Yellow'
        return
    }

    # ============================================================== 2. BACKUP
    Step '2. Backup (files, frontend\.next, full database dump)'
    $backup = Join-Path $BackupRoot ("release-$script:RunId")
    New-Item -ItemType Directory -Path (Join-Path $backup 'files') -Force | Out-Null
    $script:State.Backup = $backup
    $index = @()
    foreach ($p in ($manifest.Path + $delete)) {
        $live = Join-Path $AppRoot (RelPath $p)
        if (Test-Path -LiteralPath $live -PathType Leaf) {
            $dst = Join-Path (Join-Path $backup 'files') (RelPath $p)
            New-Item -ItemType Directory -Path (Split-Path -Parent $dst) -Force | Out-Null
            Copy-Item -LiteralPath $live -Destination $dst -Force
            $index += [pscustomobject]@{ Path = $p; Existed = $true }
        } else {
            $index += [pscustomobject]@{ Path = $p; Existed = $false }
        }
    }
    $script:State.Index = $index
    $index | ForEach-Object { '{0},{1}' -f $_.Existed, $_.Path } | Set-Content -LiteralPath (Join-Path $backup 'backup-index.csv')
    Ok ("files backed up: {0} existing file(s) copied, {1} new file(s) noted" -f @($index | Where-Object { $_.Existed }).Count, @($index | Where-Object { -not $_.Existed }).Count)

    $next = Join-Path $Frontend '.next'
    if (Test-Path -LiteralPath $next) {
        $rc = Run 'robocopy' @($next, (Join-Path $backup 'next'), '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/R:1', '/W:1') $null -Quiet
        if ($rc.Code -ge 8) { throw "Backup of frontend\.next failed (robocopy exit code $($rc.Code))." }
        $script:State.NextBacked = $true
        Ok 'frontend\.next backed up'
    } else { Warn 'frontend\.next does not exist: nothing to back up' }

    $script:State.DumpFile = (Backup-Database $backup).Path

    # ============================================================== 2b. JULY SPECIAL PAY FOLD (optional)
    if ($FoldJulySpecialPay) {
        Step '2b. July 2026 Special Pay -> Special Allowance (the old code is still running)'
        # payroll:fold-special-pay needs nothing that the old code lacks (the user model and the draft tables). Only its file is installed now.
        Install-TempCommand 'backend\app\Console\Commands\FoldSpecialPayIntoSpecialAllowance.php'
        $foldArgs = @('artisan', 'payroll:fold-special-pay', '--year=2026', '--month=7', '--user=admin@cirtindia.com')   # default note: Special Pay moved to Special Allowance (field removed)
        Say 'Dry run first (nothing is saved):' 'Gray'
        $dry = Run $PhpExe $foldArgs $Backend
        $dryText = $dry.Output -replace "\x1B\[[0-9;]*m", ''
        if ($dry.Code -ne 0 -or $dryText -notmatch 'Dry run: rolled back' -or $dryText -notmatch 'Stored totals identical') {
            Remove-TempCommands
            throw 'The fold dry run failed, or did not confirm that the stored totals stay identical (see above). NOTHING was changed or deployed.'
        }
        if ($dryText -notmatch 'Moved Special Pay of (\d+) employee\(s\), total ([\d,]+)\.') { Remove-TempCommands; throw 'Could not read the dry-run summary (see above). NOTHING was changed or deployed.' }
        $foldCount = [int]$Matches[1]
        $foldTotal = $Matches[2]
        if ($foldCount -eq 0) {
            Ok 'nothing to fold (July has no Special Pay left)'
        } else {
            Say ("The dry run would move Special Pay of {0} employee(s), total {1}. Expected: 3 employees, 1,400 (200 + 1,000 + 200)." -f $foldCount, $foldTotal) 'Yellow'
            if ($foldCount -ne 3 -or $foldTotal -ne '1,400') { Warn 'The dry run differs from the 3 rows / 1,400 you reported. Read the lines above before you continue.' }
            $fold = Read-Host 'Type FOLD (capitals) to APPLY this to the live database now, anything else to stop'
            if ($fold -cne 'FOLD') { Remove-TempCommands; Say 'Stopped by you. Nothing was changed or deployed.' 'Yellow'; return }
            $ap = Run $PhpExe ($foldArgs + '--apply') $Backend
            $apText = $ap.Output -replace "\x1B\[[0-9;]*m", ''
            if ($ap.Code -ne 0 -or $apText -notmatch 'Saved; draft is now v') {
                Remove-TempCommands
                throw 'The fold --apply did not report success (see above). It runs in one transaction, so nothing should have changed: check with the dry run before anything else.'
            }
            $script:State.FoldApplied = $true
            Ok 'fold applied (stored totals unchanged, audit entries written)'
            $chk = Run $PhpExe $foldArgs $Backend -Quiet
            if ($chk.Code -ne 0 -or ($chk.Output -replace "\x1B\[[0-9;]*m", '') -notmatch 'Moved Special Pay of 0 employee') {
                Remove-TempCommands
                throw 'After the fold, a second dry run still finds Special Pay to move. The fold stays applied; investigate before deploying.'
            }
            Ok 'second dry run: nothing left to fold'
        }
    }

    # ============================================================== 3. AUDIT
    Step '3. Retired fields audit (Special Pay, Std Licence Fee, Telephone Allowance)'
    # The audit only reads. When the release carries the command, install just that file now; otherwise use the live copy if there is
    # one; a release without it on a server without it skips this step (it belongs to the release that retired those fields).
    $auditInRelease = Test-Path -LiteralPath (Join-Path $stage (RelPath $script:AuditCmdRel))
    $auditOnLive = Test-Path -LiteralPath (Join-Path $AppRoot (RelPath $script:AuditCmdRel))
    if (-not $auditInRelease -and -not $auditOnLive) {
        Warn 'skipped: the release does not contain the audit command and the live server does not have it'
    } else {
        if ($auditInRelease) { Install-TempCommand $script:AuditCmdRel } else { Say '  (the release does not contain the audit command: running the live copy)' }
        $a = Run $PhpExe @('artisan', 'payroll:retired-fields-audit') $Backend
        if ($a.Code -ne 0) {
            Remove-TempCommands
            throw 'The audit lists non-zero values (see above). Move them to Special Allowance first. NOTHING was deployed.'
        }
        Ok 'audit clean'
    }

    # ============================================================== 4. MIGRATIONS (pretend)
    Step '4. Pending migrations (pretend: nothing is run)'
    $stageMig = Join-Path $stage 'backend\database\migrations'
    if (Test-Path -LiteralPath $stageMig) {
        $pre = Run $PhpExe @('artisan', 'migrate', '--pretend', '--path', $stageMig, '--realpath') $Backend
        if ($pre.Code -ne 0) {
            Remove-TempCommands
            throw 'migrate --pretend failed (see above). NOTHING was deployed.'
        }
    } else { Say '  (the release has no migration files)' }
    Write-Host ''
    Write-Host 'The pools will now be STOPPED and the release deployed. A failure rolls everything back from:' -ForegroundColor Yellow
    Write-Host "  $backup" -ForegroundColor Yellow
    $answer = Read-Host 'Type YES (capitals) to continue, anything else to abort'
    if ($answer -cne 'YES') {
        Remove-TempCommands
        if ($script:State.FoldApplied) { Say 'Aborted by you. The July Special Pay fold WAS applied and stays applied (totals unchanged, audited); nothing else was deployed.' 'Yellow' }
        else { Say 'Aborted by you. Nothing was deployed (the temporary command files were removed again).' 'Yellow' }
        return
    }

    # ============================================================== 5. DEPLOY
    Step '5. Deploy'
    try {
        Say 'stopping app pools ...'
        Stop-Pools
        $script:State.PoolsStopped = $true
        Ok 'both pools stopped'

        $copied = 0
        foreach ($m in $manifest) {
            $src = Join-Path $stage (RelPath $m.Path)
            $dst = Join-Path $AppRoot (RelPath $m.Path)
            $dir = Split-Path -Parent $dst
            if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
            Copy-Item -LiteralPath $src -Destination $dst -Force
            $copied++
        }
        $script:State.FilesCopied = $true
        Ok "$copied file(s) copied"
        foreach ($p in $delete) {
            $f = Join-Path $AppRoot (RelPath $p)
            if (Test-Path -LiteralPath $f -PathType Leaf) { Remove-Item -LiteralPath $f -Force; Say "  deleted $p" }
        }
        if ($delete.Count -gt 0) { Ok "$($delete.Count) file(s) deleted" }

        if ($needComposer) {
            $script:State.ComposerRan = $true
            Need (Run $ComposerCmd @('install', '--no-dev', '--no-interaction', '--optimize-autoloader') $Backend) 'composer install'
            Ok 'composer install done'
        }
        if ($needNpm) {
            $script:State.NpmRan = $true
            Need (Run $NpmCmd @('ci') $Frontend) 'npm ci'
            Ok 'npm ci done'
        }

        $php = @($manifest | Where-Object { $_.Path -like '*.php' })
        $lintFail = 0
        foreach ($m in $php) {
            $r = Run $PhpExe @('-l', (Join-Path $AppRoot (RelPath $m.Path))) $null -Quiet
            if ($r.Code -ne 0) { Bad "php -l failed: $($m.Path)"; Write-Host "    $($r.Output)"; $lintFail++ }
        }
        if ($lintFail -gt 0) { throw "$lintFail PHP file(s) failed php -l." }
        Ok "php -l passed for $($php.Count) PHP file(s)"

        $script:State.MigrateStarted = $true
        Need (Run $PhpExe @('artisan', 'migrate', '--force') $Backend) 'php artisan migrate --force'
        Ok 'migrations applied'

        Need (Run $PhpExe @('artisan', 'optimize:clear') $Backend) 'php artisan optimize:clear'
        Need (Run $PhpExe @('artisan', 'config:cache') $Backend) 'php artisan config:cache'
        Ok 'caches cleared, config cached'

        Need (Run $NpmCmd @('run', 'build') $Frontend) 'npm run build'
        if (-not (Test-Path -LiteralPath (Join-Path $Frontend '.next\BUILD_ID'))) { throw 'npm run build did not produce frontend\.next\BUILD_ID.' }
        Ok 'frontend built'

        Start-Pools
        Ok 'both pools started'
    } catch {
        Invoke-Rollback $_.Exception.Message
        throw
    }

    # ============================================================== 7. REPORT
    Step '7. Result'
    Write-Host 'php artisan migrate:status' -ForegroundColor Cyan
    [void](Run $PhpExe @('artisan', 'migrate:status') $Backend)
    Write-Host 'App pools:' -ForegroundColor Cyan
    Show-Pools
    Write-Host ''
    Write-Host "RELEASE DEPLOYED. Backup kept at $backup (keep it until the next payroll month is closed)." -ForegroundColor Green
    Say 'Next: .\verify-release.ps1 (read-only). The data rollout (Quarters, October draft) is a separate step.'
} catch {
    Write-Host ''
    Write-Host "STOPPED: $($_.Exception.Message)" -ForegroundColor Red
    if (-not $script:State.PoolsStopped -and -not $script:State.FilesCopied) { Say 'No live file was replaced and the pools were not touched.' 'Yellow' }
    if ($script:State.FoldApplied -and -not $script:State.MigrateStarted) { Say 'NOTE: the July Special Pay fold WAS applied to the database and stays applied (stored totals unchanged, audit entries written). A re-run does not need it again.' 'Yellow' }
    exit 1
}

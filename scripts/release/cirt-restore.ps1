<#
CIRT Payroll RESTORE: brings the system back from a backup made by cirt-full-backup.ps1.
Windows PowerShell 5.1 compatible. Run from an ELEVATED PowerShell.

A) NEW SERVER (move the system): everything from one full backup (folder or .zip)
     powershell -ExecutionPolicy Bypass -File .\cirt-restore.ps1 -Backup "E:\CIRT-FULL-SERVER1-20261216-100000.zip"
   Install first (the script checks them and says what is missing): IIS with the same features as the old server
   (CGI/FastCGI, URL Rewrite, Application Request Routing, iisnode or HttpPlatformHandler, whichever the old server had),
   PHP (same version, same extensions), Node.js (same major version), PostgreSQL (same or newer version).
   Order: checks (nothing changed) -> you type YES -> copy the application with its .env files -> create the database
   user and database and restore it -> compare row counts -> Laravel caches -> frontend build -> IIS FastCGI / app pools /
   sites / folder permissions -> Windows services and scheduled tasks -> start -> address checks -> report.

B) SAME SERVER, DATABASE ONLY (go back to a backup; everything entered after it is lost)
     powershell -ExecutionPolicy Bypass -File .\cirt-restore.ps1 -DatabaseOnly -Backup "D:\CIRT-DB-Backups\cirt-payroll-<db>-<date>.dump"
     (-Backup can also be a full backup folder / .zip: then its database is used)
   Takes a safety backup of the current database first, stops the app pools, restores, starts them again.
   If the restore fails, the safety backup is put back.

Options: -AppRoot <folder> (default: as on the old server), -DatabaseName / -DbHost / -DbPort (written into backend\.env),
-PgSuperUser (default postgres), -PhpExe, -PhpCgiExe, -PgBin, -NpmCmd, -Force (an existing app folder / site / pool is
replaced; the old folder is kept beside it), -ReplaceDatabase (an existing database of that name is dropped first),
-StopConflictingSites (stops other IIS sites using the same port, e.g. Default Web Site), -SkipIis.
The PostgreSQL superuser password is asked (hidden) and used for this run only; nothing secret is printed.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$Backup,
    [string]$AppRoot,
    [string]$DatabaseName,
    [string]$DbHost,
    [string]$DbPort,
    [string]$PgSuperUser = 'postgres',
    [string]$PgBin,
    [string]$PhpExe,
    [string]$PhpCgiExe,
    [string]$NpmCmd,
    [string]$StageRoot,
    [string[]]$AppPools = @('CIRT Payroll API', 'CIRT Payroll Frontend'),
    [switch]$DatabaseOnly,
    [switch]$SkipIis,
    [switch]$Force,
    [switch]$ReplaceDatabase,
    [switch]$StopConflictingSites,
    [switch]$Yes
)
$ErrorActionPreference = 'Stop'
$OutputEncoding = New-Object Text.UTF8Encoding $false
$env:PGCLIENTENCODING = 'UTF8'

function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Warn([string]$t) { Write-Host "  [WARN] $t" -ForegroundColor Yellow; [void]$script:Todo.Add($t) }
function Note([string]$t) { Write-Host "  [NOTE] $t" -ForegroundColor Yellow }
function Bad([string]$t) { Write-Host "  [FAIL] $t" -ForegroundColor Red; [void]$script:Problems.Add($t) }
$script:Todo = New-Object Collections.ArrayList
$script:Problems = New-Object Collections.ArrayList

function Invoke-Native([string]$Exe, [string[]]$ArgList, [string]$StdIn) {
    $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        if ($PSBoundParameters.ContainsKey('StdIn')) { $out = $StdIn | & $Exe @ArgList 2>&1 } else { $out = & $Exe @ArgList 2>&1 }
        $code = $LASTEXITCODE
    } finally { $ErrorActionPreference = $old }
    [pscustomobject]@{ Code = $code; Out = (($out | ForEach-Object { "$_" }) -join "`n") }
}
function Must([object]$r, [string]$what) { if ($r.Code -ne 0) { throw "$what failed (exit $($r.Code)): $($r.Out)" }; Ok $what }
function Read-DotEnv([string]$path) {
    $vals = @{}
    foreach ($line in [IO.File]::ReadAllLines($path)) {
        $l = $line.Trim()
        if ($l -eq '' -or $l.StartsWith('#') -or -not $l.Contains('=')) { continue }
        $k, $v = $l -split '=', 2
        $v = $v.Trim()
        if ($v.Length -ge 2 -and (($v.StartsWith('"') -and $v.EndsWith('"')) -or ($v.StartsWith("'") -and $v.EndsWith("'")))) { $v = $v.Substring(1, $v.Length - 2) }
        $vals[$k.Trim()] = $v
    }
    $vals
}
function Set-DotEnvValue([string]$path, [string]$key, [string]$value) {
    $lines = [Collections.Generic.List[string]]([IO.File]::ReadAllLines($path))
    $v = if ($value -match '[\s#"]') { '"' + $value.Replace('"', '\"') + '"' } else { $value }
    $done = $false
    for ($i = 0; $i -lt $lines.Count; $i++) { if ($lines[$i] -match "^\s*$([regex]::Escape($key))\s*=") { $lines[$i] = "$key=$v"; $done = $true } }
    if (-not $done) { $lines.Add("$key=$v") }
    [IO.File]::WriteAllLines($path, $lines)
}
function Find-PgBin {
    if ($PgBin) { return $PgBin }
    $c = Get-Command pg_restore -ErrorAction SilentlyContinue
    if ($c) { return (Split-Path $c.Source) }
    $dirs = @(Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object { [int]($_.Name -replace '\D', '0') } -Descending)
    foreach ($d in $dirs) { if (Test-Path -LiteralPath (Join-Path $d.FullName 'bin\pg_restore.exe')) { return (Join-Path $d.FullName 'bin') } }
    $null
}
function Find-Php {
    if ($PhpExe) { return $PhpExe }
    $c = Get-Command php -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    foreach ($p in @('C:\php\php.exe', 'C:\PHP\php.exe', 'C:\tools\php\php.exe')) { if (Test-Path -LiteralPath $p) { return $p } }
    $hit = Get-ChildItem "$env:ProgramFiles\PHP" -Recurse -Filter php.exe -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1
    if ($hit) { return $hit.FullName }
    $null
}
function QI([string]$s) { '"' + $s.Replace('"', '""') + '"' }
function QL([string]$s) { "'" + $s.Replace("'", "''") + "'" }
function Replace-Path([string]$text, [string]$old, [string]$new) {
    if (-not $old -or $old -eq $new) { return $text }
    $t = [regex]::Replace($text, [regex]::Escape($old), $new.Replace('$', '$$'), 'IgnoreCase')
    [regex]::Replace($t, [regex]::Escape($old.Replace('\', '\\')), $new.Replace('\', '\\').Replace('$', '$$'), 'IgnoreCase')
}
function Psql([string]$db, [string]$sql, [string]$user, [string]$pass) {
    $old = $env:PGPASSWORD
    try {
        $env:PGPASSWORD = $pass
        Invoke-Native $script:PsqlExe @('-h', $script:H, '-p', $script:P, '-U', $user, '-d', $db, '-v', 'ON_ERROR_STOP=1', '-tA', '-f', '-') $sql
    } finally { if ($null -eq $old) { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue } else { $env:PGPASSWORD = $old } }
}
function Get-RowCounts([string]$db, [string[]]$tables, [string]$user, [string]$pass) {
    $c = [ordered]@{}
    foreach ($t in $tables) {
        $r = Psql $db "select count(*) from $t;" $user $pass
        $c[$t] = if ($r.Code -eq 0) { [int64]($r.Out.Trim()) } else { $null }
    }
    $c
}
function Compare-Counts($expected, $actual) {
    $bad = @()
    foreach ($k in $expected.PSObject.Properties.Name) { if ([string]$actual[$k] -ne [string]$expected.$k) { $bad += "$k expected $($expected.$k), found $($actual[$k])" } }
    $bad
}
function Confirm-Yes([string]$prompt, [string]$word) {
    if ($Yes) { return $true }
    (Read-Host $prompt) -eq $word
}
function Read-Secret([string]$prompt) {
    $s = Read-Host $prompt -AsSecureString
    $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
}

$isAdmin = (New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin -and -not $SkipIis) { throw 'Run this from an elevated PowerShell (Run as administrator).' }
if (-not $StageRoot) { $StageRoot = if (Test-Path 'D:\') { 'D:\CIRT-restore-stage' } else { Join-Path $env:SystemDrive 'CIRT-restore-stage' } }

# ------------------------------------------------------------------ open the backup
Step '1. Backup'
if (-not (Test-Path -LiteralPath $Backup)) { throw "Not found: $Backup" }
$Backup = (Resolve-Path -LiteralPath $Backup).Path
$src = $null; $info = $null; $dump = $null
if ($Backup.EndsWith('.dump', [StringComparison]::OrdinalIgnoreCase)) {
    if (-not $DatabaseOnly) { throw 'A .dump file holds only the database: use -DatabaseOnly, or give a FULL backup (cirt-full-backup.ps1) to move the system.' }
    $dump = $Backup
} else {
    if ($Backup.EndsWith('.zip', [StringComparison]::OrdinalIgnoreCase)) {
        $src = Join-Path $StageRoot ([IO.Path]::GetFileNameWithoutExtension($Backup))
        if (-not (Test-Path -LiteralPath (Join-Path $src 'BACKUP-INFO.json'))) {
            if (Test-Path -LiteralPath $src) { Remove-Item -LiteralPath $src -Recurse -Force }
            [IO.Directory]::CreateDirectory($src) | Out-Null
            Write-Host "  Extracting to $src ..."
            Add-Type -AssemblyName System.IO.Compression.FileSystem
            [IO.Compression.ZipFile]::ExtractToDirectory($Backup, $src)
        }
    } else { $src = $Backup }
    $infoPath = Join-Path $src 'BACKUP-INFO.json'
    if (-not (Test-Path -LiteralPath $infoPath)) { throw "$src is not a full backup (no BACKUP-INFO.json)." }
    $info = [IO.File]::ReadAllText($infoPath) | ConvertFrom-Json
    $dump = Join-Path $src $info.database.file
    if ((Get-FileHash -LiteralPath $dump -Algorithm SHA256).Hash -ne $info.database.sha256) { throw 'The database file in the backup is damaged (checksum differs). Copy the backup again.' }
    Ok "Full backup from $($info.computer), made $($info.createdAt); database file checksum OK"
}
$bin = Find-PgBin
if (-not $bin) { throw 'PostgreSQL tools (psql, pg_restore) not found: install PostgreSQL or pass -PgBin <PostgreSQL bin folder>.' }
$script:PsqlExe = Join-Path $bin 'psql.exe'; $pgRestore = Join-Path $bin 'pg_restore.exe'; $pgDump = Join-Path $bin 'pg_dump.exe'
$r = Invoke-Native $pgRestore @('--list', $dump)
if ($r.Code -ne 0 -or $r.Out -notmatch 'cirt_payroll_master') { throw "pg_restore in $bin cannot read the database backup (an older PostgreSQL than the backup?): $($r.Out)" }
Ok "Database backup readable with $pgRestore"
$tables = @('cirt_users', 'cirt_employees', 'cirt_payroll_master', 'cirt_monthly_payroll', 'cirt_payroll_periods', 'cirt_retirement_benefits')
$expected = if ($info) { $info.database.rowCounts } else { $null }

# =================================================================== B) DATABASE ONLY
if ($DatabaseOnly) {
    if (-not $AppRoot) { $AppRoot = 'D:\CIRT Payroll' }
    $envPath = Join-Path $AppRoot 'backend\.env'
    if (-not (Test-Path -LiteralPath $envPath)) { throw "Not found: $envPath (pass -AppRoot of the installed application)." }
    $cfg = Read-DotEnv $envPath
    $db = $cfg['DB_DATABASE']; $script:H = $cfg['DB_HOST']; $script:P = $cfg['DB_PORT']; $u = $cfg['DB_USERNAME']; $pw = $cfg['DB_PASSWORD']
    if (-not $script:P) { $script:P = '5432' }
    $r = Psql $db 'select 1;' $u $pw
    if ($r.Code -ne 0) { throw "Cannot connect to database $db with the login in backend\.env: $($r.Out)" }
    Ok "Installed application $AppRoot, database $db"
    $iis = $false
    if (-not $SkipIis) { try { Import-Module WebAdministration -ErrorAction Stop; $iis = $true } catch { Warn 'IIS module not available: app pools are not stopped.' } }
    if ($info -and $info.appPools) { $AppPools = @($info.appPools) }
    $pools = @(); if ($iis) { $pools = @($AppPools | Where-Object { Test-Path "IIS:\AppPools\$_" }) }

    Write-Host ''
    Write-Host "Database $db will be REPLACED by the backup. Everything entered after the backup is lost." -ForegroundColor Yellow
    if (-not (Confirm-Yes "Type the database name ($db) to continue" $db)) { Write-Host 'Cancelled. Nothing changed.'; return }

    Step '2. Safety backup of the current database'
    $safetyDir = if (Test-Path 'D:\') { 'D:\CIRT-DB-Backups' } else { Join-Path $env:SystemDrive 'CIRT-DB-Backups' }
    [IO.Directory]::CreateDirectory($safetyDir) | Out-Null
    $safety = Join-Path $safetyDir ("before-restore-{0}-{1}.dump" -f $db, (Get-Date -Format 'yyyyMMdd-HHmmss'))
    $env:PGPASSWORD = $pw
    try { $r = Invoke-Native $pgDump @('-h', $script:H, '-p', $script:P, '-U', $u, '-Fc', '-d', $db, '-f', $safety) } finally { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue }
    Must $r "Safety backup $safety"

    Step '3. Restore'
    foreach ($p in $pools) { if ((Get-WebAppPoolState $p).Value -ne 'Stopped') { Stop-WebAppPool $p } }
    if ($pools) { Start-Sleep -Seconds 3; Ok ('App pools stopped: ' + ($pools -join ', ')) }
    $failed = $null
    try {
        $env:PGPASSWORD = $pw
        try { $r = Invoke-Native $pgRestore @('-h', $script:H, '-p', $script:P, '-U', $u, '-d', $db, '--clean', '--if-exists', '--no-owner', '--no-acl', $dump) } finally { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue }
        if ($r.Code -ne 0) { Write-Host $r.Out -ForegroundColor DarkYellow }
        $actual = Get-RowCounts $db $tables $u $pw
        if ($expected) {
            $diff = @(Compare-Counts $expected $actual)
            if ($diff.Count -gt 0) { throw ('Row counts after the restore differ from the backup: ' + ($diff -join '; ')) }
            Ok ('Row counts match the backup: ' + (($actual.Keys | ForEach-Object { "$_=$($actual[$_])" }) -join ', '))
        } else {
            if ($r.Code -ne 0 -or $null -eq $actual['cirt_payroll_master']) { throw 'pg_restore reported errors (shown above).' }
            Ok ('Restored: ' + (($actual.Keys | ForEach-Object { "$_=$($actual[$_])" }) -join ', '))
        }
    } catch { $failed = $_.Exception.Message }
    if ($failed) {
        Bad $failed
        Write-Host 'Putting the safety backup back...' -ForegroundColor Yellow
        $env:PGPASSWORD = $pw
        try { $r = Invoke-Native $pgRestore @('-h', $script:H, '-p', $script:P, '-U', $u, '-d', $db, '--clean', '--if-exists', '--no-owner', '--no-acl', $safety) } finally { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue }
        if ($r.Code -eq 0) { Ok 'Database is as before the restore' } else { Bad "Putting the safety backup back reported errors. Safety backup: $safety" }
    }
    $php = Find-Php
    if ($php) { Push-Location (Join-Path $AppRoot 'backend'); try { [void](Invoke-Native $php @('artisan', 'optimize:clear')); [void](Invoke-Native $php @('artisan', 'config:cache')) } finally { Pop-Location } }
    foreach ($p in $pools) { if ((Get-WebAppPoolState $p).Value -ne 'Started') { Start-WebAppPool $p } }
    if ($pools) { Ok 'App pools started' }
    if ($failed) { Write-Host 'RESTORE FAILED. The database was put back as it was. Send a screenshot of this window.' -ForegroundColor Red; exit 1 }
    Write-Host ''
    Write-Host "DATABASE RESTORED. Safety backup of the replaced data: $safety" -ForegroundColor Green
    return
}

# =================================================================== A) FULL RESTORE (new server)
if (-not $info) { throw 'A full restore needs a full backup.' }
Step '2. Checks (nothing is changed here)'
if (-not $AppRoot) { $AppRoot = $info.appRoot }
$AppRoot = $AppRoot.TrimEnd('\')
$oldRoot = [string]$info.appRoot
$drive = [IO.Path]::GetPathRoot($AppRoot)
if (-not (Test-Path -LiteralPath $drive)) { Bad "Drive $drive does not exist on this server: pass -AppRoot, e.g. -AppRoot 'C:\CIRT Payroll'." }
if ((Test-Path -LiteralPath $AppRoot) -and @(Get-ChildItem -LiteralPath $AppRoot -Force -ErrorAction SilentlyContinue).Count -gt 0) {
    if ($Force) { Note "$AppRoot exists: it will be moved aside to $AppRoot.before-restore-<date>" } else { Bad "$AppRoot already exists and is not empty (use -Force to move it aside)." }
} else { Ok "App folder $AppRoot" }

# Settings from the backed-up .env, with the overrides.
$envPath0 = Join-Path $src 'app\backend\.env'
$cfg = Read-DotEnv $envPath0
$db = if ($DatabaseName) { $DatabaseName } else { $cfg['DB_DATABASE'] }
$script:H = if ($DbHost) { $DbHost } elseif ($cfg['DB_HOST']) { $cfg['DB_HOST'] } else { '127.0.0.1' }
$script:P = if ($DbPort) { $DbPort } elseif ($cfg['DB_PORT']) { $cfg['DB_PORT'] } else { '5432' }
$appUser = $cfg['DB_USERNAME']; $appPass = $cfg['DB_PASSWORD']
Ok "Database $db on ${script:H}:$($script:P), application login $appUser (from the backed-up backend\.env)"

# PHP
$php = Find-Php
if (-not $php) { Bad 'PHP not found: install PHP (same version as the old server) or pass -PhpExe.' } else {
    $v = (Invoke-Native $php @('-r', 'echo PHP_VERSION;')).Out.Trim()
    $ext = @((Invoke-Native $php @('-r', 'echo implode(",", get_loaded_extensions());')).Out.Trim().Split(',') | ForEach-Object { $_.ToLower() })
    $want = [string]$info.php.version
    if ($want -and ($v.Split('.')[0..1] -join '.') -ne ($want.Split('.')[0..1] -join '.')) { Warn "PHP $v here, $want on the old server." } else { Ok "PHP $v ($php)" }
    $missing = @(@($info.php.extensions) | Where-Object { $_ -and ($ext -notcontains $_) })
    $important = @('pdo_pgsql', 'pgsql', 'mbstring', 'openssl', 'fileinfo', 'zip', 'gd', 'xml', 'dom', 'xmlwriter', 'xmlreader', 'simplexml', 'curl', 'tokenizer', 'ctype', 'bcmath', 'intl', 'iconv', 'sodium')
    $missImportant = @($missing | Where-Object { $important -contains $_ })
    if ($missImportant.Count -gt 0) { Bad ('PHP extensions missing (enable them in php.ini): ' + ($missImportant -join ', ')) }
    $other = @($missing | Where-Object { $important -notcontains $_ })
    if ($other.Count -gt 0) { Warn ('PHP extensions the old server had and this one has not: ' + ($other -join ', ')) }
    if (-not $PhpCgiExe) { $PhpCgiExe = Join-Path (Split-Path $php) 'php-cgi.exe' }
}
# Node / npm
if (-not $NpmCmd) { $c = Get-Command npm.cmd -ErrorAction SilentlyContinue; if ($c) { $NpmCmd = $c.Source } }
$nodeCmd = Get-Command node -ErrorAction SilentlyContinue
if (-not $nodeCmd -or -not $NpmCmd) { Bad 'Node.js / npm not found: install Node.js (same major version as the old server).' } else {
    $nv = (Invoke-Native $nodeCmd.Source @('-v')).Out.Trim()
    if ($info.node -and $nv.Split('.')[0] -ne ([string]$info.node).Split('.')[0]) { Warn "Node $nv here, $($info.node) on the old server." } else { Ok "Node $nv" }
}
# PostgreSQL
$superPass = if ($env:PGPASSWORD) { $env:PGPASSWORD } else { Read-Secret "PostgreSQL password of '$PgSuperUser' on ${script:H}:$($script:P)" }
Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue
$r = Psql 'postgres' 'show server_version;' $PgSuperUser $superPass
if ($r.Code -ne 0) { Bad "Cannot connect to PostgreSQL as $PgSuperUser on ${script:H}:$($script:P): $($r.Out)" } else {
    $sv = $r.Out.Trim(); Ok "PostgreSQL $sv (old server: $($info.database.serverVersion))"
    if ($info.database.serverVersion -and [int]($sv.Split('.')[0]) -lt [int](([string]$info.database.serverVersion).Split('.')[0])) { Bad 'This PostgreSQL is older than the old server''s: install the same or a newer version.' }
    $r = Psql 'postgres' ("select 1 from pg_database where datname = " + (QL $db) + ';') $PgSuperUser $superPass
    if ($r.Out.Trim() -eq '1') { if ($ReplaceDatabase) { Note "Database $db exists: it will be DROPPED and restored." } else { Bad "Database $db already exists on this server (use -ReplaceDatabase to drop it, or -DatabaseName <other>)." } }
}

# IIS
$iis = $false; $siteFiles = @(); $poolFiles = @()
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
if (-not $SkipIis) {
    try { Import-Module WebAdministration -ErrorAction Stop; $iis = $true } catch { Bad 'IIS is not installed (or the IIS Management Scripts and Tools feature is missing).' }
}
if ($iis) {
    $have = @(Get-WebGlobalModule | ForEach-Object { $_.Name })
    $need = @{ RewriteModule = 'IIS URL Rewrite'; ApplicationRequestRouting = 'IIS Application Request Routing (ARR)'; iisnode = 'iisnode'; httpPlatformHandler = 'IIS HttpPlatformHandler'; AspNetCoreModuleV2 = 'ASP.NET Core Module'; FastCgiModule = 'IIS feature CGI (FastCGI)' }
    foreach ($m in @($info.iisGlobalModules)) {
        if ($have -contains $m) { continue }
        if ($need.ContainsKey($m)) { Bad "IIS module missing: install $($need[$m])." } else { Warn "IIS module $m (present on the old server) is not installed here." }
    }
    $poolFiles = @(Get-ChildItem -LiteralPath (Join-Path $src 'iis') -Filter 'apppool-*.xml' -ErrorAction SilentlyContinue)
    $siteFiles = @(Get-ChildItem -LiteralPath (Join-Path $src 'iis') -Filter 'site-*.xml' -ErrorAction SilentlyContinue)
    foreach ($p in @($info.appPools)) { if (Test-Path "IIS:\AppPools\$p") { if ($Force) { Note "App pool $p exists: it will be replaced." } else { Bad "App pool $p already exists (use -Force to replace it)." } } }
    foreach ($s in @($info.sites)) { if (Test-Path "IIS:\Sites\$s") { if ($Force) { Note "Site $s exists: it will be replaced." } else { Bad "Site $s already exists (use -Force to replace it)." } } }
    # Port conflicts with other sites
    $restoredNames = @($info.sites)
    foreach ($f in $siteFiles) {
        $x = [xml][IO.File]::ReadAllText($f.FullName)
        foreach ($b in @($x.SelectNodes('//binding'))) {
            $bi = $b.bindingInformation
            foreach ($other in @(Get-ChildItem IIS:\Sites | Where-Object { $restoredNames -notcontains $_.Name })) {
                foreach ($ob in $other.bindings.Collection) {
                    if ($ob.protocol -eq $b.protocol -and $ob.bindingInformation -eq $bi) {
                        if ($StopConflictingSites) { Note "Site '$($other.Name)' uses $($b.protocol) $bi too: it will be stopped." }
                        else { Bad "Site '$($other.Name)' already uses $($b.protocol) $bi (use -StopConflictingSites to stop it, e.g. Default Web Site)." }
                    }
                }
            }
        }
    }
    # PHP FastCGI path
    $fcgiXml = Join-Path $src 'iis\fastcgi.xml'
    if (Test-Path -LiteralPath $fcgiXml) {
        foreach ($a in @(([xml][IO.File]::ReadAllText($fcgiXml)).SelectNodes('//application[@fullPath]'))) {
            if ($a.fullPath -notmatch 'php-cgi') { continue }
            if (-not (Test-Path -LiteralPath $a.fullPath) -and -not (Test-Path -LiteralPath $PhpCgiExe)) { Bad "php-cgi.exe not found ($($a.fullPath) on the old server; pass -PhpCgiExe)." }
        }
    }
    if (@(Get-ChildItem -LiteralPath (Join-Path $src 'iis\sslcert.txt') -ErrorAction SilentlyContinue).Count -gt 0) {
        if ([IO.File]::ReadAllText((Join-Path $src 'iis\sslcert.txt')) -match 'Certificate Hash') { Warn 'The old server used HTTPS certificates: import the certificate on this server and select it in IIS Manager > site > Bindings.' }
    }
}

if ($script:Problems.Count -gt 0) {
    Write-Host ''
    Write-Host 'Nothing was changed. Fix the [FAIL] items above and run the script again.' -ForegroundColor Red
    exit 1
}
Write-Host ''
Write-Host "Ready to restore CIRT Payroll into $AppRoot and database $db." -ForegroundColor Yellow
if (-not (Confirm-Yes 'Type YES to start' 'YES')) { Write-Host 'Cancelled. Nothing changed.'; return }

$movedAside = $null
try {
    # -------------------------------------------------------------- 3. files
    Step '3. Application files'
    if ((Test-Path -LiteralPath $AppRoot) -and @(Get-ChildItem -LiteralPath $AppRoot -Force).Count -gt 0) {
        $movedAside = "$AppRoot.before-restore-" + (Get-Date -Format 'yyyyMMdd-HHmmss')
        if ($iis) { foreach ($p in @($info.appPools)) { if ((Test-Path "IIS:\AppPools\$p") -and (Get-WebAppPoolState $p).Value -ne 'Stopped') { Stop-WebAppPool $p } }; Start-Sleep -Seconds 3 }
        Move-Item -LiteralPath $AppRoot -Destination $movedAside
        Ok "Existing folder moved to $movedAside"
    }
    $r = Invoke-Native 'robocopy.exe' @((Join-Path $src 'app'), $AppRoot, '/E', '/R:2', '/W:2', '/NFL', '/NDL', '/NJH', '/NJS', '/NP')
    if ($r.Code -ge 8) { throw "Copying the application failed (robocopy $($r.Code)): $($r.Out)" }
    foreach ($d in @('backend\storage\logs', 'backend\storage\framework\cache\data', 'backend\storage\framework\sessions', 'backend\storage\framework\views', 'backend\bootstrap\cache')) {
        [IO.Directory]::CreateDirectory((Join-Path $AppRoot $d)) | Out-Null
    }
    Ok "Copied to $AppRoot (with the .env files: $(@($info.envFiles) -join ', '))"
    $envPath = Join-Path $AppRoot 'backend\.env'
    if ($DatabaseName) { Set-DotEnvValue $envPath 'DB_DATABASE' $DatabaseName; Ok "backend\.env DB_DATABASE=$DatabaseName" }
    if ($DbHost) { Set-DotEnvValue $envPath 'DB_HOST' $DbHost; Ok "backend\.env DB_HOST=$DbHost" }
    if ($DbPort) { Set-DotEnvValue $envPath 'DB_PORT' $DbPort; Ok "backend\.env DB_PORT=$DbPort" }
    $oldCgi = $null
    $fcgiXml = Join-Path $src 'iis\fastcgi.xml'
    if (Test-Path -LiteralPath $fcgiXml) {
        $m = [regex]::Match([IO.File]::ReadAllText($fcgiXml), 'fullPath="([^"]*php-cgi\.exe)"', 'IgnoreCase')
        if ($m.Success) { $oldCgi = $m.Groups[1].Value }
    }
    $newCgi = if ($oldCgi -and (Test-Path -LiteralPath $oldCgi)) { $oldCgi } else { $PhpCgiExe }
    foreach ($rel in @('web.config', 'backend\web.config', 'backend\public\web.config', 'frontend\web.config', 'frontend\public\web.config')) {
        $wc = Join-Path $AppRoot $rel
        if (-not (Test-Path -LiteralPath $wc)) { continue }
        $t0 = [IO.File]::ReadAllText($wc); $t = Replace-Path $t0 $oldRoot $AppRoot
        if ($oldCgi) { $t = Replace-Path $t $oldCgi $newCgi }
        if ($t -ne $t0) { [IO.File]::WriteAllText($wc, $t); Ok "Paths updated in $rel" }
    }

    # -------------------------------------------------------------- 4. database
    Step '4. Database'
    $r = Psql 'postgres' ("select 1 from pg_database where datname = " + (QL $db) + ';') $PgSuperUser $superPass
    if ($r.Out.Trim() -eq '1') {
        Must (Psql 'postgres' ("select pg_terminate_backend(pid) from pg_stat_activity where datname = " + (QL $db) + " and pid <> pg_backend_pid();`ndrop database " + (QI $db) + ';') $PgSuperUser $superPass) "Existing database $db dropped"
    }
    $owner = $appUser
    if ($appUser -and $appUser -ne $PgSuperUser) {
        $r = Psql 'postgres' ("select 1 from pg_roles where rolname = " + (QL $appUser) + ';') $PgSuperUser $superPass
        $verb = if ($r.Out.Trim() -eq '1') { 'alter' } else { 'create' }
        Must (Psql 'postgres' ("$verb role " + (QI $appUser) + ' with login password ' + (QL $appPass) + ';') $PgSuperUser $superPass) "Database login $appUser ($(if ($verb -eq "create") { "created" } else { "updated" }), password as in backend\.env)"
    } else { $owner = $PgSuperUser }
    Must (Psql 'postgres' ('create database ' + (QI $db) + ' owner ' + (QI $owner) + " encoding 'UTF8' template template0;") $PgSuperUser $superPass) "Database $db created"
    $env:PGPASSWORD = $superPass
    try { $r = Invoke-Native $pgRestore @('-h', $script:H, '-p', $script:P, '-U', $PgSuperUser, '-d', $db, '--no-owner', '--no-acl', "--role=$owner", $dump) } finally { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue }
    if ($r.Code -ne 0) { Write-Host $r.Out -ForegroundColor DarkYellow; Warn 'pg_restore reported messages (above); the row counts below decide.' }
    $actual = Get-RowCounts $db $tables $PgSuperUser $superPass
    $diff = @(Compare-Counts $info.database.rowCounts $actual)
    if ($diff.Count -gt 0) { throw ('Row counts after the restore differ from the backup: ' + ($diff -join '; ')) }
    Ok ('Restored; row counts match the backup: ' + (($actual.Keys | ForEach-Object { "$_=$($actual[$_])" }) -join ', '))
    $r = Psql $db 'select 1;' $appUser $appPass
    if ($r.Code -ne 0) {
        if ($appUser -eq $PgSuperUser) {
            Set-DotEnvValue $envPath 'DB_PASSWORD' $superPass
            Ok "backend\.env DB_PASSWORD set to this server's $PgSuperUser password"
        } else { throw "The application login ($appUser) cannot connect: $($r.Out)" }
    } else { Ok "The application login connects" }

    # -------------------------------------------------------------- 5. Laravel + frontend
    Step '5. Laravel and frontend build'
    $be = Join-Path $AppRoot 'backend'
    Push-Location -LiteralPath $be
    try {
        if ($info.storageLink -and -not (Test-Path -LiteralPath (Join-Path $be 'public\storage'))) { [void](Invoke-Native $php @('artisan', 'storage:link')); Ok 'storage:link' }
        Must (Invoke-Native $php @('artisan', 'optimize:clear')) 'Laravel optimize:clear'
        Must (Invoke-Native $php @('artisan', 'config:cache')) 'Laravel config:cache'
        $r = Invoke-Native $php @('artisan', 'migrate:status')
        if ($r.Code -ne 0) { throw "Laravel cannot read the database: $($r.Out)" }
        if ($r.Out -match 'Pending') { Warn 'Some migrations are pending (the code is newer than the database backup). Ask the developer before running php artisan migrate.' } else { Ok 'Database matches the code (no pending migration)' }
    } finally { Pop-Location }
    $fe = Join-Path $AppRoot 'frontend'
    if (Test-Path -LiteralPath (Join-Path $fe 'package.json')) {
        Push-Location -LiteralPath $fe
        try {
            if (-not (Test-Path -LiteralPath (Join-Path $fe 'node_modules'))) { Must (Invoke-Native $NpmCmd @('ci', '--no-audit', '--no-fund')) 'npm ci (needs internet)' }
            Write-Host '  Building the frontend (a few minutes)...'
            Must (Invoke-Native $NpmCmd @('run', 'build')) 'Frontend build (npm run build)'
        } finally { Pop-Location }
    } else { Warn "No frontend\package.json in $AppRoot" }

    # -------------------------------------------------------------- 6. IIS
    if ($iis) {
        Step '6. IIS'
        if (Test-Path -LiteralPath $fcgiXml) {
            $current = (Invoke-Native $appcmd @('list', 'config', '/section:system.webServer/fastCgi')).Out
            foreach ($a in @(([xml][IO.File]::ReadAllText($fcgiXml)).SelectNodes('//application[@fullPath]'))) {
                $full = if ($oldCgi -and $a.fullPath -eq $oldCgi) { $newCgi } else { $a.fullPath }
                if ($current.IndexOf("fullPath=`"$full`"", [StringComparison]::OrdinalIgnoreCase) -ge 0) { Ok "FastCGI $full already set up"; continue }
                $attrs = @("fullPath='$full'")
                foreach ($n in @('arguments', 'maxInstances', 'instanceMaxRequests', 'activityTimeout', 'requestTimeout', 'idleTimeout')) { $v = $a.GetAttribute($n); if ($v) { $attrs += "$n='$v'" } }
                Must (Invoke-Native $appcmd @('set', 'config', '/section:system.webServer/fastCgi', ('/+[' + ($attrs -join ',') + ']'), '/commit:apphost')) "FastCGI $full"
                foreach ($ev in @($a.SelectNodes('.//environmentVariable'))) {
                    $val = $ev.value; if ($oldCgi) { $val = Replace-Path $val (Split-Path $oldCgi) (Split-Path $newCgi) }
                    Must (Invoke-Native $appcmd @('set', 'config', '/section:system.webServer/fastCgi', "/+[fullPath='$full'].environmentVariables.[name='$($ev.name)',value='$val']", '/commit:apphost')) "FastCGI variable $($ev.name)"
                }
            }
        }
        $hXml = Join-Path $src 'iis\handlers.xml'
        if (Test-Path -LiteralPath $hXml) {
            $current = (Invoke-Native $appcmd @('list', 'config', '/section:system.webServer/handlers')).Out
            foreach ($h in @(([xml][IO.File]::ReadAllText($hXml)).SelectNodes('//add[@modules="FastCgiModule"]'))) {
                if ($current.IndexOf("name=`"$($h.name)`"", [StringComparison]::OrdinalIgnoreCase) -ge 0) { Ok "Handler $($h.name) already set up"; continue }
                $attrs = @('@start', "name='$($h.name)'")
                foreach ($n in @('path', 'verb', 'modules', 'scriptProcessor', 'resourceType', 'requireAccess')) {
                    $v = $h.GetAttribute($n); if ($n -eq 'scriptProcessor' -and $oldCgi) { $v = Replace-Path $v $oldCgi $newCgi }
                    if ($v) { $attrs += "$n='$v'" }
                }
                Must (Invoke-Native $appcmd @('set', 'config', '/section:system.webServer/handlers', ('/+[' + ($attrs -join ',') + ']'), '/commit:apphost')) "PHP handler $($h.name)"
            }
        }
        $pXml = Join-Path $src 'iis\proxy.xml'
        if ((Test-Path -LiteralPath $pXml) -and ([IO.File]::ReadAllText($pXml) -match 'enabled="true"')) {
            Must (Invoke-Native $appcmd @('set', 'config', '-section:system.webServer/proxy', '/enabled:True', '/commit:apphost')) 'ARR proxy enabled'
        }
        foreach ($f in $poolFiles) {
            $x = [xml][IO.File]::ReadAllText($f.FullName)
            $name = $x.SelectSingleNode('//add[@name]').name
            if (Test-Path "IIS:\AppPools\$name") { Must (Invoke-Native $appcmd @('delete', 'apppool', $name)) "Old app pool $name removed" }
            Must (Invoke-Native $appcmd @('add', 'apppool', '/in') $x.OuterXml) "App pool $name"
            $pm = $x.SelectSingleNode('//processModel')
            if ($pm -and $pm.identityType -eq 'SpecificUser') { Warn "App pool $name runs as $($pm.userName): set its password in IIS Manager > Application Pools > Advanced Settings > Identity." }
        }
        $usedIds = @(Get-ChildItem IIS:\Sites | ForEach-Object { [int]$_.id })
        foreach ($f in $siteFiles) {
            $x = [xml][IO.File]::ReadAllText($f.FullName)
            $siteNode = $x.SelectSingleNode('//site[@name]')
            $name = $siteNode.name
            if (Test-Path "IIS:\Sites\$name") { $usedIds = @($usedIds | Where-Object { $_ -ne [int](Get-Item "IIS:\Sites\$name").id }); Must (Invoke-Native $appcmd @('delete', 'site', $name)) "Old site $name removed" }
            if ($usedIds -contains [int]$siteNode.id) {
                $newId = ([int](($usedIds | Measure-Object -Maximum).Maximum)) + 1
                $siteNode.SetAttribute('id', [string]$newId)
                $outer = $x.SelectSingleNode('//SITE'); if ($outer) { $outer.SetAttribute('SITE.ID', [string]$newId) }
            }
            $usedIds += [int]$siteNode.id
            foreach ($vd in @($x.SelectNodes('//virtualDirectory'))) { $vd.SetAttribute('physicalPath', (Replace-Path $vd.physicalPath $oldRoot $AppRoot)) }
            foreach ($b in @($x.SelectNodes('//binding'))) {
                foreach ($other in @(Get-ChildItem IIS:\Sites | Where-Object { @($info.sites) -notcontains $_.Name })) {
                    foreach ($ob in $other.bindings.Collection) {
                        if ($ob.protocol -eq $b.protocol -and $ob.bindingInformation -eq $b.bindingInformation -and $StopConflictingSites) {
                            Stop-Website -Name $other.Name; Set-ItemProperty "IIS:\Sites\$($other.Name)" -Name serverAutoStart -Value $false
                            Ok "Site '$($other.Name)' stopped (same port)"
                        }
                    }
                }
            }
            Must (Invoke-Native $appcmd @('add', 'site', '/in') $x.OuterXml) "Site $name"
        }
        Step '6b. Folder permissions'
        foreach ($p in @($info.appPools)) {
            $id = "IIS AppPool\$p"
            Must (Invoke-Native 'icacls.exe' @($AppRoot, '/grant', "${id}:(OI)(CI)RX", '/Q')) "Read for $id"
            foreach ($rel in @('backend\storage', 'backend\bootstrap\cache', 'frontend')) {
                $d = Join-Path $AppRoot $rel
                if (Test-Path -LiteralPath $d) { Must (Invoke-Native 'icacls.exe' @($d, '/grant', "${id}:(OI)(CI)M", '/T', '/Q')) "Write for $id on $rel" }
            }
        }
        Must (Invoke-Native 'icacls.exe' @($AppRoot, '/grant', 'IUSR:(OI)(CI)RX', '/Q')) 'Read for IUSR'
    }

    # -------------------------------------------------------------- 7. services and scheduled tasks
    Step '7. Windows services and scheduled tasks'
    $csv = Join-Path $src 'services\services.csv'
    if (Test-Path -LiteralPath $csv) {
        foreach ($s in @(Import-Csv -LiteralPath $csv)) {
            if (Get-Service -Name $s.Name -ErrorAction SilentlyContinue) { Warn "Service $($s.Name) already exists: left as it is."; continue }
            $path = Replace-Path $s.PathName $oldRoot $AppRoot
            $start = if ($s.StartMode -eq 'Auto') { 'auto' } elseif ($s.StartMode -eq 'Disabled') { 'disabled' } else { 'demand' }
            Must (Invoke-Native 'sc.exe' @('create', $s.Name, 'binPath=', $path, 'start=', $start, 'DisplayName=', $s.DisplayName)) "Service $($s.Name)"
            $reg = Join-Path $src ("services\{0}.reg" -f ($s.Name -replace '[^A-Za-z0-9._-]+', '_'))
            if (Test-Path -LiteralPath $reg) {
                $tmp = Join-Path $env:TEMP ("cirt-svc-" + [Guid]::NewGuid().ToString('N') + '.reg')
                [IO.File]::WriteAllText($tmp, (Replace-Path ([IO.File]::ReadAllText($reg)) $oldRoot $AppRoot), [Text.Encoding]::Unicode)
                $r = Invoke-Native 'reg.exe' @('import', $tmp); Remove-Item -LiteralPath $tmp -Force
                if ($r.Code -eq 0) { Ok "Service $($s.Name) settings" } else { Warn "Service $($s.Name) settings could not be imported: $($r.Out)" }
            }
            if ($s.StartName -and $s.StartName -notmatch '^(LocalSystem|NT AUTHORITY\\)') { Warn "Service $($s.Name) runs as $($s.StartName): set its password in services.msc > Log On." }
        }
    } else { Ok 'No Windows service to restore' }
    foreach ($t in @(Get-ChildItem -LiteralPath (Join-Path $src 'tasks') -Filter '*.xml' -ErrorAction SilentlyContinue)) {
        $xmlText = Replace-Path ([IO.File]::ReadAllText($t.FullName)) $oldRoot $AppRoot
        try { Register-ScheduledTask -Xml $xmlText -TaskName $t.BaseName -Force | Out-Null; Ok "Scheduled task $($t.BaseName)" }
        catch { Warn "Scheduled task $($t.BaseName) not created ($($_.Exception.Message)): create it in Task Scheduler." }
    }

    # -------------------------------------------------------------- 8. start
    Step '8. Start'
    if ($iis) {
        foreach ($p in @($info.appPools)) { if ((Test-Path "IIS:\AppPools\$p") -and (Get-WebAppPoolState $p).Value -ne 'Started') { Start-WebAppPool $p } }
        foreach ($s in @($info.sites)) { if ((Test-Path "IIS:\Sites\$s") -and (Get-WebsiteState $s).Value -ne 'Started') { try { Start-Website $s } catch { Warn "Site $s did not start: $($_.Exception.Message)" } } }
        Ok ('App pools: ' + ((@($info.appPools) | ForEach-Object { "$_=" + (Get-WebAppPoolState $_).Value }) -join ', '))
        Ok ('Sites: ' + ((@($info.sites) | ForEach-Object { "$_=" + (Get-WebsiteState $_).Value }) -join ', '))
    }
    if (Test-Path -LiteralPath $csv) { foreach ($s in @(Import-Csv -LiteralPath $csv | Where-Object { $_.StartMode -eq 'Auto' })) { try { Start-Service $s.Name; Ok "Service $($s.Name) started" } catch { Warn "Service $($s.Name) did not start: $($_.Exception.Message)" } } }
    if ($iis) {
        foreach ($s in @($info.sites)) {
            foreach ($b in @((Get-Item "IIS:\Sites\$s").bindings.Collection | Where-Object { $_.protocol -eq 'http' })) {
                $parts = $b.bindingInformation.Split(':')
                if ($parts[2]) { Warn "Site $s answers to host name $($parts[2]): point that name (DNS / hosts file) to this server and open http://$($parts[2]):$($parts[1])/"; continue }
                $url = "http://localhost:$($parts[1])/"
                $okHit = $false
                for ($i = 0; $i -lt 6 -and -not $okHit; $i++) {
                    try { $resp = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 30 -MaximumRedirection 0 -ErrorAction Stop; $okHit = $true; Ok "$url answers (HTTP $($resp.StatusCode))" }
                    catch { if ($_.Exception.Response) { $okHit = $true; Ok "$url answers (HTTP $([int]$_.Exception.Response.StatusCode))" } else { Start-Sleep -Seconds 5 } }
                }
                if (-not $okHit) { Warn "$url does not answer yet: open it in a browser on this server." }
            }
        }
    }
} catch {
    Bad $_.Exception.Message
    Write-Host ''
    Write-Host 'RESTORE STOPPED. Fix the problem above and run the same command again with -Force -ReplaceDatabase.' -ForegroundColor Red
    if ($movedAside) { Write-Host "The folder that was in $AppRoot before is kept in $movedAside." -ForegroundColor Yellow }
    exit 1
}

# ------------------------------------------------------------------ 9. report
Step '9. Addresses in the settings files (change them if this server has a different name or address)'
foreach ($rel in @(@($info.envFiles) | Where-Object { $_ })) {
    $p = Join-Path $AppRoot $rel
    if (-not (Test-Path -LiteralPath $p)) { continue }
    $vals = Read-DotEnv $p
    foreach ($k in @($vals.Keys | Where-Object { $_ -match '(_URL|_ORIGINS|_DOMAINS|^APP_URL)$' } | Sort-Object)) { Write-Host ("  {0,-28} {1} = {2}" -f $rel, $k, $vals[$k]) }
}
Write-Host '  After changing frontend settings: in the frontend folder run  npm run build  and restart the app pools.' -ForegroundColor DarkGray
Write-Host ''
if ($script:Todo.Count -gt 0) {
    Write-Host 'STILL TO DO BY HAND:' -ForegroundColor Yellow
    foreach ($t in $script:Todo) { Write-Host "  - $t" -ForegroundColor Yellow }
    Write-Host ''
}
Write-Host "RESTORE DONE: CIRT Payroll is in $AppRoot, database $db. Log in and check a payslip and Run Payroll." -ForegroundColor Green
if ($movedAside) { Write-Host "The previous folder is kept in $movedAside." -ForegroundColor Green }

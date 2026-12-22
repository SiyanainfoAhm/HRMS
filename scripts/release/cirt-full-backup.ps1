<#
CIRT Payroll FULL backup: everything needed to bring the system back on this or ANOTHER server with cirt-restore.ps1.
Windows PowerShell 5.1 compatible. Run on the live server from an ELEVATED PowerShell:

  powershell -ExecutionPolicy Bypass -File .\cirt-full-backup.ps1
  powershell -ExecutionPolicy Bypass -File .\cirt-full-backup.ps1 -Zip          # also one .zip of the backup, to carry to a new server

It writes one folder D:\CIRT-FULL-BACKUPS\CIRT-FULL-<computer>-<date-time>\ with:
  database\cirt-payroll.dump   full PostgreSQL backup (pg_dump custom format), verified with pg_restore --list
  app\                         a copy of D:\CIRT Payroll: code, backend\.env, frontend\.env.local, vendor, node_modules, uploaded
                               files (without frontend\.next, logs and caches: they are rebuilt)
  iis\                         the IIS app pools, sites, PHP FastCGI, PHP handler and proxy settings of the application
  services\, tasks\            Windows services and scheduled tasks that run something from D:\CIRT Payroll (if any)
  php\php.ini                  the PHP settings in use
  BACKUP-INFO.json             versions, names, row counts and the database file checksum (read by cirt-restore.ps1)
  SYSTEM-INFO.txt              the same for people to read

The application keeps running. The backup holds the .env files (database password, APP_KEY, AUTH_SECRET):
keep it as safe as the server itself. Nothing secret is printed.
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackupRoot = 'D:\CIRT-FULL-BACKUPS',
    [string[]]$AppPools = @('CIRT Payroll API', 'CIRT Payroll Frontend'),
    [string]$PhpExe,
    [string]$PgBin,
    [switch]$Zip,
    [switch]$SkipIis
)
$ErrorActionPreference = 'Stop'

function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Warn([string]$t) { Write-Host "  [WARN] $t" -ForegroundColor Yellow }
function Invoke-Native([string]$Exe, [string[]]$ArgList, [string]$StdIn) {
    $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try {
        if ($PSBoundParameters.ContainsKey('StdIn')) { $out = $StdIn | & $Exe @ArgList 2>&1 } else { $out = & $Exe @ArgList 2>&1 }
        $code = $LASTEXITCODE
    } finally { $ErrorActionPreference = $old }
    [pscustomobject]@{ Code = $code; Out = (($out | ForEach-Object { "$_" }) -join "`n") }
}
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
function Find-PgBin {
    if ($PgBin) { return $PgBin }
    $c = Get-Command pg_dump -ErrorAction SilentlyContinue
    if ($c) { return (Split-Path $c.Source) }
    $dirs = @(Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object { [int]($_.Name -replace '\D', '0') } -Descending)
    foreach ($d in $dirs) { if (Test-Path -LiteralPath (Join-Path $d.FullName 'bin\pg_dump.exe')) { return (Join-Path $d.FullName 'bin') } }
    $null
}
function Under([string]$path, [string]$root) {
    if (-not $path) { return $false }
    $p = [Environment]::ExpandEnvironmentVariables($path).TrimEnd('\') + '\'
    $p.StartsWith($root.TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase)
}
function Safe-Name([string]$s) { ($s -replace '[^A-Za-z0-9._-]+', '_') }

# ------------------------------------------------------------------ 1. checks
Step '1. Checks'
$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $SkipIis -and -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this from an elevated PowerShell (Run as administrator).' }
$AppRoot = (Resolve-Path -LiteralPath $AppRoot).Path.TrimEnd('\')
$beEnvPath = Join-Path $AppRoot 'backend\.env'
if (-not (Test-Path -LiteralPath $beEnvPath)) { throw "Not found: $beEnvPath (pass -AppRoot)." }
$cfg = Read-DotEnv $beEnvPath
$db = $cfg['DB_DATABASE']
if (-not $db) { throw 'DB_DATABASE missing in backend\.env' }
$bin = Find-PgBin
if (-not $bin) { throw 'PostgreSQL tools (pg_dump) not found: pass -PgBin <PostgreSQL bin folder>.' }
$pgDump = Join-Path $bin 'pg_dump.exe'; $pgRestore = Join-Path $bin 'pg_restore.exe'; $psql = Join-Path $bin 'psql.exe'
Ok "App folder $AppRoot, database $db, PostgreSQL tools in $bin"

$iisOk = $false
if (-not $SkipIis) { try { Import-Module WebAdministration -ErrorAction Stop; $iisOk = $true } catch { Warn 'IIS PowerShell module not available: IIS settings are not saved.' } }
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$out = Join-Path $BackupRoot ("CIRT-FULL-{0}-{1}" -f (Safe-Name $env:COMPUTERNAME), $stamp)
foreach ($d in @('database', 'app', 'iis', 'services', 'tasks', 'php')) { [IO.Directory]::CreateDirectory((Join-Path $out $d)) | Out-Null }
Ok "Backup folder $out"

# ------------------------------------------------------------------ 2. database
Step '2. Database'
$dump = Join-Path $out 'database\cirt-payroll.dump'
$pgVars = @{ PGHOST = $cfg['DB_HOST']; PGPORT = $cfg['DB_PORT']; PGUSER = $cfg['DB_USERNAME']; PGPASSWORD = $cfg['DB_PASSWORD'] }
$counts = [ordered]@{}
$pgVersion = ''
try {
    foreach ($k in $pgVars.Keys) { if ($pgVars[$k]) { Set-Item -Path "Env:$k" -Value $pgVars[$k] } }
    $r = Invoke-Native $pgDump @('-Fc', '-d', $db, '-f', $dump)
    if ($r.Code -ne 0) { throw "pg_dump failed (exit $($r.Code)): $($r.Out)" }
    $r = Invoke-Native $psql @('-d', $db, '-tAc', 'show server_version')
    if ($r.Code -eq 0) { $pgVersion = $r.Out.Trim() }
    foreach ($t in @('cirt_users', 'cirt_employees', 'cirt_payroll_master', 'cirt_monthly_payroll', 'cirt_payroll_periods', 'cirt_retirement_benefits')) {
        $r = Invoke-Native $psql @('-d', $db, '-tAc', "select count(*) from $t")
        if ($r.Code -eq 0) { $counts[$t] = [int64]$r.Out.Trim() }
    }
} finally {
    foreach ($k in $pgVars.Keys) { Remove-Item -Path "Env:$k" -ErrorAction SilentlyContinue }
}
$listed = Invoke-Native $pgRestore @('--list', $dump)
if ($listed.Code -ne 0 -or $listed.Out -notmatch 'cirt_payroll_master') { throw "Database backup written but could not be verified: $dump" }
$dumpHash = (Get-FileHash -LiteralPath $dump -Algorithm SHA256).Hash
Ok ("Database saved and verified ({0} MB), PostgreSQL {1}" -f [math]::Round((Get-Item -LiteralPath $dump).Length / 1MB, 1), $pgVersion)
Ok ('Row counts: ' + (($counts.Keys | ForEach-Object { "$_=$($counts[$_])" }) -join ', '))

# ------------------------------------------------------------------ 3. application files
Step '3. Application files (code, .env files, vendor, node_modules, uploads)'
$exclude = @(
    (Join-Path $AppRoot 'frontend\.next'),
    (Join-Path $AppRoot 'backend\storage\logs'),
    (Join-Path $AppRoot 'backend\storage\framework\cache'),
    (Join-Path $AppRoot 'backend\storage\framework\sessions'),
    (Join-Path $AppRoot 'backend\storage\framework\views')
)
$rcArgs = @($AppRoot, (Join-Path $out 'app'), '/E', '/XJ', '/R:2', '/W:2', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/XD') + $exclude
$r = Invoke-Native 'robocopy.exe' $rcArgs
if ($r.Code -ge 8) { throw "Copying the application folder failed (robocopy $($r.Code)): $($r.Out)" }
$envFiles = @()
foreach ($dir in @('backend', 'frontend', '')) {
    foreach ($n in @('.env', '.env.local', '.env.production', '.env.production.local')) {
        $rel = if ($dir) { "$dir\$n" } else { $n }
        if (Test-Path -LiteralPath (Join-Path (Join-Path $out 'app') $rel)) { $envFiles += $rel }
    }
}
if (-not ($envFiles -contains 'backend\.env')) { throw 'backend\.env was not copied.' }
Ok ('Copied. Settings files included: ' + ($envFiles -join ', '))
$hasStorageLink = Test-Path -LiteralPath (Join-Path $AppRoot 'backend\public\storage')

# ------------------------------------------------------------------ 4. IIS
Step '4. IIS settings'
$sites = @(); $pools = @($AppPools); $modules = @(); $bindings = @()
if ($iisOk) {
    foreach ($s in @(Get-ChildItem IIS:\Sites)) {
        $paths = @($s.physicalPath)
        $paths += @(Get-WebApplication -Site $s.Name | ForEach-Object { $_.PhysicalPath })
        $paths += @(Get-WebVirtualDirectory -Site $s.Name | ForEach-Object { $_.PhysicalPath })
        if (@($paths | Where-Object { Under $_ $AppRoot }).Count -gt 0) {
            $sites += $s.Name
            $pools += $s.applicationPool
            $pools += @(Get-WebApplication -Site $s.Name | ForEach-Object { $_.applicationPool })
            foreach ($b in $s.bindings.Collection) { $bindings += "$($s.Name): $($b.protocol) $($b.bindingInformation)" }
        }
    }
    $pools = @($pools | Where-Object { $_ } | Sort-Object -Unique | Where-Object { Test-Path "IIS:\AppPools\$_" })
    foreach ($p in $pools) {
        $r = Invoke-Native $appcmd @('list', 'apppool', $p, '/config', '/xml')
        if ($r.Code -ne 0) { throw "Exporting app pool $p failed: $($r.Out)" }
        [IO.File]::WriteAllText((Join-Path $out ("iis\apppool-{0}.xml" -f (Safe-Name $p))), $r.Out)
    }
    foreach ($s in $sites) {
        $r = Invoke-Native $appcmd @('list', 'site', $s, '/config', '/xml')
        if ($r.Code -ne 0) { throw "Exporting site $s failed: $($r.Out)" }
        [IO.File]::WriteAllText((Join-Path $out ("iis\site-{0}.xml" -f (Safe-Name $s))), $r.Out)
    }
    foreach ($sec in @(@('fastcgi', 'system.webServer/fastCgi'), @('handlers', 'system.webServer/handlers'), @('proxy', 'system.webServer/proxy'))) {
        $r = Invoke-Native $appcmd @('list', 'config', "/section:$($sec[1])", '/xml')
        if ($r.Code -eq 0) { [IO.File]::WriteAllText((Join-Path $out ("iis\{0}.xml" -f $sec[0])), $r.Out) }
    }
    $modules = @(Get-WebGlobalModule | ForEach-Object { $_.Name })
    [IO.File]::WriteAllLines((Join-Path $out 'iis\global-modules.txt'), $modules)
    $r = Invoke-Native 'netsh.exe' @('http', 'show', 'sslcert')
    [IO.File]::WriteAllText((Join-Path $out 'iis\sslcert.txt'), $r.Out)
    if ($sites.Count -eq 0) { Warn "No IIS site points into $AppRoot." } else { Ok ("Sites: " + ($sites -join ', ')) }
    Ok ("App pools: " + ($pools -join ', '))
}

# ------------------------------------------------------------------ 5. services and scheduled tasks
Step '5. Windows services and scheduled tasks'
$svcInfo = @()
foreach ($svc in @(Get-CimInstance Win32_Service | Where-Object { $_.PathName -and $_.PathName.IndexOf($AppRoot, [StringComparison]::OrdinalIgnoreCase) -ge 0 })) {
    $svcInfo += [pscustomobject]@{ Name = $svc.Name; DisplayName = $svc.DisplayName; PathName = $svc.PathName; StartMode = $svc.StartMode; StartName = $svc.StartName }
    $r = Invoke-Native 'reg.exe' @('export', "HKLM\SYSTEM\CurrentControlSet\Services\$($svc.Name)", (Join-Path $out ("services\{0}.reg" -f (Safe-Name $svc.Name))), '/y')
    if ($r.Code -ne 0) { Warn "Could not export service $($svc.Name)" }
}
if ($svcInfo.Count -gt 0) { $svcInfo | Export-Csv -NoTypeInformation -LiteralPath (Join-Path $out 'services\services.csv'); Ok ('Services: ' + (($svcInfo | ForEach-Object { $_.Name }) -join ', ')) } else { Ok 'No Windows service runs from the app folder' }
$taskNames = @()
foreach ($t in @(Get-ScheduledTask -ErrorAction SilentlyContinue)) {
    $text = (@($t.Actions | ForEach-Object { "$($_.Execute) $($_.Arguments) $($_.WorkingDirectory)" }) -join ' ')
    if ($text -match [regex]::Escape($AppRoot) -or $text -match 'cirt-(full-)?backup') {
        $xmlText = Export-ScheduledTask -TaskName $t.TaskName -TaskPath $t.TaskPath
        [IO.File]::WriteAllText((Join-Path $out ("tasks\{0}.xml" -f (Safe-Name $t.TaskName))), $xmlText, [Text.Encoding]::Unicode)
        $taskNames += $t.TaskName
    }
}
if ($taskNames.Count -gt 0) { Ok ('Scheduled tasks: ' + ($taskNames -join ', ')) } else { Ok 'No scheduled task for the application' }

# ------------------------------------------------------------------ 6. PHP / Node versions
Step '6. Versions'
if (-not $PhpExe) {
    $c = Get-Command php -ErrorAction SilentlyContinue
    if ($c) { $PhpExe = $c.Source }
    elseif (Test-Path -LiteralPath (Join-Path $out 'iis\fastcgi.xml')) {
        $m = [regex]::Match([IO.File]::ReadAllText((Join-Path $out 'iis\fastcgi.xml')), 'fullPath="([^"]*php-cgi\.exe)"', 'IgnoreCase')
        if ($m.Success) { $PhpExe = Join-Path (Split-Path $m.Groups[1].Value) 'php.exe' }
    }
}
$phpVersion = ''; $phpExt = @(); $phpIni = ''
if ($PhpExe -and (Test-Path -LiteralPath $PhpExe)) {
    $phpVersion = (Invoke-Native $PhpExe @('-r', 'echo PHP_VERSION;')).Out.Trim()
    $phpExt = @((Invoke-Native $PhpExe @('-r', 'echo implode(",", get_loaded_extensions());')).Out.Trim().Split(',') | ForEach-Object { $_.ToLower() })
    $phpIni = (Invoke-Native $PhpExe @('-r', 'echo php_ini_loaded_file();')).Out.Trim()
    if ($phpIni -and (Test-Path -LiteralPath $phpIni)) { Copy-Item -LiteralPath $phpIni -Destination (Join-Path $out 'php\php.ini') }
    Ok "PHP $phpVersion ($PhpExe)"
} else { Warn 'php.exe not found: PHP version and settings not recorded (pass -PhpExe).' }
$nodeVersion = ''; $npmVersion = ''
$nodeCmd = Get-Command node -ErrorAction SilentlyContinue
if ($nodeCmd) { $nodeVersion = (Invoke-Native $nodeCmd.Source @('-v')).Out.Trim(); Ok "Node $nodeVersion" }
$npmCmd = Get-Command npm.cmd -ErrorAction SilentlyContinue
if ($npmCmd) { $npmVersion = (Invoke-Native $npmCmd.Source @('-v')).Out.Trim() }

# ------------------------------------------------------------------ 7. info files
$info = [ordered]@{
    format = 'cirt-full-backup/1'
    createdAt = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
    computer = $env:COMPUTERNAME
    os = (Get-CimInstance Win32_OperatingSystem).Caption
    appRoot = $AppRoot
    appPools = $pools
    sites = $sites
    bindings = $bindings
    services = @($svcInfo | ForEach-Object { $_.Name })
    tasks = $taskNames
    database = [ordered]@{ name = $db; host = $cfg['DB_HOST']; port = $cfg['DB_PORT']; user = $cfg['DB_USERNAME']; serverVersion = $pgVersion; file = 'database\cirt-payroll.dump'; sha256 = $dumpHash; rowCounts = $counts }
    php = [ordered]@{ exe = $PhpExe; version = $phpVersion; extensions = $phpExt; ini = $phpIni }
    node = $nodeVersion
    npm = $npmVersion
    iisGlobalModules = $modules
    envFiles = $envFiles
    storageLink = $hasStorageLink
}
[IO.File]::WriteAllText((Join-Path $out 'BACKUP-INFO.json'), ($info | ConvertTo-Json -Depth 5))
$human = @(
    "CIRT Payroll full backup  $($info.createdAt)  on $($info.computer) ($($info.os))",
    "App folder:      $AppRoot",
    "Database:        $db on $($cfg['DB_HOST']):$($cfg['DB_PORT']) as $($cfg['DB_USERNAME']), PostgreSQL $pgVersion",
    "Row counts:      " + (($counts.Keys | ForEach-Object { "$_=$($counts[$_])" }) -join ', '),
    "Database file:   database\cirt-payroll.dump  SHA256 $dumpHash",
    "IIS sites:       " + ($sites -join ', '),
    "Bindings:        " + ($bindings -join ' | '),
    "App pools:       " + ($pools -join ', '),
    "Services:        " + ((@($svcInfo | ForEach-Object { $_.Name })) -join ', '),
    "Scheduled tasks: " + ($taskNames -join ', '),
    "PHP:             $phpVersion  $PhpExe",
    "PHP extensions:  " + ($phpExt -join ', '),
    "Node / npm:      $nodeVersion / $npmVersion",
    "Settings files:  " + ($envFiles -join ', '),
    '',
    'Restore on this or another server:  powershell -ExecutionPolicy Bypass -File .\cirt-restore.ps1 -Backup "<this folder or its .zip>"',
    'This backup contains the database password and the application keys (.env files): keep it safe.'
)
[IO.File]::WriteAllLines((Join-Path $out 'SYSTEM-INFO.txt'), $human)

if ($Zip) {
    Step '7. Zip'
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zipPath = "$out.zip"
    if (Test-Path -LiteralPath $zipPath) { Remove-Item -LiteralPath $zipPath -Force }
    [IO.Compression.ZipFile]::CreateFromDirectory($out, $zipPath, [IO.Compression.CompressionLevel]::Optimal, $false)
    Ok ("{0} ({1} MB)" -f $zipPath, [math]::Round((Get-Item -LiteralPath $zipPath).Length / 1MB, 1))
}

Write-Host ''
Write-Host "FULL BACKUP OK: $out" -ForegroundColor Green
Write-Host 'It contains the database password and application keys: keep it as safe as the server.' -ForegroundColor Yellow

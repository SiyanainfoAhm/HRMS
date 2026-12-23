<#
CIRT Payroll NEW SETTINGS: writes backend\.env and frontend\.env.local for a server installed FROM SOURCE.
Windows PowerShell 5.1 compatible.

You do NOT need this when moving with a full backup (cirt-restore.ps1 brings the .env files along).

     powershell -ExecutionPolicy Bypass -File .\cirt-new-env.ps1
     powershell -ExecutionPolicy Bypass -File .\cirt-new-env.ps1 -CreateDatabase     (also creates the database login + empty database)

It asks, one by one (Enter keeps the value in [brackets]):
  1. Website address staff will type in the browser   e.g. http://192.168.10.5:8081  or  https://payroll.cirt.in
  2. API address (IIS site "CIRT Payroll API")        e.g. http://127.0.0.1:8000
  3. PostgreSQL host, port, database name, database login, and the login's password (hidden, typed twice)
It makes the two secret keys itself (APP_KEY, AUTH_SECRET), tests the database login, writes both files,
and runs "php artisan config:cache". Passwords and keys are never printed.

If the files already exist it stops, unless -Force: then the old files are kept as .env.before-<date> and
their APP_KEY / AUTH_SECRET are reused (so nobody is signed out).

-CreateDatabase: asks the PostgreSQL superuser (postgres) password, hidden, used for this run only, and creates the
login and an EMPTY database owned by it when they do not exist yet. Then fill it with:
     cirt-restore.ps1 -DatabaseOnly -Backup "<daily .dump file>"        (your data)
  or php artisan migrate --force  +  php artisan cirt:provision-payroll-admin     (a brand-new empty system)

Options: -AppRoot (default D:\CIRT Payroll), -WebsiteUrl, -ApiUrl, -DbHost, -DbPort, -DatabaseName, -DbUser,
-PgSuperUser (default postgres), -PgBin, -PhpExe, -SkipDbTest, -Force.
For unattended runs the passwords can come from $env:CIRT_DB_PASSWORD and $env:PGPASSWORD (superuser).
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$WebsiteUrl,
    [string]$ApiUrl,
    [string]$DbHost,
    [string]$DbPort,
    [string]$DatabaseName,
    [string]$DbUser,
    [string]$PgSuperUser = 'postgres',
    [string]$PgBin,
    [string]$PhpExe,
    [switch]$CreateDatabase,
    [switch]$SkipDbTest,
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
$OutputEncoding = New-Object Text.UTF8Encoding $false
$env:PGCLIENTENCODING = 'UTF8'
$utf8 = New-Object Text.UTF8Encoding $false

function Step([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }
function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Warn([string]$t) { Write-Host "  [WARN] $t" -ForegroundColor Yellow; [void]$script:Todo.Add($t) }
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
function Ask([string]$question, [string]$default, [string]$pattern, [string]$help) {
    while ($true) {
        $shown = if ($default) { "$question [$default]" } else { $question }
        $a = (Read-Host $shown).Trim()
        if ($a -eq '') { $a = $default }
        if ($a -and (-not $pattern -or $a -match $pattern)) { return $a }
        Write-Host "    $help" -ForegroundColor Yellow
    }
}
function Read-Secret([string]$prompt) {
    $s = Read-Host $prompt -AsSecureString
    $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
}
function New-RandomBytes([int]$n) { $b = New-Object byte[] $n; $rng = [Security.Cryptography.RandomNumberGenerator]::Create(); try { $rng.GetBytes($b) } finally { $rng.Dispose() }; , $b }
# Value as written in a .env file. Single quotes keep every character literally (no ${...} expansion).
function EnvValue([string]$v) {
    if ($v -match '^[A-Za-z0-9_.:/@+=,\-]*$') { return $v }
    if (-not $v.Contains("'")) { return "'" + $v + "'" }
    throw "The value contains a single quote ('), which a .env file cannot hold safely. Choose a password without '."
}
function QI([string]$s) { '"' + $s.Replace('"', '""') + '"' }
function QL([string]$s) { "'" + $s.Replace("'", "''") + "'" }
function Find-PgBin {
    if ($PgBin) { return $PgBin }
    $c = Get-Command psql.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($c) { return (Split-Path $c.Source) }
    $dirs = @(Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object { [int]($_.Name -replace '\D', '0') } -Descending)
    foreach ($d in $dirs) { if (Test-Path -LiteralPath (Join-Path $d.FullName 'bin\psql.exe')) { return (Join-Path $d.FullName 'bin') } }
    $null
}
function Find-Php {
    if ($PhpExe) { return $PhpExe }
    $c = Get-Command php.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($c) { return $c.Source }
    foreach ($p in @('C:\php\php.exe', 'C:\PHP\php.exe', 'C:\tools\php\php.exe')) { if (Test-Path -LiteralPath $p) { return $p } }
    $hit = Get-ChildItem "$env:ProgramFiles\PHP" -Recurse -Filter php.exe -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1
    if ($hit) { return $hit.FullName }
    $null
}
function Psql([string]$db, [string]$sql, [string]$user, [string]$pass) {
    $old = $env:PGPASSWORD
    try {
        $env:PGPASSWORD = $pass
        Invoke-Native $script:PsqlExe @('-h', $DbHost, '-p', $DbPort, '-U', $user, '-d', $db, '-v', 'ON_ERROR_STOP=1', '-tA', '-f', '-') $sql
    } finally { if ($null -eq $old) { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue } else { $env:PGPASSWORD = $old } }
}

$script:Todo = New-Object Collections.ArrayList
$backendDir = Join-Path $AppRoot 'backend'
$frontendDir = Join-Path $AppRoot 'frontend'
$beEnv = Join-Path $backendDir '.env'
$feEnv = Join-Path $frontendDir '.env.local'

Write-Host ''
Write-Host 'CIRT Payroll - new settings files' -ForegroundColor Cyan
Write-Host "  $beEnv"
Write-Host "  $feEnv"

# ------------------------------------------------------------------ 1. folders and existing files
Step '1. Application folders'
foreach ($d in @($backendDir, $frontendDir)) {
    if (-not (Test-Path -LiteralPath $d -PathType Container)) { throw "Folder not found: $d. Copy the source code there first (source\backend -> backend, the rest of source\ -> frontend), or pass -AppRoot." }
}
if (-not (Test-Path -LiteralPath (Join-Path $backendDir 'artisan'))) { throw "$backendDir has no 'artisan' file: it is not the CIRT Payroll backend folder." }
if (-not (Test-Path -LiteralPath (Join-Path $frontendDir 'package.json'))) { throw "$frontendDir has no package.json: it is not the CIRT Payroll frontend folder." }
Ok "Found $backendDir and $frontendDir"

$oldBe = @{}; $oldFe = @{}
$existing = @(@($beEnv, $feEnv) | Where-Object { Test-Path -LiteralPath $_ })
if ($existing.Count -gt 0) {
    if (-not $Force) {
        Write-Host ''
        Write-Host ('Settings files already exist: ' + ($existing -join ', ')) -ForegroundColor Yellow
        Write-Host 'Nothing was changed. To write new ones (the old ones are kept as .before-<date>), run again with -Force.' -ForegroundColor Yellow
        exit 1
    }
    if (Test-Path -LiteralPath $beEnv) { $oldBe = Read-DotEnv $beEnv }
    if (Test-Path -LiteralPath $feEnv) { $oldFe = Read-DotEnv $feEnv }
    Ok 'Existing files found: their values are offered as defaults, their keys are kept'
}

# ------------------------------------------------------------------ 2. questions
Step '2. Questions (press Enter to keep the value in [brackets])'
$urlPattern = '^https?://[A-Za-z0-9.\-]+(:\d{1,5})?/?$'
$defWeb = if ($oldBe['CORS_ALLOWED_ORIGINS']) { ($oldBe['CORS_ALLOWED_ORIGINS'] -split ',')[0] } else { '' }
if (-not $WebsiteUrl) { $WebsiteUrl = Ask '1) Website address staff type in the browser (e.g. http://192.168.10.5:8081)' $defWeb $urlPattern 'Type it like http://192.168.10.5:8081 or https://payroll.cirt.in (no path after the address).' }
if ($WebsiteUrl -notmatch $urlPattern) { throw "Website address '$WebsiteUrl' is not like http://192.168.10.5:8081" }
$WebsiteUrl = $WebsiteUrl.TrimEnd('/')

$defApi = if ($oldBe['APP_URL']) { $oldBe['APP_URL'] } else { 'http://127.0.0.1:8000' }
if (-not $ApiUrl) { $ApiUrl = Ask '2) API address: IIS site "CIRT Payroll API" (e.g. http://127.0.0.1:8000)' $defApi '^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/api/v1)?/?$' 'Type it like http://127.0.0.1:8000 (this server, the port of the API site).' }
$ApiUrl = ($ApiUrl.TrimEnd('/') -replace '/api/v1$', '')
if ($ApiUrl -notmatch '^https?://[A-Za-z0-9.\-]+(:\d{1,5})?$') { throw "API address '$ApiUrl' is not like http://127.0.0.1:8000" }

$hostPattern = '^[A-Za-z0-9.\-]+$'
if (-not $DbHost) { $DbHost = Ask '3) PostgreSQL server (127.0.0.1 = this server)' $(if ($oldBe['DB_HOST']) { $oldBe['DB_HOST'] } else { '127.0.0.1' }) $hostPattern 'A server name or IP address, e.g. 127.0.0.1' }
if (-not $DbPort) { $DbPort = Ask '4) PostgreSQL port' $(if ($oldBe['DB_PORT']) { $oldBe['DB_PORT'] } else { '5432' }) '^\d{1,5}$' 'A number, usually 5432' }
$namePattern = '^[a-z_][a-z0-9_]{0,62}$'
$nameHelp = 'Use small letters, digits and _ only, starting with a letter (e.g. cirt_payroll).'
if (-not $DatabaseName) { $DatabaseName = Ask '5) Database name' $(if ($oldBe['DB_DATABASE']) { $oldBe['DB_DATABASE'] } else { 'cirt_payroll' }) '^[A-Za-z0-9_\-]{1,63}$' $nameHelp }
if (-not $DbUser) { $DbUser = Ask '6) Database login (user name)' $(if ($oldBe['DB_USERNAME']) { $oldBe['DB_USERNAME'] } else { 'cirt_payroll' }) '^[A-Za-z0-9_\-]{1,63}$' $nameHelp }

if ($env:CIRT_DB_PASSWORD) { $dbPass = $env:CIRT_DB_PASSWORD; Ok 'Database password taken from $env:CIRT_DB_PASSWORD' }
else {
    $keepHint = if ($oldBe['DB_PASSWORD']) { ' (Enter = keep the current one)' } else { '' }
    while ($true) {
        $dbPass = Read-Secret "7) Password of database login $DbUser$keepHint (hidden)"
        if ($dbPass -eq '' -and $oldBe['DB_PASSWORD']) { $dbPass = $oldBe['DB_PASSWORD']; break }
        if ($dbPass.Length -lt 8) { Write-Host '    At least 8 characters.' -ForegroundColor Yellow; continue }
        if ($dbPass.Contains("'")) { Write-Host "    The password cannot contain a single quote (')." -ForegroundColor Yellow; continue }
        if ((Read-Secret '   Type the same password again') -ne $dbPass) { Write-Host '    The two passwords differ. Again:' -ForegroundColor Yellow; continue }
        break
    }
}
[void](EnvValue $dbPass)

$secure = $WebsiteUrl.StartsWith('https://')
$webHost = ($WebsiteUrl -replace '^https?://', '')
$sanctum = @($webHost)
$appKey = if ($oldBe['APP_KEY']) { $oldBe['APP_KEY'] } else { 'base64:' + [Convert]::ToBase64String((New-RandomBytes 32)) }
$authSecret = if ($oldFe['AUTH_SECRET'] -and $oldFe['AUTH_SECRET'].Length -ge 32) { $oldFe['AUTH_SECRET'] } else { -join ((New-RandomBytes 48) | ForEach-Object { $_.ToString('x2') }) }

Write-Host ''
Write-Host '  Summary (secrets not shown):'
Write-Host "    Website address   $WebsiteUrl   (HTTPS cookies: $($secure.ToString().ToLower()))"
Write-Host "    API address       $ApiUrl   (frontend uses $ApiUrl/api/v1)"
Write-Host "    Database          $DatabaseName on ${DbHost}:$DbPort, login $DbUser"
Write-Host ("    APP_KEY           " + $(if ($oldBe['APP_KEY']) { 'kept from the current file' } else { 'new, generated' }))
Write-Host ("    AUTH_SECRET       " + $(if ($oldFe['AUTH_SECRET'] -and $oldFe['AUTH_SECRET'].Length -ge 32) { 'kept from the current file' } else { 'new, generated' }))

# ------------------------------------------------------------------ 3. database
$bin = Find-PgBin
if ($bin) { $script:PsqlExe = Join-Path $bin 'psql.exe' }
if ($CreateDatabase) {
    Step '3. Database login and empty database'
    if (-not $bin) { throw 'PostgreSQL tools (psql) not found: install PostgreSQL or pass -PgBin <PostgreSQL bin folder>.' }
    if ($DatabaseName -notmatch $namePattern -or $DbUser -notmatch $namePattern) { throw "To create them, the database name and login must be $nameHelp" }
    $suPass = if ($env:PGPASSWORD) { $env:PGPASSWORD } else { Read-Secret "Password of the PostgreSQL superuser '$PgSuperUser' (hidden, used only now)" }
    $r = Psql 'postgres' 'select 1;' $PgSuperUser $suPass
    if ($r.Code -ne 0) { throw "Cannot log in to PostgreSQL as $PgSuperUser on ${DbHost}:${DbPort}: $($r.Out)" }
    $r = Psql 'postgres' ("select 1 from pg_roles where rolname = " + (QL $DbUser) + ";") $PgSuperUser $suPass
    if ($r.Out.Trim() -eq '1') {
        Ok "Login $DbUser already exists (its password is not changed)"
    } else {
        $r = Psql 'postgres' ("create role " + (QI $DbUser) + " login password " + (QL $dbPass) + ";") $PgSuperUser $suPass
        if ($r.Code -ne 0) { throw "Creating login $DbUser failed: $($r.Out)" }
        Ok "Login $DbUser created"
    }
    $r = Psql 'postgres' ("select 1 from pg_database where datname = " + (QL $DatabaseName) + ";") $PgSuperUser $suPass
    if ($r.Out.Trim() -eq '1') {
        Ok "Database $DatabaseName already exists (left as it is)"
    } else {
        $r = Psql 'postgres' ("create database " + (QI $DatabaseName) + " owner " + (QI $DbUser) + " encoding 'UTF8' template template0;") $PgSuperUser $suPass
        if ($r.Code -ne 0) { throw "Creating database $DatabaseName failed: $($r.Out)" }
        Ok "Empty database $DatabaseName created, owned by $DbUser"
    }
    $suPass = $null
}

$dbEmpty = $null
if (-not $SkipDbTest) {
    Step $(if ($CreateDatabase) { '4. Database login test' } else { '3. Database login test' })
    if (-not $bin) { Warn 'psql not found, so the database login was not tested (pass -PgBin to test it).' }
    else {
        $r = Psql $DatabaseName "select count(*) from information_schema.tables where table_schema = 'public' and table_name = 'cirt_payroll_master';" $DbUser $dbPass
        if ($r.Code -eq 0) {
            Ok "Login $DbUser can open database $DatabaseName"
            $dbEmpty = ($r.Out.Trim() -eq '0')
        } elseif ($r.Out -match 'does not exist') {
            Warn "Database or login does not exist yet ($($r.Out.Split("`n")[0])). Run this script again with -CreateDatabase, or create them in pgAdmin."
        } elseif ($r.Out -match 'password authentication failed') {
            Warn "PostgreSQL refused the password of $DbUser. The files are written anyway; correct DB_PASSWORD or the login's password."
        } else {
            Warn "Database login test failed: $($r.Out.Split("`n")[0])"
        }
    }
}

# ------------------------------------------------------------------ 4. write files
Step 'Writing the settings files'
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
foreach ($f in @($beEnv, $feEnv)) {
    if (Test-Path -LiteralPath $f) { Copy-Item -LiteralPath $f -Destination "$f.before-$stamp"; Ok "Old file kept: $f.before-$stamp" }
}

$be = @"
# CIRT Payroll backend settings. Written by cirt-new-env.ps1 on $(Get-Date -Format 'yyyy-MM-dd HH:mm').
# After changing anything here, run in this folder:  php artisan config:cache
APP_NAME="CIRT Payroll"
APP_ORGANIZATION_NAME="CIRT"
DEFAULT_COMPANY_CODE="CIRT"
DISABLE_PUBLIC_SIGNUP=true

APP_ENV=production
APP_DEBUG=false
APP_KEY=$appKey
# Must stay Asia/Kolkata: payroll dates depend on it.
APP_TIMEZONE=Asia/Kolkata
APP_URL=$ApiUrl

LOG_CHANNEL=stack
LOG_LEVEL=warning
CACHE_STORE=file
SESSION_DRIVER=file

DB_CONNECTION=pgsql
DB_HOST=$DbHost
DB_PORT=$DbPort
DB_DATABASE=$DatabaseName
DB_USERNAME=$DbUser
DB_PASSWORD=$(EnvValue $dbPass)
DB_SCHEMA=public

# Website address(es) staff use, comma-separated, and the same without http(s)://
CORS_ALLOWED_ORIGINS=$WebsiteUrl
SANCTUM_STATEFUL_DOMAINS=$($sanctum -join ',')
"@
$fe = @"
# CIRT Payroll frontend settings. Written by cirt-new-env.ps1 on $(Get-Date -Format 'yyyy-MM-dd HH:mm').
# After changing anything here, run in this folder:  npm run build   then restart the app pool "CIRT Payroll Frontend".
API_URL=$ApiUrl/api/v1
# Changing AUTH_SECRET signs every user out.
AUTH_SECRET=$authSecret
COOKIE_SECURE=$($secure.ToString().ToLower())
# SESSION_MAX_AGE_SECONDS=28800
"@
[IO.File]::WriteAllText($beEnv, ($be -replace "`r?`n", "`r`n") + "`r`n", $utf8)
Ok "Written $beEnv"
[IO.File]::WriteAllText($feEnv, ($fe -replace "`r?`n", "`r`n") + "`r`n", $utf8)
Ok "Written $feEnv"
$dbPass = $null

# ------------------------------------------------------------------ 5. Laravel picks up the settings
Step 'Laravel settings cache'
$php = Find-Php
if (-not $php) { Warn "PHP not found: in $backendDir run  php artisan config:cache" }
elseif (-not (Test-Path -LiteralPath (Join-Path $backendDir 'vendor\autoload.php'))) { Warn "$backendDir\vendor is missing: run  composer install --no-dev  then  php artisan config:cache" }
else {
    Push-Location $backendDir
    try {
        $r = Invoke-Native $php @('artisan', 'config:cache')
        if ($r.Code -eq 0) { Ok 'php artisan config:cache' } else { Warn "php artisan config:cache failed: $($r.Out)" }
    } finally { Pop-Location }
}

# ------------------------------------------------------------------ report
Write-Host ''
Write-Host 'DONE. Settings files are written.' -ForegroundColor Green
Write-Host 'Next steps:' -ForegroundColor Cyan
$n = 1
if ($dbEmpty -eq $true -or ($null -eq $dbEmpty -and $CreateDatabase)) {
    Write-Host "  $n. Fill the database:"; $n++
    Write-Host '       with your data:  powershell -ExecutionPolicy Bypass -File .\cirt-restore.ps1 -DatabaseOnly -Backup "<daily .dump file>"'
    Write-Host "       brand-new, empty: in $backendDir run  php artisan migrate --force   then  php artisan cirt:provision-payroll-admin"
}
Write-Host "  $n. In $frontendDir run  npm run build   (the frontend reads its settings when it is built)"; $n++
Write-Host "  $n. Restart the app pools 'CIRT Payroll API' and 'CIRT Payroll Frontend' (IIS Manager > Application Pools)"; $n++
Write-Host "  $n. Open $WebsiteUrl and log in"
if ($script:Todo.Count -gt 0) {
    Write-Host ''
    Write-Host 'STILL TO DO BY HAND:' -ForegroundColor Yellow
    foreach ($t in $script:Todo) { Write-Host "  - $t" -ForegroundColor Yellow }
}
Write-Host ''
Write-Host 'Keep the passwords on the credentials sheet. These two files hold secrets: do not e-mail them.' -ForegroundColor DarkYellow

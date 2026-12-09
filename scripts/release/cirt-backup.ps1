<#
CIRT Payroll database backup (Windows PowerShell 5.1 compatible).

Creates a full PostgreSQL backup (pg_dump custom format) of the CIRT Payroll database, verifies it with
pg_restore --list, and optionally removes this script's own backups older than -KeepDays.
The database connection is read from <AppRoot>\backend\.env (DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME,
DB_PASSWORD) and given to pg_dump for this run only. Nothing is printed or saved except the backup file.

  powershell -ExecutionPolicy Bypass -File .\cirt-backup.ps1
  powershell -ExecutionPolicy Bypass -File .\cirt-backup.ps1 -BackupDir E:\CIRT-DB-Backups -KeepDays 30

Restore (see the Implementation Manual, section 7): pg_restore --clean --if-exists -d <database> <file>.dump
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackupDir = 'D:\CIRT-DB-Backups',
    [int]$KeepDays = 0,            # 0 = keep everything
    [string]$PgDumpExe
)
$ErrorActionPreference = 'Stop'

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
    return $vals
}
function Find-PgDump {
    if ($PgDumpExe) { return $PgDumpExe }
    $c = Get-Command pg_dump -ErrorAction SilentlyContinue
    if ($c) { return $c.Source }
    $dirs = @(Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory -ErrorAction SilentlyContinue | Sort-Object { [int]($_.Name -replace '\D', '0') } -Descending)
    foreach ($dir in $dirs) { $p = Join-Path $dir.FullName 'bin\pg_dump.exe'; if (Test-Path -LiteralPath $p) { return $p } }
    return $null
}

$envFile = Join-Path $AppRoot 'backend\.env'
if (-not (Test-Path -LiteralPath $envFile)) { throw "Not found: $envFile (pass -AppRoot)." }
$cfg = Read-DotEnv $envFile
$db = $cfg['DB_DATABASE']
if (-not $db) { throw 'DB_DATABASE missing in backend\.env' }
$pgDump = Find-PgDump
if (-not $pgDump) { throw 'pg_dump not found: pass -PgDumpExe <full path to pg_dump.exe>.' }
$pgRestore = Join-Path (Split-Path $pgDump) 'pg_restore.exe'

[IO.Directory]::CreateDirectory($BackupDir) | Out-Null
$file = Join-Path $BackupDir ("cirt-payroll-{0}-{1}.dump" -f $db, (Get-Date -Format 'yyyyMMdd-HHmmss'))

$pgVars = @{ PGHOST = $cfg['DB_HOST']; PGPORT = $cfg['DB_PORT']; PGUSER = $cfg['DB_USERNAME']; PGPASSWORD = $cfg['DB_PASSWORD'] }
try {
    foreach ($k in $pgVars.Keys) { if ($pgVars[$k]) { Set-Item -Path "Env:$k" -Value $pgVars[$k] } }
    & $pgDump -Fc -d $db -f $file
    if ($LASTEXITCODE -ne 0) { throw "pg_dump failed (exit $LASTEXITCODE)." }
} finally {
    foreach ($k in $pgVars.Keys) { Remove-Item -Path "Env:$k" -ErrorAction SilentlyContinue }
}
$listed = & $pgRestore --list $file
if ($LASTEXITCODE -ne 0 -or -not ($listed | Select-String 'cirt_payroll_master')) {
    throw "Backup written but could not be verified: $file"
}
$sizeMb = [math]::Round((Get-Item -LiteralPath $file).Length / 1MB, 1)
Write-Host "Backup OK: $file ($sizeMb MB, verified)" -ForegroundColor Green

if ($KeepDays -gt 0) {
    $cut = (Get-Date).AddDays(-$KeepDays)
    $old = @(Get-ChildItem -LiteralPath $BackupDir -Filter 'cirt-payroll-*.dump' | Where-Object { $_.LastWriteTime -lt $cut })
    foreach ($o in $old) { Remove-Item -LiteralPath $o.FullName -Force }
    if ($old.Count -gt 0) { Write-Host "Removed $($old.Count) backup(s) older than $KeepDays days." }
}

<#
CIRT Payroll - October 2026 data rollout on the LIVE server (after the release is deployed).
Server layout: D:\CIRT Payroll\backend and D:\CIRT Payroll\frontend. Windows PowerShell 5.1 compatible. Run from an ELEVATED PowerShell.

  .\rollout-oct-2026.ps1 -ChecksOnly      # preflight + current numbers + read-only report; changes nothing
  .\rollout-oct-2026.ps1                  # the rollout: every step is a dry run first, then you type its code to apply it
  .\rollout-oct-2026.ps1 -StartAt D5      # resume after a stop (steps already applied show "nothing to change" and are skipped anyway)

Steps, in order (each: dry run -> you read it -> type the step code in CAPITALS -> apply -> re-check that nothing is left):
  D1b  remove the placeholder quarter "Q1- 400" and its orphan assignment
  D1c  quarter rents from backend\database\data\quarter_rents.json (21 quarters, 21 open assignments, total 15,690)
  D4   DA / TR arrears and CPF Arr from DA_Arrears_Entry_Oct2026.xlsx
  D5   EL encashment from Encashment_Entry_Oct2026.xlsx
  D6   leave lines / Transport 0 from leave_edits.json
  D7   CPF re-derived from the paid lines
  D8   employee 043: Special Allowance 200
  D9   row-level arrear fields aligned with the paid arrear lines
  FINAL  October totals Gross 1,14,12,817 | Total Deductions 27,83,121 | Net 86,29,696 | employee 042: gross 1,14,223 / net 88,325
Before D1b: preflight, a FULL verified pg_dump of the live database, and the three rollout command files + draft-edit-replay.ts are installed.
Nothing here stops the app pools: do NOT open October in Run Payroll while it runs (a save from the screen changes the draft version and the
next step stops with a version conflict; nothing is lost, re-run with -StartAt).
The database password is never read or printed: use PGPASSFILE (or %APPDATA%\postgresql\pgpass.conf) or PGSERVICE.
#>
[CmdletBinding()]
param(
    [string]$RolloutDir = $PSScriptRoot,
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$BackendDir,
    [string]$FrontendDir,
    [string]$BackupRoot = 'D:\CIRT-rollout-backups',
    [string]$PhpExe = 'php',
    [string]$NodeExe = 'node',
    [string]$PgDumpExe,
    [string]$PgRestoreExe,
    [string]$AuditUser = 'admin@cirtindia.com',
    [ValidateSet('D1b', 'D1c', 'D4', 'D5', 'D6', 'D7', 'D8', 'D9')][string]$StartAt = 'D1b',
    [switch]$ChecksOnly
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0
if (-not $BackendDir) { $BackendDir = Join-Path $AppRoot 'backend' }
if (-not $FrontendDir) { $FrontendDir = Join-Path $AppRoot 'frontend' }
$Year = 2026
$Month = 10
$script:RunId = Get-Date -Format 'yyyyMMdd-HHmmss'
$script:Db = $null
$script:DumpFile = $null
$script:Applied = New-Object System.Collections.ArrayList
$script:StepOrder = @('D1b', 'D1c', 'D4', 'D5', 'D6', 'D7', 'D8', 'D9')

# ------------------------------------------------------------------ helpers
function Say([string]$Text, [string]$Color = 'Gray') { Write-Host $Text -ForegroundColor $Color }
function Step([string]$Text) { Write-Host ''; Write-Host "== $Text" -ForegroundColor Cyan }
function Ok([string]$Text) { Write-Host "  [ OK ] $Text" -ForegroundColor Green }
function Warn([string]$Text) { Write-Host "  [WARN] $Text" -ForegroundColor Yellow }
function Bad([string]$Text) { Write-Host "  [FAIL] $Text" -ForegroundColor Red }
function Clean([string]$Text) { return ($Text -replace "\x1B\[[0-9;]*m", '') }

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
            $t = Clean ("$_")
            [void]$lines.Add($t)
            if (-not $Quiet) { Write-Host "    $t" }
        }
        $code = $LASTEXITCODE
    } catch {
        [void]$lines.Add($_.Exception.Message)
        $code = -1
    } finally {
        if ($WorkDir) { Pop-Location }
        $ErrorActionPreference = $prev
    }
    return @{ Code = $code; Output = ($lines -join "`n") }
}

function Artisan([string[]]$ArtisanArgs, [switch]$Quiet) {
    return (Run $PhpExe (@('artisan') + $ArtisanArgs) $BackendDir -Quiet:$Quiet)
}

function Get-EnvValue([string]$File, [string]$Key) {
    if (-not (Test-Path -LiteralPath $File -PathType Leaf)) { return $null }
    $line = Get-Content -LiteralPath $File | Where-Object { $_ -match ('^\s*' + [regex]::Escape($Key) + '\s*=') } | Select-Object -Last 1
    if (-not $line) { return $null }
    return (($line -split '=', 2)[1]).Trim().Trim('"').Trim("'")
}

function ToInt([string]$s) { return [int64](($s -replace ',', '').Trim()) }
function Fmt([int64]$n) { return $n.ToString('N0', [Globalization.CultureInfo]::InvariantCulture) }

function Confirm-Code([string]$Code, [string]$What) {
    $a = Read-Host "Type $Code (capitals) to APPLY $What to the live database now, anything else to STOP"
    if ($a -cne $Code) { throw "STOPPED_BY_USER:$Code" }
}

# ---- draft numbers
function Get-Totals {
    $r = Artisan @('payroll:draft-totals', "--year=$Year", "--month=$Month") -Quiet
    if ($r.Code -ne 0) { throw 'payroll:draft-totals failed.' }
    $o = $r.Output
    $t = @{}
    if ($o -notmatch 'version\s+(\d+).*employees\s+(\d+)') { throw "Cannot read the draft header:`n$o" }
    $t.Version = [int]$Matches[1]; $t.Employees = [int]$Matches[2]
    if ($o -notmatch 'stored\s*:\s*Gross ([\d,]+) \| Total Deductions ([\d,]+) \| Net ([\d,]+)') { throw "Cannot read the stored totals:`n$o" }
    $t.SGross = ToInt $Matches[1]; $t.SDed = ToInt $Matches[2]; $t.SNet = ToInt $Matches[3]
    if ($o -notmatch 'shown\s*:\s*Gross ([\d,]+) \| Total Deductions ([\d,]+) \| Net ([\d,]+) \| Quarter Rent ([\d,]+)') { throw "Cannot read the shown totals:`n$o" }
    $t.Gross = ToInt $Matches[1]; $t.Ded = ToInt $Matches[2]; $t.Net = ToInt $Matches[3]; $t.ShownQR = ToInt $Matches[4]
    if ($o -notmatch 'CPF ([\d,]+) \| CPF Arr \(DA CPF\) ([\d,]+) \| Special Allowance ([\d,]+) \| Quarter Rent ([\d,]+) for (\d+) employee') { throw "Cannot read the CPF line:`n$o" }
    $t.Cpf = ToInt $Matches[1]; $t.CpfArr = ToInt $Matches[2]; $t.SA = ToInt $Matches[3]; $t.QR = ToInt $Matches[4]; $t.QRN = [int]$Matches[5]
    return $t
}

function Show-Totals([hashtable]$T, [string]$Label) {
    Say ("  {0}: draft v{1}, {2} employees | Gross {3} | Total Deductions {4} | Net {5} | CPF {6} | CPF Arr {7} | Special Allowance {8} | Quarter Rent {9} for {10}" -f $Label, $T.Version, $T.Employees, (Fmt $T.Gross), (Fmt $T.Ded), (Fmt $T.Net), (Fmt $T.Cpf), (Fmt $T.CpfArr), (Fmt $T.SA), (Fmt $T.QR), $T.QRN) 'White'
}

# After a step: warn (not stop) when the numbers differ from what the same step gave locally.
function Check-Checkpoint([string]$Step, [hashtable]$Expect) {
    $t = Get-Totals
    Show-Totals $t "after $Step"
    $map = @{ Gross = 'SGross'; Ded = 'SDed'; Net = 'SNet'; Cpf = 'Cpf' }
    $bad = @()
    foreach ($k in $Expect.Keys) { $have = $t[$map[$k]]; if ($have -ne $Expect[$k]) { $bad += ("{0} {1} (local gave {2})" -f $k, (Fmt $have), (Fmt $Expect[$k])) } }
    if ($bad.Count -eq 0) { Ok "$Step : matches the local run ($(($Expect.Keys | Sort-Object) -join ', '))" }
    else { Warn "$Step : differs from the local run: $($bad -join '; '). Read it before the next step; live may legitimately differ." }
}

# ---- one generic "dry run, confirm, apply, re-check" runner
# $Spec: Code, Title, Expect (text), DryArgs, ApplyArgs, NothingPattern (dry-run text meaning "already done"), ApplyOk (regex), Count (optional regex+expected)
function Do-Step([hashtable]$Spec) {
    foreach ($k in @('NothingPattern', 'CountCheck', 'Checkpoint', 'NoRecheck', 'OldNewSame')) { if (-not $Spec.ContainsKey($k)) { $Spec[$k] = $null } }   # strict mode: absent keys must exist
    Step ("{0}: {1}" -f $Spec.Code, $Spec.Title)
    Say ("  Expected (from the local run): " + $Spec.Expect) 'Gray'
    $dry = Artisan $Spec.DryArgs
    if ($dry.Code -ne 0) { throw "$($Spec.Code) dry run failed (exit $($dry.Code)). Nothing was changed." }
    # A SKIP line is the safety check of the sheet steps ("the draft does not hold what the sheet says is now in the app"): stop. The only
    # SKIP lines that are expected are sheet rows that carry no "Name in app" (they are skipped by design, same as in the local run).
    $skipLines = @([regex]::Matches($dry.Output, '(?m)^\s*SKIP .*$') | ForEach-Object { $_.Value.Trim() })
    $unexpected = @($skipLines | Where-Object { $_ -notmatch "no 'Name in app' on the sheet" })
    if ($unexpected.Count -gt 0) {
        throw ("{0} dry run SKIPPED {1} row(s) because the draft does not hold the value the sheet says is now in the app (first: {2}). Nothing was changed. If this step was already applied, restart with -StartAt after it; otherwise live differs from the local state: stop and ask." -f $Spec.Code, $unexpected.Count, $unexpected[0])
    }
    if ($skipLines.Count -gt 0) { Warn ("{0} sheet row(s) without a 'Name in app' are skipped by design (the local run skipped them too)." -f $skipLines.Count) }
    if ($dry.Output -match '(?m)^\s*(ANOMALIES|REFUSING)') { throw "$($Spec.Code) dry run reported ANOMALIES / REFUSING (above). Nothing was changed; do not apply until they are understood." }
    if ($Spec.NothingPattern -and $dry.Output -match $Spec.NothingPattern) { Ok "$($Spec.Code): nothing to change (already done)"; return }
    if ($Spec.OldNewSame) {
        $olds = @([regex]::Matches($dry.Output, '(?m)^\s+old\s+(.*)$') | ForEach-Object { $_.Groups[1].Value })
        $news = @([regex]::Matches($dry.Output, '(?m)^\s+new\s+(.*)$') | ForEach-Object { $_.Groups[1].Value })
        if ($olds.Count -gt 0 -and $olds.Count -eq $news.Count -and (($olds -join '|') -ceq ($news -join '|'))) { Ok "$($Spec.Code): old and new are identical for every employee (already done)"; return }
    }
    if ($Spec.CountCheck) {
        if ($dry.Output -match $Spec.CountCheck.Pattern) {
            $n = [int]$Matches[1]
            if ($n -ne $Spec.CountCheck.Expected) { Warn ("{0} would change {1}; the local run changed {2}. Read the lines above." -f $Spec.Code, $n, $Spec.CountCheck.Expected) } else { Ok ("{0}: {1} as expected" -f $Spec.Code, $n) }
        } else { Warn 'Could not read the count from the dry run.' }
    }
    Confirm-Code $Spec.Code $Spec.Title
    $ap = Artisan $Spec.ApplyArgs
    if ($ap.Code -ne 0 -or $ap.Output -notmatch $Spec.ApplyOk) { throw "$($Spec.Code) --apply did not report success (above). It runs in one transaction, so nothing should have changed: check with the dry run." }
    [void]$script:Applied.Add($Spec.Code)
    Ok "$($Spec.Code) applied"
    if ($Spec.NothingPattern -and -not $Spec.NoRecheck) {
        $chk = Artisan $Spec.DryArgs -Quiet
        if ($chk.Code -ne 0 -or $chk.Output -notmatch $Spec.NothingPattern) { throw "$($Spec.Code): after the apply a second dry run still finds something to change. Stop and look (the apply itself succeeded)." }
        Ok "$($Spec.Code): second dry run finds nothing left"
    }
    if ($Spec.Checkpoint) { Check-Checkpoint $Spec.Code $Spec.Checkpoint }
}

function Step-Enabled([string]$Code) { return ([array]::IndexOf($script:StepOrder, $Code) -ge [array]::IndexOf($script:StepOrder, $StartAt)) }

# ------------------------------------------------------------------ main
$transcript = $null
try {
    $logDir = Join-Path $BackupRoot ("rollout-$script:RunId")
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    $transcript = Join-Path $logDir 'rollout.log'
    try { Start-Transcript -Path $transcript -Force | Out-Null } catch { $transcript = $null }

    Step 'PREFLIGHT (read-only)'
    $failures = New-Object System.Collections.ArrayList
    if (-not (Test-Path -LiteralPath (Join-Path $BackendDir 'artisan'))) { Bad "no artisan in $BackendDir"; [void]$failures.Add('artisan') } else { Ok "backend: $BackendDir" }
    $php = Run $PhpExe @('-r', 'echo PHP_VERSION;') $null -Quiet
    if ($php.Code -ne 0 -or $php.Output -notmatch '^(\d+)\.(\d+)') { Bad "PHP not usable ($PhpExe)"; [void]$failures.Add('php') }
    elseif ([int]$Matches[1] -lt 8 -or ([int]$Matches[1] -eq 8 -and [int]$Matches[2] -lt 4)) { Bad "PHP $($php.Output) is older than 8.4"; [void]$failures.Add('php version') } else { Ok "PHP $($php.Output)" }
    $node = Run $NodeExe @('-v') $null -Quiet
    if ($node.Code -ne 0) { Bad 'node not found (the leave-lines step needs it)'; [void]$failures.Add('node') } else { Ok "node $($node.Output)" }
    foreach ($rel in @('src\lib\govRunRowCompute.ts', 'node_modules\tsx\dist\cli.mjs', 'tsconfig.json')) {
        if (Test-Path -LiteralPath (Join-Path $FrontendDir $rel)) { Ok "frontend\$rel present" }
        else { Bad "frontend\$rel is missing (tsx is installed by npm ci in the frontend folder)"; [void]$failures.Add($rel) }
    }

    # the rollout files and their hashes
    $hashFile = Join-Path $RolloutDir 'ROLLOUT-FILES.sha256'
    if (-not (Test-Path -LiteralPath $hashFile)) { Bad "no ROLLOUT-FILES.sha256 in $RolloutDir"; [void]$failures.Add('hash file') }
    else {
        $n = 0
        foreach ($l in (Get-Content -LiteralPath $hashFile | Where-Object { $_ -match '^[0-9A-Fa-f]{64}\s+\S' })) {
            $h = $l.Substring(0, 64).ToUpper(); $rel = $l.Substring(64).Trim()
            $p = Join-Path $RolloutDir ($rel -replace '/', '\')
            if (-not (Test-Path -LiteralPath $p)) { Bad "missing file: $rel"; [void]$failures.Add($rel); continue }
            $have = (Get-FileHash -LiteralPath $p -Algorithm SHA256).Hash
            if ($have -ne $h) { Bad "SHA-256 differs: $rel"; [void]$failures.Add("hash $rel") } else { $n++ }
        }
        if ($n -gt 0 -and $failures.Count -eq 0) { Ok "$n rollout file(s) match ROLLOUT-FILES.sha256" }
    }
    foreach ($rel in @('DA_Arrears_Entry_Oct2026.xlsx', 'Encashment_Entry_Oct2026.xlsx', 'leave_edits.json', 'draft-edit-replay.ts', 'app\ApplyLeaveLines.php', 'app\DraftEmployeeView.php', 'app\MasterArrearsReport.php')) {
        if (-not (Test-Path -LiteralPath (Join-Path $RolloutDir $rel))) { Bad "rollout file missing: $rel"; [void]$failures.Add($rel) }
    }
    if (-not (Test-Path -LiteralPath (Join-Path $BackendDir 'database\data\quarter_rents.json'))) { Bad 'backend\database\data\quarter_rents.json is missing (it is part of the release)'; [void]$failures.Add('quarter_rents.json') }

    # database name / tools / password source (never printed)
    $beEnv = Join-Path $BackendDir '.env'
    $db = if ($env:DB_DATABASE) { $env:DB_DATABASE } else { Get-EnvValue $beEnv 'DB_DATABASE' }
    if (-not $db) { Bad 'DB_DATABASE not found'; [void]$failures.Add('DB_DATABASE') } else { $script:Db = $db; Ok "database: $db" }
    if (-not $env:PGHOST) { $h = if ($env:DB_HOST) { $env:DB_HOST } else { Get-EnvValue $beEnv 'DB_HOST' }; if ($h) { $env:PGHOST = $h } }
    if (-not $env:PGPORT) { $p = if ($env:DB_PORT) { $env:DB_PORT } else { Get-EnvValue $beEnv 'DB_PORT' }; if ($p) { $env:PGPORT = $p } }
    if (-not $env:PGUSER) { $u = if ($env:DB_USERNAME) { $env:DB_USERNAME } else { Get-EnvValue $beEnv 'DB_USERNAME' }; if ($u) { $env:PGUSER = $u } }
    $pgDump = Find-Tool $PgDumpExe 'pg_dump.exe'
    $pgRestore = Find-Tool $PgRestoreExe 'pg_restore.exe'
    if ($pgDump) { Ok "pg_dump: $pgDump" } else { Bad 'pg_dump.exe not found (pass -PgDumpExe)'; [void]$failures.Add('pg_dump') }
    if ($pgRestore) { Ok "pg_restore: $pgRestore" } else { Bad 'pg_restore.exe not found (pass -PgRestoreExe)'; [void]$failures.Add('pg_restore') }
    $pgpass = if ($env:PGPASSFILE) { $env:PGPASSFILE } else { Join-Path $env:APPDATA 'postgresql\pgpass.conf' }
    if ($env:PGSERVICE -or (Test-Path -LiteralPath $pgpass -PathType Leaf)) { Ok 'database password source present (not read)' } else { Bad "no pgpass file ($pgpass) and no PGSERVICE"; [void]$failures.Add('pgpass') }

    if ($failures.Count -eq 0) {
        $ms = Artisan @('migrate:status') -Quiet
        if ($ms.Code -ne 0) { Bad 'migrate:status failed'; [void]$failures.Add('migrate:status') }
        elseif ($ms.Output -match '(?m)\bPending\b') { Bad 'migrations are still pending: deploy the release first'; [void]$failures.Add('pending migrations') } else { Ok 'no pending migrations' }
        $sc = Artisan @('payroll:schema-check') -Quiet
        if ($sc.Code -ne 0) { Bad 'payroll:schema-check failed'; Say $sc.Output; [void]$failures.Add('schema-check') } else { Ok 'payroll:schema-check passed' }
        $au = Artisan @('payroll:retired-fields-audit') -Quiet
        if ($au.Code -ne 0) { Bad 'retired-fields audit is not clean'; Say $au.Output; [void]$failures.Add('retired audit') } else { Ok 'retired-fields audit clean' }
    }
    if ($failures.Count -gt 0) { throw ('Preflight failed: ' + ($failures -join '; ')) }
    Ok 'preflight passed'

    Step 'INSTALL the read-only command files (payroll:draft-employee, payroll:master-arrears-report)'
    $cmdDir = Join-Path $BackendDir 'app\Console\Commands'
    foreach ($f in @('DraftEmployeeView.php', 'MasterArrearsReport.php')) {
        $src = Join-Path $RolloutDir "app\$f"
        $lint = Run $PhpExe @('-l', $src) $null -Quiet
        if ($lint.Code -ne 0) { throw "php -l failed for $f : $($lint.Output)" }
        Copy-Item -LiteralPath $src -Destination (Join-Path $cmdDir $f) -Force
        Ok "installed $f (read-only command)"
    }
    $lst = Artisan @('list', '--raw') -Quiet
    foreach ($c in @('payroll:draft-employee', 'payroll:master-arrears-report')) { if ($lst.Output -notmatch [regex]::Escape($c)) { throw "artisan does not list $c after the install." } }

    Step 'CURRENT STATE (before anything is changed)'
    $before = Get-Totals
    Show-Totals $before 'now'
    $pa = Artisan @('payroll:draft-employee', '042', "--year=$Year", "--month=$Month")
    if ($pa.Code -ne 0 -or $pa.Output -notmatch 'Pathare') { throw 'Employee code 042 is not "Pathare" in the draft: stop, the codes differ from the local ones.' }
    if ($pa.Output -match 'stored\s*:\s*Gross ([\d,]+)') { if ((ToInt $Matches[1]) -eq 92444) { Ok 'Pathare stored gross is 92,444: the old uncorrected draft, as expected' } else { Warn "Pathare stored gross is $($Matches[1]), not 92,444. Read the dry runs carefully." } }
    if ($before.SGross -eq 11412817 -and $before.SDed -eq 2783121 -and $before.SNet -eq 8629696) { Warn 'The draft already shows the FINAL numbers: the rollout may have been applied already.' }

    if ($ChecksOnly) {
        Step 'REPORT ONLY: stale arrears in Payroll Master'
        [void](Artisan @('payroll:master-arrears-report'))
        Say 'Checks only: no data was changed (only the two read-only command files were copied into backend\app\Console\Commands).' 'Green'
        return
    }

    Step 'START'
    Say 'Nobody should open October in Run Payroll or Payroll Master while this runs.' 'Yellow'
    $go = Read-Host 'Type START (capitals) to take the backup and begin, anything else to stop'
    if ($go -cne 'START') { throw 'STOPPED_BY_USER:START' }

    Step 'BACKUP: full database dump, verified'
    $dump = Join-Path $logDir ("$($script:Db)-before-october-rollout.dump")
    Say "pg_dump -> $dump" 'Gray'
    $r = Run $pgDump @('--no-password', '--format=custom', '--no-owner', '--file', $dump, '--dbname', $script:Db) $null
    if ($r.Code -ne 0 -or -not (Test-Path -LiteralPath $dump) -or (Get-Item -LiteralPath $dump).Length -lt 1024) { throw 'The database backup failed. NOTHING was changed.' }
    $list = Run $pgRestore @('--list', $dump) $null -Quiet
    if ($list.Code -ne 0 -or $list.Output.Length -lt 100) { throw 'The dump could not be read back (pg_restore --list failed). NOTHING was changed.' }
    $script:DumpFile = $dump
    Ok ("dump verified: {0:N1} MB, SHA-256 {1}" -f ((Get-Item -LiteralPath $dump).Length / 1MB), (Get-FileHash -LiteralPath $dump -Algorithm SHA256).Hash)

    Step 'INSTALL the leave-lines fix (ApplyLeaveLines.php) and frontend\scripts\draft-edit-replay.ts'
    $keep = Join-Path $logDir 'replaced-files'
    New-Item -ItemType Directory -Path $keep -Force | Out-Null
    foreach ($f in @('ApplyLeaveLines.php')) {
        $src = Join-Path $RolloutDir "app\$f"
        $dst = Join-Path $cmdDir $f
        $lint = Run $PhpExe @('-l', $src) $null -Quiet
        if ($lint.Code -ne 0) { throw "php -l failed for $f : $($lint.Output)" }
        if (Test-Path -LiteralPath $dst) { Copy-Item -LiteralPath $dst -Destination (Join-Path $keep $f) -Force }
        Copy-Item -LiteralPath $src -Destination $dst -Force
        Ok "installed $f"
    }
    $scriptsDir = Join-Path $FrontendDir 'scripts'
    if (-not (Test-Path -LiteralPath $scriptsDir)) { New-Item -ItemType Directory -Path $scriptsDir -Force | Out-Null }
    Copy-Item -LiteralPath (Join-Path $RolloutDir 'draft-edit-replay.ts') -Destination (Join-Path $scriptsDir 'draft-edit-replay.ts') -Force
    Ok 'installed frontend\scripts\draft-edit-replay.ts'
    $lst = Artisan @('list', '--raw') -Quiet
    if ($lst.Output -notmatch 'payroll:apply-leave-lines') { throw 'artisan does not list payroll:apply-leave-lines after the install.' }
    Ok 'artisan lists payroll:apply-leave-lines'

    # ---------------------------------------------------------------- D1b
    if (Step-Enabled 'D1b') {
        Do-Step @{
            Code = 'D1b'; Title = 'remove the placeholder quarter "Q1- 400" and its orphan assignment'
            Expect = 'dry run lists 1 orphan closed assignment (rent_at_assignment 20,000); live refuses (changes nothing) if the quarter is in use: then stop and ask.'
            DryArgs = @('payroll:remove-orphan-quarter', 'Q1- 400'); ApplyArgs = @('payroll:remove-orphan-quarter', 'Q1- 400', '--apply')
            NothingPattern = "No quarter named 'Q1- 400'"; ApplyOk = "Deleted 'Q1- 400'"
        }
    }
    # ---------------------------------------------------------------- D1c
    if (Step-Enabled 'D1c') {
        Do-Step @{
            Code = 'D1c'; Title = 'quarter rents from quarter_rents.json + rent_at_assignment of open assignments'
            Expect = 'locally: 4 rent_at_assignment changes (073 B1/2 1,000 to 440; 046, 040, 065 1,650 to 1,710), no rent change; result 21 open assignments, total 15,690. Any other line is a difference between live and local: read it.'
            DryArgs = @('payroll:set-quarter-rents'); ApplyArgs = @('payroll:set-quarter-rents', '--apply')
            NothingPattern = 'Changed: 0 quarter rent\(s\), 0 open assignment rent_at_assignment, 0 current'; ApplyOk = '(?m)^\s*Saved\.'
        }
        $q = Artisan @('payroll:set-quarter-rents') -Quiet
        if ($q.Output -notmatch 'Result: 21 open assignments, quarter rent total 15,690\.00, rent_at_assignment total 15,690\.00') { throw "Quarters are not in the expected end state (21 open assignments, rent total 15,690):`n$($q.Output)" }
        Ok 'Quarters: 21 open assignments, rent total 15,690, rent_at_assignment total 15,690'
    }
    # ---------------------------------------------------------------- D4
    if (Step-Enabled 'D4') {
        $sheet = Join-Path $RolloutDir 'DA_Arrears_Entry_Oct2026.xlsx'
        $note = 'DA arrears 60% to 63%, Jul-Sep 2026, from DA_Arrears_Entry_Oct2026.xlsx'
        $common = @('payroll:apply-arrears-sheet', $sheet, "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$note")
        Do-Step @{
            Code = 'D4'; Title = 'DA / TR arrears and CPF Arr from the arrears sheet'
            Expect = '81 employees change; afterwards DA arrears 378,930, TR arrears 29,745, CPF Arr 43,495; Gross +45,975, Total Deductions +63,303, Net -17,328. A SKIP line (a value in the app that differs from the sheet) stops the run.'
            DryArgs = ($common + '--dry-run'); ApplyArgs = $common
            NothingPattern = '(?m)^DRY RUN.*\b0 to change'; ApplyOk = 'Saved \d+ employees; draft is now v'
            CountCheck = @{ Pattern = '(\d+) to change'; Expected = 81 }
            Checkpoint = @{ Gross = 9231251; Net = 6419159 }
        }
    }
    # ---------------------------------------------------------------- D5
    if (Step-Enabled 'D5') {
        $sheet = Join-Path $RolloutDir 'Encashment_Entry_Oct2026.xlsx'
        $note = 'EL encashment FY 2026-27, Ref Adm:Gen:1515 dtd 28.10.2026'
        $common = @('payroll:apply-encashment-sheet', $sheet, "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$note")
        Do-Step @{
            Code = 'D5'; Title = 'EL encashment from the encashment sheet'
            Expect = '55 employees; Encash. total 2,295,106; Gross +2,206,434, Net +2,206,434, deductions unchanged. Every row must say gross and net rose by exactly the encashment change.'
            DryArgs = ($common + '--dry-run'); ApplyArgs = $common
            NothingPattern = '(?m)^DRY RUN.*\b0 to change'; ApplyOk = 'Saved \d+ employees; draft is now v'
            CountCheck = @{ Pattern = '(\d+) to change'; Expected = 55 }
            Checkpoint = @{ Gross = 11437685; Ded = 2812092; Net = 8625593; Cpf = 1030115 }
        }
    }
    # ---------------------------------------------------------------- D6
    if (Step-Enabled 'D6') {
        $edits = Join-Path $RolloutDir 'leave_edits.json'
        $note = 'Leave deduction Ref ADM:Gen:1521 dtd 27.10.2026'
        $common = @('payroll:apply-leave-lines', "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$note", "--edits=$edits")
        Do-Step @{
            Code = 'D6'; Title = 'leave lines (017, 005) and Transport 0 (077)'
            Expect = '3 employees; Gross -25,068, CPF and Total Deductions -2,890, Net -22,178. The line "Row calculation:" must name the frontend folder.'
            DryArgs = $common; ApplyArgs = ($common + '--apply'); OldNewSame = $true; ApplyOk = 'Saved \d+ employees; draft is now v'
            Checkpoint = @{ Gross = 11412617; Ded = 2809202; Net = 8603415; Cpf = 1027225 }
        }
    }
    # ---------------------------------------------------------------- D7
    if (Step-Enabled 'D7') {
        Do-Step @{
            Code = 'D7'; Title = 'CPF re-derived from the paid lines (TR-arrears rule, round up)'
            Expect = '78 employees; CPF and Total Deductions -26,081, Net +26,081, Gross unchanged.'
            DryArgs = @('payroll:repair-draft-cpf', "--year=$Year", "--month=$Month"); ApplyArgs = @('payroll:repair-draft-cpf', "--year=$Year", "--month=$Month", "--user=$AuditUser", '--apply')
            NothingPattern = 'Dry run: 0 row\(s\) would change'; ApplyOk = 'Applied: \d+ row\(s\)'
            CountCheck = @{ Pattern = 'Dry run: (\d+) row\(s\) would change'; Expected = 78 }
            Checkpoint = @{ Ded = 2783121; Net = 8629496; Cpf = 1001144 }
        }
    }
    # ---------------------------------------------------------------- D8
    if (Step-Enabled 'D8') {
        $note = 'Special Allowance 200'
        Do-Step @{
            Code = 'D8'; Title = 'employee 043: Special Allowance 200'
            Expect = '1 employee; Gross +200, Net +200. "200 -> 200" means live already has it (skipped).'
            DryArgs = @('payroll:set-draft-custom-earning', '043', 'special_allowance', '200', "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$note")
            ApplyArgs = @('payroll:set-draft-custom-earning', '043', 'special_allowance', '200', "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$note", '--apply')
            NothingPattern = 'special_allowance 200 -> 200'; ApplyOk = 'Saved; draft is now v'
            Checkpoint = @{ Gross = 11412817; Net = 8629696 }
        }
    }
    # ---------------------------------------------------------------- D9 (two rounds at most: row arrears, then the stale cpf_arrear on 3 rows)
    if (Step-Enabled 'D9') {
        $notes = @('Align row-level grossArrear/netArrear with the paid arrear lines; pay unchanged', 'Align stale governmentMonthly.cpf_arrear with cpfArrear')
        for ($round = 0; $round -lt 2; $round++) {
            Do-Step @{
                Code = 'D9'; Title = ("row-level arrear fields aligned with the paid arrear lines (round {0} of at most 2)" -f ($round + 1))
                Expect = 'round 1: 82 rows, nothing that is paid changes (the command refuses otherwise); round 2: 3 employees (017, 010, 005) with a stale cpf_arrear, or "Nothing to do".'
                DryArgs = @('payroll:repair-row-arrears', '--all', "--year=$Year", "--month=$Month", "--user=$AuditUser")
                ApplyArgs = @('payroll:repair-row-arrears', '--all', "--year=$Year", "--month=$Month", "--user=$AuditUser", "--note=$($notes[$round])", '--apply')
                NothingPattern = 'Nothing to do'; NoRecheck = $true; ApplyOk = 'Saved; draft is now v'
            }
            $again = Artisan @('payroll:repair-row-arrears', '--all', "--year=$Year", "--month=$Month", "--user=$AuditUser") -Quiet
            if ($again.Output -match 'Nothing to do') { Ok 'D9: nothing left to align'; break }
            if ($round -eq 1) { Warn 'D9: row-level fields still differ after two rounds. Read the dry run above.' }
        }
    }

    # ---------------------------------------------------------------- FINAL
    Step 'FINAL CHECK: October 2026 draft'
    $t = Get-Totals
    Show-Totals $t 'final'
    $pa = Artisan @('payroll:draft-employee', '042', "--year=$Year", "--month=$Month")
    $pg = $null; $pn = $null; $sg = $null; $sn = $null
    if ($pa.Output -match 'stored\s*:\s*Gross ([\d,]+) \| Total Deductions ([\d,]+) \| Net ([\d,]+)') { $sg = ToInt $Matches[1]; $sn = ToInt $Matches[3] }
    if ($pa.Output -match 'shown\s*:\s*Gross ([\d,]+) \| Total Deductions ([\d,]+) \| Net ([\d,]+)') { $pg = ToInt $Matches[1]; $pn = ToInt $Matches[3] }
    $checks = @(
        @('Gross (shown)', $t.Gross, 11412817), @('Gross (stored)', $t.SGross, 11412817),
        @('Total Deductions (shown)', $t.Ded, 2783121), @('Total Deductions (stored)', $t.SDed, 2783121),
        @('Net (shown)', $t.Net, 8629696), @('Net (stored)', $t.SNet, 8629696),
        @('CPF', $t.Cpf, 1001144), @('CPF Arr (DA CPF)', $t.CpfArr, 43495), @('Special Allowance', $t.SA, 8600),
        @('Quarter Rent total', $t.QR, 15690), @('Employees with quarter rent', $t.QRN, 21), @('Employees in the draft', $t.Employees, 82),
        @('Pathare (042) gross shown', $pg, 114223), @('Pathare (042) net shown', $pn, 88325),
        @('Pathare (042) gross stored', $sg, 114223), @('Pathare (042) net stored', $sn, 88325)
    )
    $failed = 0
    foreach ($c in $checks) {
        if ($null -ne $c[1] -and [int64]$c[1] -eq [int64]$c[2]) { Ok ("{0}: {1}" -f $c[0], (Fmt ([int64]$c[1]))) }
        else { Bad ("{0}: {1} (expected {2})" -f $c[0], $(if ($null -eq $c[1]) { 'unreadable' } else { Fmt ([int64]$c[1]) }), (Fmt ([int64]$c[2]))); $failed++ }
    }
    $sc = Artisan @('payroll:schema-check') -Quiet
    if ($sc.Code -eq 0) { Ok 'payroll:schema-check passed' } else { Bad 'payroll:schema-check failed'; $failed++ }
    $au = Artisan @('payroll:retired-fields-audit') -Quiet
    if ($au.Code -eq 0) { Ok 'retired-fields audit clean' } else { Bad 'retired-fields audit not clean'; $failed++ }

    Step 'REPORT ONLY: stale arrears in Payroll Master (nothing is changed)'
    [void](Artisan @('payroll:master-arrears-report'))

    Write-Host ''
    if ($failed -gt 0) {
        Bad "$failed final check(s) failed. Applied steps: $($script:Applied -join ', ')."
        Say "The full database dump taken before the rollout: $script:DumpFile" 'Yellow'
        Say 'To go back: stop the "CIRT Payroll API" pool, pg_restore --clean --if-exists --no-owner --dbname <db> <that dump>, start the pool. Ask before doing that.' 'Yellow'
        exit 1
    }
    Say "ROLLOUT COMPLETE. Applied steps: $(if ($script:Applied.Count) { $script:Applied -join ', ' } else { 'none (all were already done)' })." 'Green'
    Say "Backup dump: $script:DumpFile" 'Gray'
    Say 'Next: export the October Monthly Summary from the app and tie its totals to the figures above; then clear the stale Payroll Master arrears listed in the report before November.' 'Gray'
}
catch {
    $msg = $_.Exception.Message
    Write-Host ''
    if ($msg -like 'STOPPED_BY_USER:*') {
        $code = $msg.Substring(16)
        Say "Stopped by you at $code. Applied so far: $(if ($script:Applied.Count) { $script:Applied -join ', ' } else { 'nothing' }). Resume with: .\rollout-oct-2026.ps1 -StartAt <step>" 'Yellow'
        if ($script:DumpFile) { Say "Backup dump: $script:DumpFile" 'Gray' }
        exit 2
    }
    Bad $msg
    Say "Applied so far: $(if ($script:Applied.Count) { $script:Applied -join ', ' } else { 'nothing' })." 'Yellow'
    if ($script:DumpFile) { Say "Backup dump (pre-rollout): $script:DumpFile" 'Yellow' }
    Say 'Each data step runs in one database transaction: a failed step changed nothing. Fix the cause, then re-run with -StartAt <step>.' 'Yellow'
    exit 1
}
finally {
    if ($transcript) { try { Stop-Transcript | Out-Null } catch { } }
}

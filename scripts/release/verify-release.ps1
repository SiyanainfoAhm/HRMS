<#
CIRT Payroll release verification: READ-ONLY. Windows PowerShell 5.1 compatible.

  .\verify-release.ps1 -SiteUrl http://localhost/ [-ApiHealthUrl http://localhost:8000/up] [-Year 2026] [-Month 10]

Checks (exit code 0 = all passed, 1 = something failed):
  1. the site responds (the login page / site URL answers with a success status)
  2. optionally the Laravel health URL answers
  3. php artisan migrate:status has NOTHING pending
  4. php artisan payroll:schema-check (read-only database check) passes
  5. prints the totals of the open draft of the chosen month (default October 2026): stored and as shown, Gross, Total Deductions, Net,
     CPF, CPF Arr, Special Allowance, Quarter Rent  (compare them with the figures you expect; this script does not judge them)
It changes nothing: no files, no database rows, no app pool.
#>
[CmdletBinding()]
param(
    [string]$AppRoot = 'D:\CIRT Payroll',
    [string]$SiteUrl = 'http://localhost/',
    [string]$ApiHealthUrl = '',
    [string]$PhpExe = 'php',
    [int]$Year = 2026,
    [int]$Month = 10,
    [int]$TimeoutSec = 30
)

$ErrorActionPreference = 'Stop'
$Backend = Join-Path $AppRoot 'backend'
$failed = New-Object System.Collections.ArrayList

function Ok([string]$t) { Write-Host "  [ OK ] $t" -ForegroundColor Green }
function Bad([string]$t) { Write-Host "  [FAIL] $t" -ForegroundColor Red }
function Head([string]$t) { Write-Host ''; Write-Host "== $t" -ForegroundColor Cyan }

function Artisan([string[]]$Arguments) {
    $prev = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    $code = -1
    $lines = New-Object System.Collections.ArrayList
    Push-Location -LiteralPath $Backend
    try {
        & $PhpExe artisan @Arguments 2>&1 | ForEach-Object { [void]$lines.Add(("$_" -replace "\x1B\[[0-9;]*m", '')) }
        $code = $LASTEXITCODE
    } catch {
        [void]$lines.Add($_.Exception.Message)
    } finally {
        Pop-Location
        $ErrorActionPreference = $prev
    }
    return @{ Code = $code; Lines = $lines }
}

function Test-Url([string]$Url, [string]$Label) {
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec $TimeoutSec
        if ([int]$r.StatusCode -ge 200 -and [int]$r.StatusCode -lt 400) { Ok "$Label answers $([int]$r.StatusCode) ($Url)"; return $true }
        Bad "$Label answered $([int]$r.StatusCode) ($Url)"
    } catch {
        Bad "$Label did not answer ($Url): $($_.Exception.Message)"
    }
    return $false
}

Head '1. Site'
if (-not (Test-Url $SiteUrl 'site')) { [void]$failed.Add('site') }
if ($ApiHealthUrl) { if (-not (Test-Url $ApiHealthUrl 'API health')) { [void]$failed.Add('api health') } }

Head '2. Migrations'
$st = Artisan @('migrate:status')
if ($st.Code -ne 0) { Bad "migrate:status failed (exit $($st.Code))"; $st.Lines | ForEach-Object { Write-Host "    $_" }; [void]$failed.Add('migrate:status') }
else {
    $pending = @($st.Lines | Where-Object { $_ -match '\bPending\b' })
    $ran = @($st.Lines | Where-Object { $_ -match '\bRan\b' })
    if ($pending.Count -eq 0) { Ok "nothing pending ($($ran.Count) migrations ran)" }
    else { Bad "$($pending.Count) migration(s) pending:"; $pending | ForEach-Object { Write-Host "    $_" }; [void]$failed.Add('pending migrations') }
}

Head '3. Database schema check (read-only)'
$sc = Artisan @('payroll:schema-check')
$sc.Lines | ForEach-Object { Write-Host "    $_" }
if ($sc.Code -eq 0) { Ok 'payroll:schema-check passed' } else { Bad "payroll:schema-check failed (exit $($sc.Code))"; [void]$failed.Add('schema-check') }

Head ("4. Open draft totals {0}-{1:00} (read-only)" -f $Year, $Month)
$dt = Artisan @('payroll:draft-totals', "--year=$Year", "--month=$Month")
$dt.Lines | ForEach-Object { Write-Host "    $_" }
if ($dt.Code -ne 0) { Bad "payroll:draft-totals failed (exit $($dt.Code))"; [void]$failed.Add('draft-totals') }

Write-Host ''
if ($failed.Count -eq 0) { Write-Host 'VERIFY: all checks passed.' -ForegroundColor Green; exit 0 }
Write-Host ("VERIFY: FAILED: " + ($failed -join ', ')) -ForegroundColor Red
exit 1

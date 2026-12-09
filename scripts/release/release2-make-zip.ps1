<#
Builds the Release 2 zip on THIS PC (retirement benefits on deactivation, employee-code login, login ends after the
last working day, Settings past-period DA, hand-entered transport kept on DA revision, transport arrears).
Only the uncommitted working-tree changes of fix/cirt-pune-issues; committed fixes (e.g. paybill) are not in it.
  powershell -ExecutionPolicy Bypass -File scripts\release\release2-make-zip.ps1

The zip is self-contained: copy it to the server, extract it, run deploy.ps1 inside it.
Layout inside the zip matches the server (D:\CIRT Payroll): backend\... and frontend\src\...
MANIFEST.txt per file: SHA-256 of the new file, the accepted line-ending-free hashes of the version expected on the
server now (git a656bbd = Release 1 as deployed, or HEAD) or NEW, and the path. The server script checks both.
#>
param(
    [string]$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path,
    [string]$OutZip = (Join-Path ([Environment]::GetFolderPath('Desktop')) 'CIRT-RELEASE2-2026-12.zip'),
    [string[]]$BaseCommits = @('a656bbd', 'HEAD')
)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression.FileSystem

$files = @(
    # backend
    'backend\app\Http\Controllers\Api\V1\CompanyController.php',
    'backend\app\Http\Controllers\Api\V1\PayrollController.php',
    'backend\app\Http\Controllers\Api\V1\PayrollMasterController.php',
    'backend\app\Http\Controllers\Api\V1\PostPayrollDownloadController.php',
    'backend\app\Http\Middleware\ValidateHrmsSession.php',
    'backend\app\Http\Requests\Auth\LoginRequest.php',
    'backend\app\Models\HrmsPayrollMaster.php',
    'backend\app\Services\AuthService.php',
    'backend\app\Services\PayrollArrearService.php',
    'backend\app\Services\PayrollMasterService.php',
    'backend\app\Services\RetirementBenefitService.php',
    'backend\app\Support\SchemaVersion.php',
    'backend\database\migrations\2026_12_08_100000_create_retirement_benefits.php',
    'backend\routes\api.php',
    # frontend
    'src\app\(app)\settings\role-settings.tsx',
    'src\app\api\auth\login\route.ts',
    'src\app\api\payroll\master\[id]\retirement-benefits\route.ts',
    'src\app\auth\login\page.tsx',
    'src\components\payroll\DeactivateEmployeeDialog.tsx',
    'src\components\payroll\PayrollMasterScreen.tsx',
    'src\lib\loginValidators.ts',
    'src\lib\postPayrollDownload.ts',
    'src\lib\resolveRunPayrollRow.ts',
    'src\lib\retirementBenefit.ts'
    # *.test.ts are not shipped: the server has no frontend test files
)

$latin1 = [Text.Encoding]::GetEncoding(28591)
function Get-NormHash([byte[]]$bytes) {
    # Hash without CR so CRLF/LF checkouts compare equal.
    $text = $latin1.GetString($bytes).Replace("`r", '')
    $sha = [Security.Cryptography.SHA256]::Create()
    return ([BitConverter]::ToString($sha.ComputeHash($latin1.GetBytes($text)))).Replace('-', '')
}
function Get-GitBlob([string]$spec) {
    $psi = New-Object Diagnostics.ProcessStartInfo 'git'
    $psi.Arguments = "-C `"$Repo`" cat-file blob `"$spec`""
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $p = [Diagnostics.Process]::Start($psi)
    $ms = New-Object IO.MemoryStream
    $p.StandardOutput.BaseStream.CopyTo($ms)
    $null = $p.StandardError.ReadToEnd()
    $p.WaitForExit()
    if ($p.ExitCode -ne 0) { return $null }
    return , $ms.ToArray()
}

$stage = Join-Path $env:TEMP ('cirt-release2-' + (Get-Date -Format 'yyyyMMddHHmmss'))
[IO.Directory]::CreateDirectory($stage) | Out-Null
$manifest = @()
foreach ($f in $files) {
    $src = Join-Path $Repo $f
    if (-not (Test-Path -LiteralPath $src)) { throw "Missing file: $src" }
    $target = if ($f.StartsWith('backend\')) { $f } else { 'frontend\' + $f }
    $dest = Join-Path $stage $target
    [IO.Directory]::CreateDirectory((Split-Path -Parent $dest)) | Out-Null
    [IO.File]::Copy($src, $dest, $true)
    $hash = (Get-FileHash -LiteralPath $dest -Algorithm SHA256).Hash

    $gitPath = $f.Replace('\', '/')
    $bases = @()
    foreach ($c in $BaseCommits) {
        $blob = Get-GitBlob "${c}:$gitPath"
        if ($null -ne $blob) { $bases += (Get-NormHash $blob) }
    }
    $base = if ($bases.Count -eq 0) { 'NEW' } else { ($bases | Select-Object -Unique) -join ',' }
    $manifest += "$hash`t$base`t$target"
}
$manifest | Set-Content -Path (Join-Path $stage 'MANIFEST.txt') -Encoding ASCII
Copy-Item -LiteralPath (Join-Path $Repo 'scripts\release\release2-deploy.ps1') -Destination (Join-Path $stage 'deploy.ps1')

if (Test-Path -LiteralPath $OutZip) { Remove-Item -LiteralPath $OutZip -Force }
[IO.Compression.ZipFile]::CreateFromDirectory($stage, $OutZip)
Remove-Item -LiteralPath $stage -Recurse -Force
$zipHash = (Get-FileHash -LiteralPath $OutZip -Algorithm SHA256).Hash
Write-Host "Zip:     $OutZip"
Write-Host "Files:   $($files.Count) + deploy.ps1 + MANIFEST.txt"
Write-Host "New:     $(($manifest | Where-Object { $_ -match "`tNEW`t" }).Count)"
Write-Host "SHA-256: $zipHash   (check this on the server before deploying)"

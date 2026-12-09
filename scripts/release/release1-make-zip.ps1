<#
Builds the Release 1 zip (Run Payroll drafts follow the current Payroll Master) on THIS PC.
  powershell -ExecutionPolicy Bypass -File scripts\release\release1-make-zip.ps1
Layout inside the zip matches the server (D:\CIRT Payroll): backend\... and frontend\src\...
MANIFEST.txt holds the SHA-256 of every file; the server script checks it before copying anything.
#>
param(
    [string]$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path,
    [string]$OutZip = (Join-Path ([Environment]::GetFolderPath('Desktop')) 'CIRT-RELEASE1-2026-12.zip')
)
$ErrorActionPreference = 'Stop'

$files = @(
    'backend\app\Console\Commands\DeletePayrollMonth.php',
    'backend\app\Http\Controllers\Api\V1\PayrollBankLetterController.php',
    'backend\app\Http\Controllers\Api\V1\PayrollController.php',
    'backend\app\Http\Controllers\Api\V1\PayrollDraftController.php',
    'backend\app\Models\HrmsPayrollDraftEmployee.php',
    'backend\app\Services\PayrollDraftService.php',
    'backend\app\Services\PayrollFinalisedSnapshotService.php',
    'backend\app\Support\SchemaVersion.php',
    'backend\database\migrations\2026_12_01_100000_draft_master_sync_release1.php',
    'src\app\(app)\payroll\page.tsx',
    'src\components\payroll\DraftMasterChangeBanner.tsx',
    'src\components\payroll\GovernmentRunPreviewTable.tsx',
    'src\components\payroll\payrollRunPreviewShared.tsx',
    'src\lib\govRunPayrollCompute.ts',
    'src\lib\payrollDraftConflict.ts',
    'src\lib\payrollDraftMasterSync.ts',
    'src\lib\resolveRunPayrollRow.ts',
    'src\lib\runPayrollSheetEdit.ts'
)

$stage = Join-Path $env:TEMP ('cirt-release1-' + (Get-Date -Format 'yyyyMMddHHmmss'))
New-Item -ItemType Directory -Path $stage | Out-Null
$manifest = @()
foreach ($f in $files) {
    $src = Join-Path $Repo $f
    if (-not (Test-Path -LiteralPath $src)) { throw "Missing file: $src" }
    $target = if ($f.StartsWith('backend\')) { $f } else { 'frontend\' + $f }
    $dest = Join-Path $stage $target
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $dest) | Out-Null
    Copy-Item -LiteralPath $src -Destination $dest
    $hash = (Get-FileHash -LiteralPath $dest -Algorithm SHA256).Hash
    $manifest += "$hash  $target"
}
$manifest | Set-Content -Path (Join-Path $stage 'MANIFEST.txt') -Encoding ASCII

if (Test-Path -LiteralPath $OutZip) { Remove-Item -LiteralPath $OutZip -Force }
Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $OutZip
Remove-Item -LiteralPath $stage -Recurse -Force
$zipHash = (Get-FileHash -LiteralPath $OutZip -Algorithm SHA256).Hash
Write-Host "Zip:     $OutZip"
Write-Host "Files:   $($files.Count)"
Write-Host "SHA-256: $zipHash   (check this on the server before deploying)"

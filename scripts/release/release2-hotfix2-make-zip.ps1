<#
Builds CIRT-RELEASE2-HOTFIX2.zip on the Desktop: the hotfix files in server layout (backend\..., frontend\src\...),
MANIFEST.txt (new hash, accepted live hash = the committed Release 2 version, path) and hotfix.ps1.
  powershell -ExecutionPolicy Bypass -File scripts\release\release2-hotfix2-make-zip.ps1
#>
param(
    [string]$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path,
    [string]$BaseRef = 'HEAD',   # the version that is live on the server (Release 2 + hotfix 1)
    [string]$OutZip = (Join-Path ([Environment]::GetFolderPath('Desktop')) 'CIRT-RELEASE2-HOTFIX2.zip')
)
$ErrorActionPreference = 'Stop'
$Files = @(
    'backend/app/Services/ElectricityTariffService.php'
    'backend/app/Services/RetirementBenefitService.php'
    'backend/app/Http/Controllers/Api/V1/PostPayrollDownloadController.php'
    'src/lib/electricityTariffCalculation.ts'
    'src/lib/postPayrollDownload.ts'
    'src/lib/apiProxyBinary.ts'
    'src/components/payroll/DeactivateEmployeeDialog.tsx'
)
$latin1 = [Text.Encoding]::GetEncoding(28591)
function Get-NormHashOfBytes([byte[]]$bytes) {
    $text = $latin1.GetString($bytes).Replace("`r", '')
    $sha = [Security.Cryptography.SHA256]::Create()
    ([BitConverter]::ToString($sha.ComputeHash($latin1.GetBytes($text)))).Replace('-', '')
}

$stage = Join-Path ([IO.Path]::GetTempPath()) ('cirt-hotfix2-' + [Guid]::NewGuid().ToString('N'))
[IO.Directory]::CreateDirectory($stage) | Out-Null
try {
    $manifest = @()
    foreach ($f in $Files) {
        $target = if ($f.StartsWith('backend/')) { $f.Replace('/', '\') } else { 'frontend\' + $f.Replace('/', '\') }
        $to = Join-Path $stage $target
        [IO.Directory]::CreateDirectory((Split-Path -Parent $to)) | Out-Null
        [IO.File]::Copy((Join-Path $Repo $f), $to, $true)
        $new = (Get-FileHash -LiteralPath $to -Algorithm SHA256).Hash

        # The live (base) version straight from git, byte for byte.
        $tmp = [IO.Path]::GetTempFileName()
        & cmd /c "git -C `"$Repo`" show ${BaseRef}:$f > `"$tmp`""
        if ($LASTEXITCODE -ne 0) { throw "git show ${BaseRef}:$f failed" }
        $before = Get-NormHashOfBytes ([IO.File]::ReadAllBytes($tmp))
        Remove-Item -LiteralPath $tmp -Force
        if ($before -eq (Get-NormHashOfBytes ([IO.File]::ReadAllBytes($to)))) { throw "$f is unchanged from $BaseRef - nothing to ship" }

        $manifest += "$new`tnorm:$before`t$target"
        "{0}  {1}" -f $new, $target
    }
    [IO.File]::WriteAllLines((Join-Path $stage 'MANIFEST.txt'), $manifest)
    [IO.File]::Copy((Join-Path $PSScriptRoot 'release2-hotfix2.ps1'), (Join-Path $stage 'hotfix.ps1'), $true)
    if (Test-Path -LiteralPath $OutZip) { Remove-Item -LiteralPath $OutZip -Force }
    Compress-Archive -Path (Join-Path $stage '*') -DestinationPath $OutZip
    "ZIP $OutZip  SHA256 $((Get-FileHash -LiteralPath $OutZip -Algorithm SHA256).Hash)"
} finally { Remove-Item -LiteralPath $stage -Recurse -Force }

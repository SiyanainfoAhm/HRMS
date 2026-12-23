<#
Builds CIRT-RELEASE2-HOTFIX3.zip on the Desktop: the hotfix files in server layout (backend\..., frontend\src\...),
MANIFEST.txt (new hash, accepted live hash = the committed version, path) and hotfix.ps1.
A file that does not exist in $BaseRef is a NEW file: its manifest entry says "new" (the live server must not have it).
  powershell -ExecutionPolicy Bypass -File scripts\release\release2-hotfix3-make-zip.ps1
#>
param(
    [string]$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path,
    [string]$BaseRef = 'HEAD',   # the version that is live on the server (Release 2 + hotfix 1 + hotfix 2)
    [string]$OutZip = (Join-Path ([Environment]::GetFolderPath('Desktop')) 'CIRT-RELEASE2-HOTFIX3.zip')
)
$ErrorActionPreference = 'Stop'
$Files = @(
    'backend/app/Http/Controllers/Api/V1/PayrollMasterController.php'
    'backend/app/Services/RetirementBenefitService.php'
    'backend/routes/api.php'
    'src/app/(app)/payroll/page.tsx'
    'src/components/payroll/PayrollMasterScreen.tsx'
    'src/components/payroll/PayrollPreviewToolbar.tsx'
    'src/components/settings/PayrollConfigurationSettings.tsx'
    'src/lib/postPayrollDownload.ts'
    'src/lib/downloadsMenuModel.ts'
    'src/components/payroll/PostPayrollReportsMenu.tsx'
    'src/app/api/payroll/master/[id]/retirement-benefits/download/route.ts'
    'src/hooks/useRefocusSearch.ts'
)
$latin1 = [Text.Encoding]::GetEncoding(28591)
function Get-NormHashOfBytes([byte[]]$bytes) {
    $text = $latin1.GetString($bytes).Replace("`r", '')
    $sha = [Security.Cryptography.SHA256]::Create()
    ([BitConverter]::ToString($sha.ComputeHash($latin1.GetBytes($text)))).Replace('-', '')
}

$stage = Join-Path ([IO.Path]::GetTempPath()) ('cirt-hotfix3-' + [Guid]::NewGuid().ToString('N'))
[IO.Directory]::CreateDirectory($stage) | Out-Null
try {
    $manifest = @()
    foreach ($f in $Files) {
        $target = if ($f.StartsWith('backend/')) { $f.Replace('/', '\') } else { 'frontend\' + $f.Replace('/', '\') }
        $to = Join-Path $stage $target
        [IO.Directory]::CreateDirectory((Split-Path -Parent $to)) | Out-Null
        [IO.File]::Copy((Join-Path $Repo $f), $to, $true)
        $new = (Get-FileHash -LiteralPath $to -Algorithm SHA256).Hash

        # Is the file in the live (base) version at all?
        & cmd /c "git -C `"$Repo`" cat-file -e `"${BaseRef}:$f`" 2>nul"
        if ($LASTEXITCODE -ne 0) {
            $manifest += "$new`tnew`t$target"
            "{0}  {1}  (new file)" -f $new, $target
            continue
        }
        # The live (base) version straight from git, byte for byte.
        $tmp = [IO.Path]::GetTempFileName()
        & cmd /c "git -C `"$Repo`" show `"${BaseRef}:$f`" > `"$tmp`""
        if ($LASTEXITCODE -ne 0) { throw "git show ${BaseRef}:$f failed" }
        $before = Get-NormHashOfBytes ([IO.File]::ReadAllBytes($tmp))
        Remove-Item -LiteralPath $tmp -Force
        if ($before -eq (Get-NormHashOfBytes ([IO.File]::ReadAllBytes($to)))) { throw "$f is unchanged from $BaseRef - nothing to ship" }

        $manifest += "$new`tnorm:$before`t$target"
        "{0}  {1}" -f $new, $target
    }
    [IO.File]::WriteAllLines((Join-Path $stage 'MANIFEST.txt'), $manifest)
    [IO.File]::Copy((Join-Path $PSScriptRoot 'release2-hotfix3.ps1'), (Join-Path $stage 'hotfix.ps1'), $true)
    if (Test-Path -LiteralPath $OutZip) { Remove-Item -LiteralPath $OutZip -Force }
    # Compress-Archive treats [ ] in paths as wildcards (the [id] folder): zip with .NET instead.
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::CreateFromDirectory($stage, $OutZip)
    "ZIP $OutZip  SHA256 $((Get-FileHash -LiteralPath $OutZip -Algorithm SHA256).Hash)"
} finally { Remove-Item -LiteralPath $stage -Recurse -Force }

<#
Builds CIRT-HANDOVER-<yyyy-MM>.zip on the Desktop:
  HANDOVER-GUIDE.md                 scripts\release\handover\HANDOVER-GUIDE.md
  CIRT-Payroll-Server-Guide.pdf     the same page printed (regenerate with Edge after changing server-map.html)
  SERVER-MAP.html                   scripts\release\handover\server-map.html (visual: what is where, what each script does)
  scripts\cirt-backup.ps1, cirt-full-backup.ps1, cirt-restore.ps1, cirt-new-env.ps1
  settings-templates\               backend.env.TEMPLATE.txt, frontend.env.local.TEMPLATE.txt (fill-in settings for a new server)
  source\                           the working tree (tracked + new, not ignored files): no .env, no vendor / node_modules,
                                    no tmp\, only the architecture documents from docs\
  SHA256SUMS.txt                    checksums of the guide and the scripts
  powershell -ExecutionPolicy Bypass -File scripts\release\make-handover-zip.ps1
#>
param(
    [string]$Repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path,
    [string]$OutZip = (Join-Path ([Environment]::GetFolderPath('Desktop')) ('CIRT-HANDOVER-' + (Get-Date -Format 'yyyy-MM') + '.zip'))
)
$ErrorActionPreference = 'Stop'
$keepDocs = @('docs/CIRT_PAYROLL_ARCHITECTURE.md', 'docs/CIRT_PAYROLL_DATABASE_ARCHITECTURE.md', 'docs/CIRT_PAYROLL_TECHNICAL_ARCHITECTURE.md')

$stage = Join-Path ([IO.Path]::GetTempPath()) ('cirt-handover-' + [Guid]::NewGuid().ToString('N'))
[IO.Directory]::CreateDirectory($stage) | Out-Null
try {
    # Guide + scripts
    [IO.Directory]::CreateDirectory((Join-Path $stage 'scripts')) | Out-Null
    [IO.File]::Copy((Join-Path $PSScriptRoot 'handover\HANDOVER-GUIDE.md'), (Join-Path $stage 'HANDOVER-GUIDE.md'))
    [IO.File]::Copy((Join-Path $PSScriptRoot 'handover\server-map.html'), (Join-Path $stage 'SERVER-MAP.html'))
    [IO.File]::Copy((Join-Path $PSScriptRoot 'handover\CIRT-Payroll-Server-Guide.pdf'), (Join-Path $stage 'CIRT-Payroll-Server-Guide.pdf'))
    foreach ($s in @('cirt-backup.ps1', 'cirt-full-backup.ps1', 'cirt-restore.ps1', 'cirt-new-env.ps1')) {
        [IO.File]::Copy((Join-Path $PSScriptRoot $s), (Join-Path $stage "scripts\$s"))
    }
    [IO.Directory]::CreateDirectory((Join-Path $stage 'settings-templates')) | Out-Null
    foreach ($t in @('backend.env.TEMPLATE.txt', 'frontend.env.local.TEMPLATE.txt')) {
        [IO.File]::Copy((Join-Path $PSScriptRoot "handover\settings-templates\$t"), (Join-Path $stage "settings-templates\$t"))
    }
    $sums = @('CIRT-Payroll-Server-Guide.pdf', 'HANDOVER-GUIDE.md', 'SERVER-MAP.html', 'scripts\cirt-backup.ps1', 'scripts\cirt-full-backup.ps1', 'scripts\cirt-restore.ps1', 'scripts\cirt-new-env.ps1', 'settings-templates\backend.env.TEMPLATE.txt', 'settings-templates\frontend.env.local.TEMPLATE.txt') | ForEach-Object {
        '{0}  {1}' -f (Get-FileHash -LiteralPath (Join-Path $stage $_) -Algorithm SHA256).Hash, $_
    }
    [IO.File]::WriteAllLines((Join-Path $stage 'SHA256SUMS.txt'), $sums)

    # Source code
    $list = & cmd /c "git -C `"$Repo`" ls-files --cached --others --exclude-standard 2>nul"
    if ($LASTEXITCODE -ne 0) { throw 'git ls-files failed' }
    $n = 0
    foreach ($f in $list) {
        if (-not $f) { continue }
        if ($f -match '^(tmp|node_modules|backend/vendor|outputs|backups|data)/' -or $f -eq 'tsconfig.tsbuildinfo') { continue }
        if ($f -match '(^|/)\.env($|\.)' -and $f -notmatch '\.example$') { continue }
        if ($f -match '\.(xlsx|xls|csv|dump|sql\.gz|zip)$') { continue }
        if ($f.StartsWith('docs/') -and $keepDocs -notcontains $f) { continue }
        $from = Join-Path $Repo $f
        if (-not (Test-Path -LiteralPath $from -PathType Leaf)) { continue }   # deleted in the working tree
        $to = Join-Path $stage ('source\' + $f.Replace('/', '\'))
        [IO.Directory]::CreateDirectory((Split-Path -Parent $to)) | Out-Null
        [IO.File]::Copy($from, $to, $true)
        $n++
    }
    "source: $n files"

    if (Test-Path -LiteralPath $OutZip) { Remove-Item -LiteralPath $OutZip -Force }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    [IO.Compression.ZipFile]::CreateFromDirectory($stage, $OutZip)
    "ZIP $OutZip  ($([math]::Round((Get-Item -LiteralPath $OutZip).Length / 1MB, 1)) MB)  SHA256 $((Get-FileHash -LiteralPath $OutZip -Algorithm SHA256).Hash)"
} finally { Remove-Item -LiteralPath $stage -Recurse -Force }

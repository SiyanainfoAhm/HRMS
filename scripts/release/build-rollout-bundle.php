<?php
/**
 * Builds the October 2026 data-rollout bundle: a folder (and a zip of it) with rollout-oct-2026.ps1, the three data files, the
 * node replay script, the three command files, and ROLLOUT-FILES.sha256 (SHA-256 of every file except the script itself).
 *
 *   php scripts/release/build-rollout-bundle.php [<output parent dir>]      (default: the Desktop)
 *
 * The two xlsx sheets are in the repo root and leave_edits.json in backups/live-rollout/ (both git-ignored: real employee data).
 * Bytes are copied exactly as they are in the working tree.
 */
$repo = realpath(__DIR__.'/../..');
$parent = $argv[1] ?? (getenv('USERPROFILE').'/Desktop');
$name = 'CIRT-ROLLOUT-OCT2026';
$out = rtrim(str_replace('\\', '/', $parent), '/').'/'.$name;

$files = [
    'rollout-oct-2026.ps1' => 'scripts/release/rollout-oct-2026.ps1',
    'DA_Arrears_Entry_Oct2026.xlsx' => 'DA_Arrears_Entry_Oct2026.xlsx',
    'Encashment_Entry_Oct2026.xlsx' => 'Encashment_Entry_Oct2026.xlsx',
    'leave_edits.json' => 'backups/live-rollout/leave_edits.json',
    'draft-edit-replay.ts' => 'scripts/draft-edit-replay.ts',
    'app/ApplyLeaveLines.php' => 'backend/app/Console/Commands/ApplyLeaveLines.php',
    'app/DraftEmployeeView.php' => 'backend/app/Console/Commands/DraftEmployeeView.php',
    'app/MasterArrearsReport.php' => 'backend/app/Console/Commands/MasterArrearsReport.php',
];
if (is_dir($out)) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); } rmdir($out); }
mkdir($out.'/app', 0777, true);
$lines = [];
foreach ($files as $dest => $src) {
    $p = $repo.'/'.$src;
    if (! is_file($p)) { fwrite(STDERR, "missing $src\n"); exit(1); }
    copy($p, $out.'/'.$dest);
    if ($dest !== 'rollout-oct-2026.ps1') $lines[] = strtoupper(hash_file('sha256', $p)).'  '.$dest;
}
file_put_contents($out.'/ROLLOUT-FILES.sha256', implode("\r\n", $lines)."\r\n");

$zipPath = $out.'.zip';
@unlink($zipPath);
$zip = new ZipArchive;
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
foreach (array_merge(array_keys($files), ['ROLLOUT-FILES.sha256']) as $dest) $zip->addFile($out.'/'.$dest, $name.'/'.$dest);
$zip->close();
echo "folder $out\nzip $zipPath (".number_format(filesize($zipPath) / 1024, 0)." KB)\nzip SHA-256 ".strtoupper(hash_file('sha256', $zipPath))."\n";
foreach ($lines as $l) echo "  $l\n";
echo '  '.strtoupper(hash_file('sha256', $out.'/rollout-oct-2026.ps1'))."  rollout-oct-2026.ps1\n";

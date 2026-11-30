<?php

namespace App\Console\Concerns;

/**
 * A full pg_dump (custom format) of the current database, verified with pg_restore --list, for one-off data fixes that
 * must take their own backup before writing. The password goes in the environment, never on the command line.
 * The command using it declares --backup-dir and --pg-dump options.
 */
trait TakesVerifiedPgDump
{
    /** @return array{path: string, hash: string}|null null when the backup failed (the caller must then change nothing) */
    protected function takeVerifiedPgDump(string $label, string $defaultDir): ?array
    {
        $c = config('database.connections.'.config('database.default'));
        $dir = (string) ($this->option('backup-dir') ?: $defaultDir);
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true)) {
            $this->error("Cannot create {$dir}. Nothing was changed.");

            return null;
        }
        $pgDump = (string) $this->option('pg-dump');
        if ($pgDump === '') {
            $cands = array_merge(
                array_filter(array_map('trim', explode("\n", (string) @shell_exec('where pg_dump.exe 2>NUL')))),
                glob('C:\\Program Files\\PostgreSQL\\*\\bin\\pg_dump.exe') ?: [],
                glob('C:\\Program Files (x86)\\PostgreSQL\\*\\bin\\pg_dump.exe') ?: [],
            );
            rsort($cands);
            $pgDump = $cands[0] ?? '';
        }
        if ($pgDump === '' || ! is_file($pgDump)) {
            $this->error('pg_dump.exe not found: pass --pg-dump=<path>. Nothing was changed.');

            return null;
        }
        $pgRestore = dirname($pgDump).DIRECTORY_SEPARATOR.'pg_restore.exe';
        $dump = $dir.DIRECTORY_SEPARATOR.$c['database'].'-before-'.$label.'-'.date('Ymd-His').'.dump';
        $env = array_merge(getenv(), ['PGHOST' => (string) $c['host'], 'PGPORT' => (string) $c['port'], 'PGUSER' => (string) $c['username'], 'PGPASSWORD' => (string) $c['password']]);
        $run = function (array $cmd) use ($env): array {
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

            return [proc_close($p), $out];
        };
        $this->line("Backup: pg_dump -> {$dump}");
        [$code, $out] = $run([$pgDump, '--no-password', '--format=custom', '--no-owner', '--file', $dump, '--dbname', (string) $c['database']]);
        if ($code !== 0 || ! is_file($dump) || filesize($dump) < 1024) {
            $this->error('The backup failed (nothing was changed): '.trim($out));

            return null;
        }
        [$code, $out] = $run([$pgRestore, '--list', $dump]);
        if ($code !== 0 || strlen($out) < 100) {
            $this->error('The dump could not be read back with pg_restore --list (nothing was changed).');

            return null;
        }
        $hash = strtoupper(hash_file('sha256', $dump));
        $this->line(sprintf('Backup verified: %.1f MB, SHA-256 %s', filesize($dump) / 1048576, $hash));

        return ['path' => $dump, 'hash' => $hash];
    }
}

<?php

namespace App\Console\Commands;

use App\Models\HrmsUser;
use App\Services\PayrollDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sets assigned_from (the effective date payroll uses) of every OPEN quarter assignment, from a CSV or one default date.
 * created_at is never touched (updated_at is). Closed assignments are never touched.
 *
 * CSV (--csv=file): columns employee code, quarter, effective_from (YYYY-MM-DD or DD/MM/YYYY); a header row is optional.
 * Without --csv every open assignment gets --default (2026-04-01). With --csv every open assignment must have exactly one CSV row
 * (matched by employee code AND quarter name) and every CSV row must match an open assignment, otherwise nothing changes.
 *
 * Refuses (changes nothing) unless the number of open assignments equals --expect-count (21), and for each assignment the new date
 * does not overlap another assignment of the same employee, nor another employee's assignment of the same quarter.
 * Dry run shows old -> new per employee. --apply asks you to type APPLY, takes a verified pg_dump, writes in one transaction
 * (assignment row, and the quarter row's own assigned_from when it belongs to that employee), one activity-log entry per change.
 * Also prints the October draft's shown totals before / after (informational; payroll reads these dates).
 *
 * payroll:assignments-fingerprint prints the same list + a SHA-256 so two databases can be compared.
 */
class SetAssignmentDates extends Command
{
    protected $signature = 'payroll:set-assignment-dates
        {--csv= : CSV with employee code, quarter, effective_from}
        {--default=2026-04-01 : Date for every open assignment when no CSV is given}
        {--expect-count=21 : Refuse unless this many open assignments exist}
        {--user= : Email or id of the audit user (required)}
        {--backup-dir= : Where the pre-change dump goes (default storage/app/assignment-backups)}
        {--pg-dump= : Path to pg_dump.exe}
        {--apply : Write (default is a dry run)}';

    protected $description = 'Set assigned_from of all open quarter assignments from a CSV or one default date (dry run; typed confirmation; own backup)';

    public function handle(PayrollDraftService $drafts): int
    {
        $apply = (bool) $this->option('apply');
        $rows = DB::table('cirt_quarter_assignments as a')->join('cirt_quarters as q', 'q.id', '=', 'a.quarter_id')->leftJoin('cirt_users as u', 'u.id', '=', 'a.employee_id')
            ->whereNull('a.assigned_to')->orderBy('u.employee_code')
            ->get(['a.id', 'a.company_id', 'a.quarter_id', 'a.employee_id', 'a.assigned_from', 'a.rent_at_assignment', 'q.quarter_name', 'u.employee_code', 'u.name']);
        $expect = (int) $this->option('expect-count');
        if ($rows->count() !== $expect) {
            return $this->refuse("Found {$rows->count()} open assignments, expected {$expect}. Nothing changed.");
        }
        $u = (string) $this->option('user');
        $companyId = (string) $rows->first()->company_id;
        $user = $u === '' ? null : HrmsUser::query()->where('company_id', $companyId)->where(str_contains($u, '@') ? 'email' : 'id', $u)->first();
        if (! $user) {
            return $this->refuse('--user (email or id) is required.');
        }

        // ---- the target date of each assignment
        $target = [];
        $problems = [];
        $csv = (string) $this->option('csv');
        if ($csv === '') {
            $d = $this->normalizeDate((string) $this->option('default'));
            if ($d === null) {
                return $this->refuse('--default must be YYYY-MM-DD.');
            }
            foreach ($rows as $r) {
                $target[$r->id] = $d;
            }
            $this->line("No CSV: every open assignment gets {$d}.");
        } else {
            if (! is_file($csv)) {
                return $this->refuse("Cannot read {$csv}.");
            }
            $byKey = [];
            foreach ($rows as $r) {
                $byKey[trim((string) $r->employee_code).'|'.mb_strtolower(trim((string) $r->quarter_name))] = $r;
            }
            $seen = [];
            foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($csv)) as $i => $line) {
                if (trim($line) === '') {
                    continue;
                }
                $c = array_map(fn ($x) => trim($x, " \t\"\xEF\xBB\xBF"), str_getcsv($line, strpos($line, ';') !== false && strpos($line, ',') === false ? ';' : ','));
                if (count($c) < 3) {
                    $problems[] = 'CSV line '.($i + 1).': expected 3 columns';
                    continue;
                }
                if ($i === 0 && $this->normalizeDate($c[2]) === null) {
                    continue; // header
                }
                $date = $this->normalizeDate($c[2]);
                if ($date === null) {
                    $problems[] = 'CSV line '.($i + 1).": bad date '{$c[2]}'";
                    continue;
                }
                $key = $c[0].'|'.mb_strtolower($c[1]);
                if (! isset($byKey[$key]) && ctype_digit($c[0]) && isset($byKey[str_pad($c[0], 3, '0', STR_PAD_LEFT).'|'.mb_strtolower($c[1])])) {
                    $key = str_pad($c[0], 3, '0', STR_PAD_LEFT).'|'.mb_strtolower($c[1]); // Excel dropped the leading zeros
                    $this->warn("CSV line ".($i + 1).": code '{$c[0]}' read as '".str_pad($c[0], 3, '0', STR_PAD_LEFT)."'");
                }
                if (! isset($byKey[$key])) {
                    $problems[] = 'CSV line '.($i + 1).": no open assignment of employee {$c[0]} in quarter {$c[1]}";
                    continue;
                }
                if (isset($seen[$key])) {
                    $problems[] = 'CSV line '.($i + 1).": employee {$c[0]} / {$c[1]} appears twice";
                    continue;
                }
                $seen[$key] = true;
                $target[$byKey[$key]->id] = $date;
            }
            foreach ($rows as $r) {
                if (! isset($target[$r->id])) {
                    $problems[] = "open assignment {$r->employee_code} / {$r->quarter_name} has no CSV row";
                }
            }
        }

        // ---- overlaps
        foreach ($rows as $r) {
            $new = $target[$r->id] ?? null;
            if ($new === null) {
                continue;
            }
            $others = DB::table('cirt_quarter_assignments as a')->join('cirt_quarters as q', 'q.id', '=', 'a.quarter_id')->where('a.employee_id', $r->employee_id)->where('a.id', '!=', $r->id)
                ->get(['q.quarter_name', 'a.assigned_from', 'a.assigned_to']);
            foreach ($others as $o) {
                if ($o->assigned_to === null || substr((string) $o->assigned_to, 0, 10) >= $new) {
                    $problems[] = "{$r->employee_code}: new date {$new} overlaps another assignment ({$o->quarter_name} {$o->assigned_from} -> ".($o->assigned_to ?? 'open').')';
                }
            }
            $old = substr((string) $r->assigned_from, 0, 10);
            if ($new < $old) {
                $clash = DB::table('cirt_quarter_assignments')->where('quarter_id', $r->quarter_id)->where('employee_id', '!=', $r->employee_id)
                    ->whereDate('assigned_from', '<', $old)->where(fn ($q) => $q->whereNull('assigned_to')->orWhereDate('assigned_to', '>=', $new))->count();
                if ($clash > 0) {
                    $problems[] = "{$r->employee_code}: quarter {$r->quarter_name} was held by another employee between {$new} and {$old}";
                }
            }
        }
        if ($problems !== []) {
            $this->error('REFUSING ('.count($problems).' problem(s)), nothing changed:');
            foreach (array_slice($problems, 0, 40) as $p) {
                $this->line('  - '.$p);
            }

            return self::FAILURE;
        }

        // ---- show old -> new
        $changing = 0;
        $this->line(($apply ? 'APPLY' : 'DRY RUN').' '.$rows->count().' open assignments, audit user '.$user->email);
        foreach ($rows as $r) {
            $old = substr((string) $r->assigned_from, 0, 10);
            $new = $target[$r->id];
            $changing += $old === $new ? 0 : 1;
            $this->line(sprintf('  %-5s %-26s %-9s assigned_from %s -> %s%s', $r->employee_code, mb_substr((string) $r->name, 0, 26), $r->quarter_name, $old, $new, $old === $new ? '  (same)' : ''));
        }
        $this->line("Assignments that change: {$changing} of {$rows->count()}.");
        $before = $this->shownTotals($drafts, $companyId);
        if ($changing === 0) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }
        $backup = null;
        if ($apply) {
            if ($this->ask('Type APPLY (capitals) to take the backup and write these dates to this database, anything else stops') !== 'APPLY') {
                $this->warn('Stopped by you. Nothing was changed.');

                return self::FAILURE;
            }
            $backup = $this->backup();
            if ($backup === null) {
                return self::FAILURE;
            }
        }
        try {
            DB::beginTransaction();
            foreach ($rows as $r) {
                $old = substr((string) $r->assigned_from, 0, 10);
                $new = $target[$r->id];
                if ($old === $new) {
                    continue;
                }
                DB::table('cirt_quarter_assignments')->where('id', $r->id)->update(['assigned_from' => $new, 'updated_at' => now()]);   // created_at is not touched
                $q = DB::table('cirt_quarters')->where('id', $r->quarter_id)->first(['assigned_employee_id']);
                if ($q && (string) $q->assigned_employee_id === (string) $r->employee_id) {
                    DB::table('cirt_quarters')->where('id', $r->quarter_id)->update(['assigned_from' => $new, 'updated_at' => now()]);
                }
                $meta = ['employee_code' => $r->employee_code, 'quarter' => $r->quarter_name, 'previous_assigned_from' => $old, 'new_assigned_from' => $new, 'source' => $csv === '' ? 'default date' : basename($csv)];
                DB::table('cirt_activity_logs')->insert([
                    'id' => (string) Str::uuid(), 'company_id' => $r->company_id, 'actor_user_id' => $user->id, 'actor_role' => (string) ($user->role->value ?? 'admin'),
                    'action' => 'quarter.assignment_effective_date_set', 'outcome' => 'success', 'target_employee_user_id' => $r->employee_id,
                    'field_changed' => 'assigned_from', 'changed_fields' => json_encode(['assigned_from']), 'previous_value' => json_encode($old), 'new_value' => json_encode($new),
                    'metadata' => json_encode($meta), 'created_at' => now(),
                ]);
                Log::info('quarter-data-fix assignment effective date set', $meta);
            }
            $after = $this->shownTotals($drafts, $companyId);
            if ($before !== null) {
                $this->line(vsprintf('October draft shown totals: Gross %s -> %s | Total Deductions %s -> %s | Net %s -> %s%s', array_merge($this->pairs($before, $after), [$before === $after ? '  (unchanged)' : '  <-- payroll reads these dates; read it'])));
            }
            if ($apply) {
                DB::commit();
                $this->info("Saved {$changing} assignment date(s). Backup: {$backup['path']} (SHA-256 {$backup['hash']}).");
            } else {
                DB::rollBack();
                $this->info('Dry run: rolled back, nothing saved (no backup was taken).');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Failed, rolled back: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function refuse(string $m): int
    {
        $this->error($m);

        return self::FAILURE;
    }

    private function normalizeDate(string $s): ?string
    {
        $s = trim($s);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $s;
        }
        if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $s, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return null;
    }

    private function shownTotals(PayrollDraftService $drafts, string $companyId): ?array
    {
        $d = DB::table('cirt_payroll_drafts')->where('payroll_year', 2026)->where('payroll_month', 10)->where('status', 'draft')->first();
        if (! $d) {
            return null;
        }
        $e = collect($drafts->getDraft($companyId, 2026, 10)['employees']);

        return ['g' => round($e->sum(fn ($x) => (float) $x['grossPay'])), 'd' => round($e->sum(fn ($x) => (float) $x['totalDeductions'])), 'n' => round($e->sum(fn ($x) => (float) $x['netPay']))];
    }

    private function pairs(array $b, array $a): array
    {
        $f = fn ($v) => number_format($v, 0, '.', ',');

        return [$f($b['g']), $f($a['g']), $f($b['d']), $f($a['d']), $f($b['n']), $f($a['n'])];
    }

    /** Full pg_dump (custom format), verified with pg_restore --list; the password goes in the environment. */
    private function backup(): ?array
    {
        $c = config('database.connections.'.config('database.default'));
        $dir = (string) ($this->option('backup-dir') ?: storage_path('app/assignment-backups'));
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true)) {
            $this->error("Cannot create {$dir}.");

            return null;
        }
        $pgDump = (string) $this->option('pg-dump');
        if ($pgDump === '') {
            $cands = array_merge(array_filter(array_map('trim', explode("\n", (string) @shell_exec('where pg_dump.exe 2>NUL')))), glob('C:\\Program Files\\PostgreSQL\\*\\bin\\pg_dump.exe') ?: [], glob('C:\\Program Files (x86)\\PostgreSQL\\*\\bin\\pg_dump.exe') ?: []);
            rsort($cands);
            $pgDump = $cands[0] ?? '';
        }
        if ($pgDump === '' || ! is_file($pgDump)) {
            $this->error('pg_dump.exe not found: pass --pg-dump=<path>. Nothing was changed.');

            return null;
        }
        $pgRestore = dirname($pgDump).DIRECTORY_SEPARATOR.'pg_restore.exe';
        $dump = $dir.DIRECTORY_SEPARATOR.$c['database'].'-before-assignment-dates-'.date('Ymd-His').'.dump';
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

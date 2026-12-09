<?php

namespace App\Console\Commands;

use App\Models\HrmsUser;
use App\Services\PayrollDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Replaces the rows of the live open draft with a package made by payroll:export-draft-package. Works with the deployed code
 * (it only needs the draft tables, Payroll Master, the reference tables and PayrollDraftService::getDraft).
 *
 * Without --apply it is a dry run: nothing is written, no backup is taken. It prints per-employee old -> new stored totals, the new
 * draft totals and every check. With --apply it prints the same, asks you to type COPY, takes its own pg_dump backup (verified with
 * pg_restore --list), and only then writes, in ONE transaction that is rolled back unless every check still passes afterwards.
 *
 * Refuses (changes nothing) unless: the package hash is intact; there is exactly one open draft for the period; the live draft has
 * exactly the package's employees, each matched by employee code AND account number (live Payroll Master); every id token resolves
 * to exactly one live row; and, after the import, the stored and shown draft totals equal the package's.
 * The live draft id is kept; its version and every row's version become <live version> + 1; one audit entry per changed employee.
 */
class ImportDraftPackage extends Command
{
    protected $signature = 'payroll:import-draft-package
        {file : The package (.json)}
        {--year=2026} {--month=10}
        {--user= : Email or id of the audit user (required)}
        {--note=October 2026 draft copied from verified local v22 : Reason stored in each audit entry}
        {--expect-sha256= : SHA-256 of the whole file (from the .sha256 file); refuse if different}
        {--expect-gross= : Refuse unless the new stored AND shown Gross equals this}
        {--expect-deductions= : Same for Total Deductions}
        {--expect-net= : Same for Net}
        {--backup-dir= : Where the pre-import dump goes (default storage/app/draft-import-backups)}
        {--pg-dump= : Path to pg_dump.exe (default: PATH, then C:\Program Files\PostgreSQL\*\bin)}
        {--apply : Write (default is a dry run)}';

    protected $description = 'Replace the live open draft rows with a verified package (dry run unless --apply; typed confirmation; own backup)';

    public function handle(PayrollDraftService $drafts): int
    {
        $apply = (bool) $this->option('apply');
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            return $this->refuse("Cannot read {$file}.");
        }
        $raw = (string) file_get_contents($file);
        $fileSha = strtoupper(hash('sha256', $raw));
        $exp = strtoupper(trim((string) $this->option('expect-sha256')));
        if ($exp !== '' && $exp !== $fileSha) {
            return $this->refuse("File SHA-256 is {$fileSha}, expected {$exp}.");
        }
        $pkg = json_decode($raw, true);
        if (! is_array($pkg) || ($pkg['format'] ?? null) !== 'cirt-payroll-draft-package/1') {
            return $this->refuse('Not a cirt-payroll-draft-package/1 file.');
        }
        $claimed = (string) ($pkg['sha256'] ?? '');
        unset($pkg['sha256']);
        if (! hash_equals(hash('sha256', json_encode($pkg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), strtolower($claimed))) {
            return $this->refuse('The package content does not match its embedded SHA-256: the file was changed or damaged.');
        }
        if ((int) $pkg['draft']['year'] !== $year || (int) $pkg['draft']['month'] !== $month) {
            return $this->refuse("The package is for {$pkg['draft']['year']}-{$pkg['draft']['month']}, not {$year}-{$month}.");
        }
        $u = (string) $this->option('user');
        $draft = DB::table('cirt_payroll_drafts')->where('payroll_year', $year)->where('payroll_month', $month)->where('status', 'draft')->get();
        if ($draft->count() !== 1) {
            return $this->refuse("Expected exactly one open draft for {$year}-{$month}, found {$draft->count()}.");
        }
        $draft = $draft->first();
        $user = $u === '' ? null : HrmsUser::query()->where('company_id', $draft->company_id)->where(str_contains($u, '@') ? 'email' : 'id', $u)->first();
        if (! $user) {
            return $this->refuse('--user must be the email or id of a user in the draft\'s company.');
        }
        $note = (string) $this->option('note');
        $this->line(($apply ? 'APPLY' : 'DRY RUN')." {$year}-{$month}: live open draft v{$draft->version} <- package of v{$pkg['draft']['sourceVersion']} ({$pkg['totals']['employees']} employees), audit user {$user->email}");
        $this->line('Package file SHA-256: '.$fileSha.' | content SHA-256 verified.');

        // ---- 1. employees: live draft rows vs package, by code AND account number
        $liveRows = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->get();
        if ($liveRows->count() !== count($pkg['employees'])) {
            return $this->refuse("The live draft has {$liveRows->count()} employees, the package has ".count($pkg['employees']).'. Nothing was changed.');
        }
        $problems = [];
        $byCode = [];
        foreach ($liveRows as $lr) {
            $lu = DB::table('cirt_users')->where('id', $lr->employee_user_id)->first(['employee_code']);
            $code = $lu ? (string) $lu->employee_code : '';
            if ($code === '' || isset($byCode[$code])) {
                $problems[] = "live draft row of user {$lr->employee_user_id}: employee code '".$code."' is missing or repeated";
                continue;
            }
            $byCode[$code] = $lr;
        }
        $employeeIds = [];
        $masterIds = [];
        $accountOf = [];
        foreach ($pkg['employees'] as $pe) {
            $code = (string) $pe['employeeCode'];
            $lr = $byCode[$code] ?? null;
            if (! $lr) {
                $problems[] = "package employee {$code} is not in the live draft";
                continue;
            }
            $m = DB::table('cirt_payroll_master')->where('id', $lr->payroll_master_id)->first(['bank_account_number']);
            $live = trim((string) ($m->bank_account_number ?? ''));
            if ($live !== (string) $pe['accountNumber']) {
                $problems[] = "employee {$code}: account number differs (live ends ...".substr($live, -4).', package ends ...'.substr((string) $pe['accountNumber'], -4).')';
                continue;
            }
            $employeeIds[$code] = (string) $lr->employee_user_id;
            $masterIds[$code] = (string) $lr->payroll_master_id;
            $accountOf[$code] = $live;
        }
        foreach (array_diff(array_keys($byCode), array_column($pkg['employees'], 'employeeCode')) as $c) {
            $problems[] = "live draft employee {$c} is not in the package";
        }
        // ---- 2. every ref resolves to exactly one live row
        $map = [];
        foreach ($pkg['refs'] as $n => $ref) {
            [$id, $p] = DraftPackageRefs::resolve($ref, $employeeIds, $masterIds);
            if ($id === null) {
                $problems[] = "ref @ref:{$n} ({$ref['type']}): {$p}";
            } else {
                $map['@ref:'.$n] = $id;
            }
        }
        if ($problems !== []) {
            $this->error('REFUSING ('.count($problems).' problem(s)), nothing changed:');
            foreach (array_slice($problems, 0, 40) as $p) {
                $this->line('  - '.$p);
            }

            return self::FAILURE;
        }
        $this->line(sprintf('Matched %d employees by code + account number; %d id references resolved on this database.', count($employeeIds), count($map)));

        // ---- 3. per-employee old -> new
        $f = fn ($v) => number_format((float) $v, 0, '.', ',');
        $changedRows = 0;
        $plans = [];
        foreach ($pkg['employees'] as $pe) {
            $code = (string) $pe['employeeCode'];
            $lr = $byCode[$code];
            $payloadText = $pe['rowPayloadJson'];
            foreach ($map as $token => $id) {
                $payloadText = str_replace('"'.$token.'"', '"'.$id.'"', $payloadText);
            }
            if (preg_match('/"@ref:\d+"/', $payloadText)) {
                return $this->refuse("Row {$code}: an id token was left unresolved.");
            }
            $same = json_decode((string) $lr->row_payload, true) === json_decode($payloadText, true)
                && (float) $lr->gross_pay === (float) $pe['draftColumns']['gross_pay'] && (float) $lr->net_pay === (float) $pe['draftColumns']['net_pay'];
            $changedRows += $same ? 0 : 1;
            $plans[$code] = ['pe' => $pe, 'lr' => $lr, 'payload' => $payloadText, 'same' => $same];
            $this->line(sprintf('  %-5s %-26s Gross %s -> %s | Total Ded. %s -> %s | Net %s -> %s%s', $code, mb_substr((string) $pe['employeeName'], 0, 26),
                $f($lr->gross_pay), $f($pe['draftColumns']['gross_pay']), $f($lr->total_deductions), $f($pe['draftColumns']['total_deductions']), $f($lr->net_pay), $f($pe['draftColumns']['net_pay']), $same ? '  (same)' : ''));
        }
        $oldSum = ['g' => $liveRows->sum(fn ($r) => (float) $r->gross_pay), 'd' => $liveRows->sum(fn ($r) => (float) $r->total_deductions), 'n' => $liveRows->sum(fn ($r) => (float) $r->net_pay)];
        $st = $pkg['totals']['stored'];
        $sh = $pkg['totals']['shown'];
        $this->line(sprintf('Rows that change: %d of %d.', $changedRows, count($plans)));
        $this->line(sprintf('Draft totals (stored): Gross %s -> %s | Total Deductions %s -> %s | Net %s -> %s', $f($oldSum['g']), $f($st['gross']), $f($oldSum['d']), $f($st['deductions']), $f($oldSum['n']), $f($st['net'])));
        $this->line(sprintf('Package (shown): Gross %s | Total Deductions %s | Net %s', $f($sh['gross']), $f($sh['deductions']), $f($sh['net'])));
        foreach (['gross' => 'expect-gross', 'deductions' => 'expect-deductions', 'net' => 'expect-net'] as $k => $opt) {
            $want = $this->option($opt);
            if ($want !== null && $want !== '' && ((float) $want !== (float) $st[$k] || (float) $want !== (float) $sh[$k])) {
                return $this->refuse("--{$opt}={$want}, but the package has stored {$st[$k]} / shown {$sh[$k]}. Nothing was changed.");
            }
        }

        // ---- 4. rehearse the write in a transaction (always rolled back on a dry run) and check the result
        $newVersion = (int) $draft->version + 1;
        $backupInfo = null;
        if ($apply) {
            $typed = $this->ask('Type COPY (capitals) to take the backup and write this to the live database, anything else stops');
            if ($typed !== 'COPY') {
                $this->warn('Stopped by you. Nothing was changed.');

                return self::FAILURE;
            }
            $backupInfo = $this->backup();
            if ($backupInfo === null) {
                return self::FAILURE;
            }
        }
        try {
            DB::beginTransaction();
            DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->delete();
            foreach ($plans as $code => $pl) {
                $c = $pl['pe']['draftColumns'];
                DB::table('cirt_payroll_draft_employees')->insert([
                    'id' => (string) Str::uuid(), 'payroll_draft_id' => $draft->id, 'employee_user_id' => $employeeIds[$code], 'employee_code' => $c['employee_code'],
                    'payroll_master_id' => $masterIds[$code], 'pay_days' => $c['pay_days'], 'gross_pay' => $c['gross_pay'], 'total_earnings' => $c['total_earnings'],
                    'total_deductions' => $c['total_deductions'], 'total_arrears' => $c['total_arrears'], 'net_pay' => $c['net_pay'], 'remarks' => $c['remarks'],
                    'row_payload' => $pl['payload'], 'version' => $newVersion, 'created_at' => $pl['lr']->created_at, 'updated_at' => now(),
                ]);
                if (! $pl['same']) {
                    $changes = [];
                    foreach (['gross_pay' => 'grossPay', 'total_deductions' => 'totalDeductions', 'net_pay' => 'netPay'] as $col => $key) {
                        if ((float) $pl['lr']->$col !== (float) $c[$col]) {
                            $changes[$key] = ['previous' => (float) $pl['lr']->$col, 'new' => (float) $c[$col]];
                        }
                    }
                    $changes['rowPayload'] = ['previous' => 'live row', 'new' => 'copied from the verified package (sha256 '.substr($claimed, 0, 12).')'];
                    DB::table('cirt_payroll_draft_audits')->insert([
                        'id' => (string) Str::uuid(), 'company_id' => $draft->company_id, 'payroll_draft_id' => $draft->id, 'payroll_year' => $year, 'payroll_month' => $month,
                        'action' => 'employee_updated', 'employee_count' => 1,
                        'employee_snapshot' => json_encode([['employeeUserId' => $employeeIds[$code], 'employeeCode' => $code, 'changes' => $changes, 'reason' => $note]]),
                        'performed_by' => $user->id, 'created_at' => now(),
                    ]);
                }
            }
            DB::table('cirt_payroll_drafts')->where('id', $draft->id)->update(['version' => $newVersion, 'updated_by' => $user->id, 'updated_at' => now()]);

            // result checks: stored sums, then what the Run Payroll screen shows
            $new = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->get();
            $nSum = ['gross' => $new->sum(fn ($r) => (float) $r->gross_pay), 'deductions' => $new->sum(fn ($r) => (float) $r->total_deductions), 'net' => $new->sum(fn ($r) => (float) $r->net_pay)];
            $shownNow = collect($drafts->getDraft((string) $draft->company_id, $year, $month)['employees']);
            $sSum = ['gross' => $shownNow->sum(fn ($e) => (float) $e['grossPay']), 'deductions' => $shownNow->sum(fn ($e) => (float) $e['totalDeductions']), 'net' => $shownNow->sum(fn ($e) => (float) $e['netPay'])];
            $bad = [];
            foreach (['gross', 'deductions', 'net'] as $k) {
                if (round($nSum[$k], 2) !== round((float) $st[$k], 2)) {
                    $bad[] = "stored {$k} {$f($nSum[$k])} != package {$f($st[$k])}";
                }
                if (round($sSum[$k], 2) !== round((float) $sh[$k], 2)) {
                    $bad[] = "shown {$k} {$f($sSum[$k])} != package {$f($sh[$k])}";
                }
            }
            foreach ($shownNow as $e) {
                $code = array_search((string) $e['employeeUserId'], $employeeIds, true);
                $pe = $plans[$code]['pe']['totals']['shown'] ?? null;
                if ($pe && (round((float) $e['grossPay'], 2) !== round((float) $pe['gross'], 2) || round((float) $e['netPay'], 2) !== round((float) $pe['net'], 2))) {
                    $bad[] = "employee {$code} shows gross {$f($e['grossPay'])} / net {$f($e['netPay'])}, package {$f($pe['gross'])} / {$f($pe['net'])}";
                }
            }
            if ($bad !== []) {
                throw new \RuntimeException('after the copy, the draft does not show the package totals (live Quarters / electricity differ?): '.implode('; ', array_slice($bad, 0, 8)));
            }
            $this->line(sprintf('After the copy: stored Gross %s | Total Deductions %s | Net %s; shown the same as the package, every employee identical. Draft v%d -> v%d.', $f($nSum['gross']), $f($nSum['deductions']), $f($nSum['net']), $draft->version, $newVersion));
            if ($apply) {
                DB::commit();
                $this->info("Saved; draft is now v{$newVersion}. Pre-import backup: {$backupInfo['path']} (SHA-256 {$backupInfo['hash']}).");
            } else {
                DB::rollBack();
                $this->info('Dry run: rolled back, nothing saved (no backup was taken).');
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Failed, rolled back (live draft unchanged): '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function refuse(string $m): int
    {
        $this->error($m);

        return self::FAILURE;
    }

    /** Full pg_dump (custom format) of this database, verified with pg_restore --list. The password goes in the environment, never on a command line. */
    private function backup(): ?array
    {
        $c = config('database.connections.'.config('database.default'));
        $dir = (string) ($this->option('backup-dir') ?: storage_path('app/draft-import-backups'));
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true)) {
            $this->error("Cannot create {$dir}.");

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
        $dump = $dir.DIRECTORY_SEPARATOR.$c['database'].'-before-draft-import-'.date('Ymd-His').'.dump';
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

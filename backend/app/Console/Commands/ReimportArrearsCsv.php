<?php

namespace App\Console\Commands;

use App\Console\Concerns\TakesVerifiedPgDump;
use App\Models\HrmsPayrollDraft;
use App\Models\HrmsUser;
use App\Services\PayrollDraftService;
use App\Support\Money;
use App\Support\PayrollTotals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Re-imports the DA / TR arrears of an open payroll draft (October 2026) from the corrected arrears CSV
 * (emp_code, cpf_no, name, da_arrears, tr_arrears, gross_arrears, cpf_arrears, net_arrears).
 *
 * Matching: emp_code (leading zeros ignored), fallback cpf_no against the Payroll Master / user. Lists CSV rows that match
 * nobody and draft employees with no CSV row. The CSV must be self-consistent (gross = DA + TR, net = gross - CPF) and its
 * CPF must be what the app derives (12% of DA + TR for an employee who pays regular CPF, 0 otherwise), else nothing is saved.
 *
 * Writes go through PayrollDraftService::saveDraft with changedFields (the Run Payroll "Save" path): DA CPF / CPF Arr,
 * gross, deductions and net are recalculated and each employee gets a draft audit entry; one activity-log entry records
 * the import. Dry run (default) performs that real save inside a transaction and rolls it back, so the printed figures
 * are what would be stored. --apply asks for typed APPLY and takes a verified pg_dump first. Idempotent: a second run finds
 * nothing to change. --expect-* refuse the apply when the draft totals after the save are not the expected ones.
 */
class ReimportArrearsCsv extends Command
{
    use TakesVerifiedPgDump;

    protected $signature = 'payroll:reimport-arrears-csv
        {file : The corrected arrears CSV}
        {--year=2026 : Payroll year}
        {--month=10 : Payroll month}
        {--company= : Company id (only if several companies have an open draft)}
        {--user= : Email or id of the user recorded in the audit log (required)}
        {--note= : Reason stored in each audit entry (default: see DEFAULT_NOTE)}
        {--expect-da= : Draft total DA arrears that must result}
        {--expect-tr= : Draft total TR arrears that must result}
        {--expect-gross= : Draft total Gross arrears that must result}
        {--expect-cpf= : Draft total DA CPF (CPF Arr) that must result}
        {--show= : Comma-separated employee codes to print in full after the run}
        {--allow-unmatched : Apply even when some CSV rows match no draft employee}
        {--allow-name-mismatch : Apply even when a matched name looks different}
        {--allow-side-effects : Apply even when the save changes stored values other than arrears / regular CPF / totals}
        {--backup-dir= : Where the pre-change dump goes (default storage/app/arrears-backups)}
        {--pg-dump= : Path to pg_dump.exe}
        {--apply : Write (default is a dry run)}';

    protected $description = 'Re-import DA/TR arrears of an open draft from the corrected CSV (dry run; typed APPLY; own backup; audit)';

    private const DEFAULT_NOTE = "DA arrears 60% to 63% (01.07.2026 to 30.09.2026) re-imported from the corrected statement; CPF Arr = 12% of DA + TR arrears";

    private const COLUMNS = ['emp_code', 'cpf_no', 'name', 'da_arrears', 'tr_arrears', 'gross_arrears', 'cpf_arrears', 'net_arrears'];

    public function handle(PayrollDraftService $drafts): int
    {
        $apply = (bool) $this->option('apply');
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');

        // ---- draft and audit user
        $q = HrmsPayrollDraft::query()->where('payroll_year', $year)->where('payroll_month', $month)->where('status', HrmsPayrollDraft::STATUS_DRAFT);
        if ($this->option('company')) $q->where('company_id', $this->option('company'));
        $found = $q->get();
        if ($found->count() !== 1) return $this->refuse("Expected exactly one open draft for {$year}-{$month}, found {$found->count()}. Use --company. Nothing changed.");
        $draft = $found->first();
        $companyId = (string) $draft->company_id;
        $u = (string) $this->option('user');
        $user = $u === '' ? null : HrmsUser::query()->where('company_id', $companyId)->where(str_contains($u, '@') ? 'email' : 'id', $u)->first();
        if (! $user) return $this->refuse("--user must be the email or id of a user in the draft's company. Nothing changed.");

        // ---- CSV
        $file = (string) $this->argument('file');
        [$csv, $csvProblems] = $this->readCsv($file);
        if ($csv === null) return $this->refuse(implode("\n", $csvProblems));

        // ---- draft rows: stored (what is saved now) and shown (what the screen edits)
        $stored = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->get()->keyBy(fn ($r) => (string) $r->employee_user_id);
        $shown = collect($drafts->getDraft($companyId, $year, $month)['employees'])->keyBy(fn ($e) => (string) $e['employeeUserId']);
        $cpfNoOf = $this->cpfNumbers($companyId, $stored);

        // ---- match
        // 1. the row's employee_code, 2. cpf_no. (Not the older app code inside the payload: e.g. statement code 65 and app code
        // 065 are two different people.)
        $byCode = [];
        $byCpf = [];
        foreach ($stored as $uid => $r) {
            $byCode[$this->normCode((string) $r->employee_code)][] = $uid;
            if (($n = $this->normCpf($cpfNoOf[$uid] ?? '')) !== '') $byCpf[$n][] = $uid;
        }
        $matches = [];   // uid => csv row
        $unmatched = [];
        $problems = $csvProblems;
        $nameWarnings = [];
        foreach ($csv as $c) {
            $hits = $byCode[$this->normCode($c['emp_code'])] ?? [];
            $how = 'code';
            if (count($hits) !== 1 && $this->normCpf($c['cpf_no']) !== '') {
                $hits = $byCpf[$this->normCpf($c['cpf_no'])] ?? [];
                $how = 'cpf_no';
            }
            if (count($hits) !== 1) {
                $unmatched[] = sprintf('%-6s %-30s cpf_no %-12s DA %s TR %s (%s)', $c['emp_code'], mb_substr($c['name'], 0, 30), $c['cpf_no'] ?: '-', $this->f($c['da']), $this->f($c['tr']), count($hits) === 0 ? 'no draft employee' : count($hits).' draft employees');
                continue;
            }
            $uid = $hits[0];
            if (isset($matches[$uid])) {
                $problems[] = "CSV rows {$matches[$uid]['emp_code']} and {$c['emp_code']} both match draft employee ".$stored[$uid]->employee_code.'.';
                continue;
            }
            $c['how'] = $how;
            $matches[$uid] = $c;
            $appName = (string) (((array) ($shown[$uid]['rowPayload'] ?? []))['employeeName'] ?? '');
            if (! $this->namesAgree($c['name'], $appName)) $nameWarnings[] = sprintf('%s "%s" (CSV) matched by %s to %s "%s" (app)', $c['emp_code'], $c['name'], $how, $stored[$uid]->employee_code, $appName);
        }
        $noCsv = $stored->keys()->diff(array_keys($matches))->values();

        // ---- what the app derives must equal the CSV (12% of DA + TR for a CPF member, 0 otherwise)
        $patch = [];
        $diff = [];
        foreach ($matches as $uid => $c) {
            $gmShown = (array) (((array) ($shown[$uid]['rowPayload'] ?? []))['governmentMonthly'] ?? []);
            $member = PayrollTotals::isCpfMember($gmShown);
            $cpf = PayrollTotals::cpfOnArrears($c['da'], $c['tr'], $member);
            $target = ['da' => Money::roundMoney($c['da']), 'tr' => Money::roundMoney($c['tr'])];
            $target['gross'] = PayrollTotals::arrearChain($target['da'], $target['tr'], 0)['grossArrear'];
            $target['cpf'] = $cpf;
            $target['net'] = Money::roundMoney($target['gross'] - $cpf);
            if (abs($cpf - $c['cpf']) > 0.001) {
                $problems[] = sprintf('%s %s: CSV CPF Arr %s, the app derives %s (%s regular CPF on the draft row). Check the CSV or the employee\'s CPF.', $c['emp_code'], $c['name'], $this->f($c['cpf']), $this->f($cpf), $member ? 'pays' : 'no');
            }
            $storedPayload = (array) json_decode((string) $stored[$uid]->row_payload, true);
            $now = $this->arrearsOf($storedPayload);
            $changes = array_filter(array_keys($target), fn ($k) => abs($now[$k] - $target[$k]) > 0.001);
            // A stored regular CPF from the old rule (TR arrears in its basis) also needs the save, even when the arrears agree.
            if ($changes === [] && abs((float) ($storedPayload['governmentMonthly']['deductions']['cpf'] ?? 0) - (float) ($gmShown['deductions']['cpf'] ?? 0)) > 0.001) $changes = ['cpfRegular'];
            $diff[$uid] = ['code' => (string) $stored[$uid]->employee_code, 'csv' => $c, 'now' => $now, 'target' => $target, 'changes' => $changes, 'netPay' => (float) $stored[$uid]->net_pay];
            if ($changes === []) continue;

            $payload = (array) ($shown[$uid]['rowPayload'] ?? []);
            $gm = (array) ($payload['governmentMonthly'] ?? []);
            $gm['daArrearsPaid'] = $gm['da_arrears_paid'] = $gm['daArrearsActual'] = $target['da'];
            $gm['transportArrearsPaid'] = $gm['transport_arrears_paid'] = $gm['transportArrearsActual'] = $target['tr'];
            $payload['governmentMonthly'] = $gm;
            $payload['daArrear'] = $target['da'];
            $payload['transportArrear'] = $target['tr'];
            $patch[] = [
                'employeeUserId' => $uid, 'employeeCode' => (string) $stored[$uid]->employee_code, 'rowPayload' => $payload,
                // The arrears unit: DA / TR are written, Gross / CPF Arr / Net are derived by the save.
                'changedFields' => ['daArrear', 'transportArrear', 'cpfArrear'], 'reason' => $this->note(),
            ];
        }

        // ---- draft employees without a CSV row: DA / TR stay, but a stored CPF Arr / regular CPF from the old rule is re-derived
        // (the screen already shows the new rule; leaving the stored row on the old one would split shown and saved).
        $rederived = 0;
        foreach ($noCsv as $uid) {
            $payload = (array) ($shown[$uid]['rowPayload'] ?? []);
            $gmShown = (array) ($payload['governmentMonthly'] ?? []);
            $storedPayload = (array) json_decode((string) $stored[$uid]->row_payload, true);
            $now = $this->arrearsOf($storedPayload);
            $target = ['da' => $now['da'], 'tr' => $now['tr'], 'gross' => PayrollTotals::arrearChain($now['da'], $now['tr'], 0)['grossArrear']];
            $target['cpf'] = PayrollTotals::cpfOnArrears($now['da'], $now['tr'], PayrollTotals::isCpfMember($gmShown));
            $target['net'] = Money::roundMoney($target['gross'] - $target['cpf']);
            $regularMoves = abs((float) ($storedPayload['governmentMonthly']['deductions']['cpf'] ?? 0) - (float) ($gmShown['deductions']['cpf'] ?? 0)) > 0.001;
            $changes = array_filter(array_keys($target), fn ($k) => abs($now[$k] - $target[$k]) > 0.001);
            if ($changes === [] && ! $regularMoves) continue;
            $name = (string) ($payload['employeeName'] ?? '');
            $diff[$uid] = ['code' => (string) $stored[$uid]->employee_code, 'csv' => ['name' => $name.' (no CSV row: re-derived)', 'how' => 'none', 'emp_code' => ''], 'now' => $now, 'target' => $target, 'changes' => $changes ?: ['cpfRegular'], 'netPay' => (float) $stored[$uid]->net_pay];
            $patch[] = ['employeeUserId' => $uid, 'employeeCode' => (string) $stored[$uid]->employee_code, 'rowPayload' => $payload, 'changedFields' => ['daArrear', 'transportArrear', 'cpfArrear'], 'reason' => $this->note()];
            $rederived++;
        }

        // ---- report
        $this->line(($apply ? 'APPLY' : 'DRY RUN')." {$year}-".sprintf('%02d', $month)." draft v{$draft->version} | CSV ".basename($file).' ('.count($csv).' rows) | audit user '.$user->email);
        $this->line(sprintf('CSV totals: DA %s | TR %s | Gross %s | CPF %s | Net %s', ...array_map(fn ($k) => $this->f(array_sum(array_column($csv, $k))), ['da', 'tr', 'gross', 'cpf', 'net'])));
        $this->line(sprintf('%-6s %-26s %-17s %-17s %-19s %-15s %-17s %s', 'Code', 'Name (CSV)', 'DA now->new', 'TR now->new', 'Gross now->new', 'CPF now->new', 'Net arr now->new', ''));
        foreach ($diff as $d) {
            $p = fn (string $k) => $d['now'][$k] === $d['target'][$k] ? $this->f($d['target'][$k]) : $this->f($d['now'][$k]).'->'.$this->f($d['target'][$k]);
            $this->line(sprintf('%-6s %-26s %-17s %-17s %-19s %-15s %-17s %s', $d['code'], mb_substr($d['csv']['name'], 0, 26), $p('da'), $p('tr'), $p('gross'), $p('cpf'), $p('net'), $d['changes'] === [] ? '(same)' : ($d['csv']['how'] === 'cpf_no' ? '(matched by cpf_no)' : '')));
        }
        $this->line(count($matches).' matched, '.(count($patch) - $rederived).' to change, '.(count($matches) - count($patch) + $rederived).' already correct'
            .($rederived ? "; {$rederived} draft employee(s) without a CSV row re-derived on the new CPF rule (DA / TR unchanged)" : '').'.');
        if ($unmatched !== []) {
            $this->warn(count($unmatched).' CSV row(s) match no draft employee (not imported):');
            foreach ($unmatched as $m) $this->line('  '.$m);
        }
        if ($noCsv->isNotEmpty()) {
            $this->warn($noCsv->count().' draft employee(s) have no CSV row (left as they are):');
            foreach ($noCsv as $uid) {
                $a = $this->arrearsOf((array) json_decode((string) $stored[$uid]->row_payload, true));
                $name = (string) (((array) ($shown[$uid]['rowPayload'] ?? []))['employeeName'] ?? '');
                $this->line(sprintf('  %-6s %-30s DA %s TR %s CPF Arr %s%s', $stored[$uid]->employee_code, mb_substr($name, 0, 30), $this->f($a['da']), $this->f($a['tr']), $this->f($a['cpf']), $a['gross'] > 0 ? '  <-- holds arrears' : ''));
            }
        }
        foreach ($nameWarnings as $w) $this->warn('NAME? '.$w);

        $before = $this->draftTotals((string) $draft->id);
        if ($patch === []) {
            $this->info('Nothing to change: the draft already holds these arrears.');
            $this->printTotals($before, $before);

            return $this->checkExpectations($before) ? self::SUCCESS : self::FAILURE;
        }

        // ---- refusals
        $blocking = $problems;
        if ($unmatched !== [] && ! $this->option('allow-unmatched')) $blocking[] = count($unmatched).' CSV row(s) match no draft employee (see above; --allow-unmatched to import the rest).';
        if ($nameWarnings !== [] && ! $this->option('allow-name-mismatch')) $blocking[] = count($nameWarnings).' matched name(s) look different (see NAME? above; --allow-name-mismatch if they are right).';
        foreach ($problems as $p) $this->error('PROBLEM '.$p);
        if ($apply && $blocking !== []) {
            $this->error('REFUSING ('.count($blocking).' reason(s)), nothing changed:');
            foreach ($blocking as $b) $this->line('  - '.$b);

            return self::FAILURE;
        }

        $backup = null;
        if ($apply) {
            if ($this->ask('Type APPLY (capitals) to take the backup and save these arrears into the draft, anything else stops') !== 'APPLY') {
                $this->warn('Stopped by you. Nothing was changed.');

                return self::FAILURE;
            }
            $backup = $this->takeVerifiedPgDump('arrears-reimport', storage_path('app/arrears-backups'));
            if ($backup === null) return self::FAILURE;
        }

        try {
            DB::beginTransaction();
            $result = $drafts->saveDraft($companyId, $year, $month, (string) $user->id, $patch, (int) $draft->version, false);
            // Every saved employee must now hold exactly the target arrears. The save may also change the regular CPF (arrears are no
            // longer in its basis: their CPF is CPF Arr) - shown per employee. Any other change is a side effect and is listed.
            $wrong = [];
            $sideEffects = [];
            $this->line('Effect of the save (stored before -> after):');
            $this->line(sprintf('  %-6s %-26s %-15s %-17s %-21s %-21s', 'Code', 'Name (CSV)', 'CPF Arr', 'Regular CPF', 'Total deductions', 'Net pay'));
            foreach ($patch as $p) {
                $uid = $p['employeeUserId'];
                $afterRow = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->where('employee_user_id', $uid)->first();
                $beforePayload = (array) json_decode((string) $stored[$uid]->row_payload, true);
                $afterPayload = (array) json_decode((string) $afterRow->row_payload, true);
                $saved = $this->arrearsOf($afterPayload);
                foreach ($diff[$uid]['target'] as $k => $v) if (abs($saved[$k] - $v) > 0.001) $wrong[] = "{$diff[$uid]['code']} {$k}: saved {$saved[$k]}, expected {$v}";
                $cpfB = (float) ($beforePayload['governmentMonthly']['deductions']['cpf'] ?? 0);
                $cpfA = (float) ($afterPayload['governmentMonthly']['deductions']['cpf'] ?? 0);
                $pair = fn ($b, $a) => abs($b - $a) < 0.001 ? $this->f($a) : $this->f($b).'->'.$this->f($a);
                $this->line(sprintf('  %-6s %-26s %-15s %-17s %-21s %-21s', $diff[$uid]['code'], mb_substr($diff[$uid]['csv']['name'], 0, 26),
                    $pair($diff[$uid]['now']['cpf'], $saved['cpf']), $pair($cpfB, $cpfA), $pair((float) $stored[$uid]->total_deductions, (float) $afterRow->total_deductions), $pair((float) $stored[$uid]->net_pay, (float) $afterRow->net_pay)));
                foreach ($this->sideEffects($beforePayload, $afterPayload) as $k => [$b, $a]) $sideEffects[] = "{$diff[$uid]['code']} {$k}: ".json_encode($b).' -> '.json_encode($a);
            }
            if ($sideEffects !== []) {
                $this->warn(count($sideEffects).' other stored value(s) changed by the save (the same a manual Save would do):');
                foreach (array_slice($sideEffects, 0, 200) as $s) $this->line('  ~ '.$s);
                if (! $this->option('allow-side-effects')) $blocking[] = count($sideEffects).' other stored value(s) change (see ~ above; --allow-side-effects if they are right).';
            }
            $after = $this->draftTotals((string) $draft->id);
            $this->printTotals($before, $after);
            $expectOk = $this->checkExpectations($after);
            if ($apply && $blocking !== []) {
                DB::rollBack();
                $this->error('REFUSING, rolled back, nothing saved:');
                foreach ($blocking as $b) $this->line('  - '.$b);

                return self::FAILURE;
            }
            if ($wrong !== [] || ! $expectOk) {
                DB::rollBack();
                foreach ($wrong as $w) $this->error('NOT AS EXPECTED '.$w);
                $this->error(($apply ? 'Rolled back, nothing saved' : 'Dry run').': the result is not as expected (see above).');

                return self::FAILURE;
            }
            if (! $apply) {
                DB::rollBack();
                $this->info('Dry run: rolled back, nothing saved (no backup was taken).'.($blocking !== [] ? ' --apply would refuse: '.implode(' ', $blocking) : ''));

                return $blocking === [] ? self::SUCCESS : self::FAILURE;
            }
            $meta = [
                'file' => basename($file), 'file_sha256' => strtoupper(hash_file('sha256', $file)), 'draft_version_before' => (int) $draft->version,
                'draft_version_after' => (int) $result['draft']['version'], 'employees_changed' => count($patch), 'employees_matched' => count($matches),
                'unmatched_csv_rows' => count($unmatched), 'draft_employees_without_csv_row' => $noCsv->count(),
                'totals_before' => $before, 'totals_after' => $after, 'backup' => $backup, 'reason' => $this->note(),
            ];
            DB::table('cirt_activity_logs')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'actor_user_id' => $user->id, 'actor_role' => (string) ($user->role->value ?? 'admin'),
                'action' => 'payroll.draft_arrears_reimported', 'outcome' => 'success', 'payroll_year' => $year, 'payroll_month' => $month,
                'field_changed' => 'arrears', 'changed_fields' => json_encode(['daArrear', 'transportArrear', 'grossArrear', 'cpfArrear', 'netArrear']),
                'previous_value' => json_encode($before), 'new_value' => json_encode($after), 'metadata' => json_encode($meta), 'created_at' => now(),
            ]);
            DB::commit();
            Log::info('payroll draft arrears re-imported', $meta);
            $this->info("Saved {$result['saved']} employees; draft is now v{$result['draft']['version']}. Backup: {$backup['path']} (SHA-256 {$backup['hash']}).");
        } catch (\Throwable $e) {
            DB::rollBack();

            return $this->refuse('Failed, rolled back (nothing saved): '.$e->getMessage());
        }

        return $this->postCheck($drafts, $companyId, $year, $month, $diff) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Stored values the save changed other than the arrears chain, the regular CPF and the totals that follow them.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function sideEffects(array $before, array $after): array
    {
        $flat = function (array $a, string $p = '') use (&$flat): array {
            $o = [];
            foreach ($a as $k => $v) {
                if (is_array($v) && $v !== []) $o += $flat($v, $p.$k.'.');
                else $o[$p.$k] = $v;
            }

            return $o;
        };
        $b = $flat($before);
        $a = $flat($after);
        $expected = '/(arrear|Arrear)|^(grossPay|netPay|takeHome|deductions|pfEmployee)$|^governmentMonthly\.(totalEarnings|total_earnings|totalDeductions|total_deductions|netSalary|net_salary|deductions\.cpf)$/';
        $out = [];
        foreach (array_unique([...array_keys($b), ...array_keys($a)]) as $k) {
            if (preg_match($expected, (string) $k)) continue;
            $x = $b[$k] ?? null;
            $y = $a[$k] ?? null;
            if (is_numeric($x) && is_numeric($y) ? abs((float) $x - (float) $y) > 0.001 : $x !== $y) $out[$k] = [$x, $y];
        }

        return $out;
    }

    /** After the commit: what the Run Payroll screen shows equals what is stored and the targets, for every matched employee. */
    private function postCheck(PayrollDraftService $drafts, string $companyId, int $year, int $month, array $diff): bool
    {
        $shown = collect($drafts->getDraft($companyId, $year, $month)['employees'])->keyBy(fn ($e) => (string) $e['employeeUserId']);
        $bad = 0;
        foreach ($diff as $uid => $d) {
            $s = $this->arrearsOf((array) ($shown[$uid]['rowPayload'] ?? []));
            foreach ($d['target'] as $k => $v) {
                if (abs($s[$k] - $v) > 0.001) {
                    $bad++;
                    $this->error("POST-CHECK {$d['code']} {$k}: shown {$s[$k]}, expected {$v}");
                }
            }
        }
        $show = array_filter(array_map(fn ($c) => $this->normCode($c), explode(',', (string) $this->option('show'))));
        foreach ($diff as $uid => $d) {
            if (! in_array($this->normCode($d['code']), $show, true)) continue;
            $e = $shown[$uid];
            $s = $this->arrearsOf((array) $e['rowPayload']);
            $this->line(sprintf('SHOW %s %s: DA %s | TR %s | Gross %s | CPF Arr (DA CPF) %s | Net arrears %s | Gross pay %s | Net pay %s',
                $d['code'], $d['csv']['name'], $this->f($s['da']), $this->f($s['tr']), $this->f($s['gross']), $this->f($s['cpf']), $this->f($s['net']), $this->f($e['grossPay'] ?? 0), $this->f($e['netPay'] ?? 0)));
        }
        if ($bad === 0) $this->info('Post-check: the Run Payroll screen shows the saved arrears for all '.count($diff).' matched employees.');

        return $bad === 0;
    }

    /** @return array{0: list<array<string, mixed>>|null, 1: list<string>} rows (null when unreadable) and problems */
    private function readCsv(string $file): array
    {
        if (! is_file($file)) return [null, ["CSV not found: {$file}. Nothing changed."]];
        $h = fopen($file, 'r');
        $header = fgetcsv($h, 0, ',', '"', '');
        if (! $header) return [null, ['The CSV is empty. Nothing changed.']];
        $header = array_map(fn ($x) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $x))), $header);
        $col = array_flip($header);
        $missing = array_diff(self::COLUMNS, $header);
        if ($missing !== []) return [null, ['CSV header is missing: '.implode(', ', $missing).' (found: '.implode(', ', $header).'). Nothing changed.']];
        $rows = [];
        $problems = [];
        $seen = [];
        $line = 1;
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $line++;
            if ($r === [null] || implode('', array_map('trim', array_map('strval', $r))) === '') continue;
            $get = fn (string $k) => trim((string) ($r[$col[$k]] ?? ''));
            $code = $get('emp_code');
            if ($code === '' || stripos($get('name'), 'total') === 0) continue;
            $row = ['line' => $line, 'emp_code' => $code, 'cpf_no' => $get('cpf_no'), 'name' => $get('name')];
            foreach (['da' => 'da_arrears', 'tr' => 'tr_arrears', 'gross' => 'gross_arrears', 'cpf' => 'cpf_arrears', 'net' => 'net_arrears'] as $k => $c) {
                $v = str_replace([',', ' '], '', $get($c));
                if ($v === '') $v = '0';
                if (! is_numeric($v)) { $problems[] = "CSV line {$line} ({$code}): {$c} '{$get($c)}' is not a number."; $v = '0'; }
                $row[$k] = (float) $v;
            }
            if (abs($row['da'] + $row['tr'] - $row['gross']) > 0.5) $problems[] = "CSV line {$line} ({$code}): gross {$row['gross']} is not DA + TR = ".($row['da'] + $row['tr']).'.';
            if (abs($row['gross'] - $row['cpf'] - $row['net']) > 0.5) $problems[] = "CSV line {$line} ({$code}): net {$row['net']} is not gross - CPF = ".($row['gross'] - $row['cpf']).'.';
            $k = $this->normCode($code);
            if (isset($seen[$k])) $problems[] = "CSV line {$line}: emp_code {$code} also on line {$seen[$k]}.";
            $seen[$k] = $line;
            $rows[] = $row;
        }
        fclose($h);

        return [$rows, $problems];
    }

    /** CPF / GPF number per draft employee: the row's Payroll Master, else the employee's latest Master, else the user record. */
    private function cpfNumbers(string $companyId, $stored): array
    {
        $out = [];
        foreach ($stored as $uid => $r) {
            $no = $r->payroll_master_id ? DB::table('cirt_payroll_master')->where('id', $r->payroll_master_id)->value('cpf_no') : null;
            $no ??= DB::table('cirt_payroll_master')->where('company_id', $companyId)->where('employee_user_id', $uid)->whereNotNull('cpf_no')->orderByDesc('effective_start_date')->value('cpf_no');
            $no ??= DB::table('cirt_users')->where('id', $uid)->value('cpf_number');
            $out[$uid] = (string) ($no ?? '');
        }

        return $out;
    }

    /** @return array{da: float, tr: float, gross: float, cpf: float, net: float} the arrears a stored / shown payload holds */
    private function arrearsOf(array $payload): array
    {
        $gm = (array) ($payload['governmentMonthly'] ?? $payload['government_monthly'] ?? []);
        $n = fn ($v) => Money::roundMoney(is_numeric($v) ? (float) $v : 0.0);

        return [
            'da' => $n($gm['daArrearsPaid'] ?? $gm['da_arrears_paid'] ?? 0),
            'tr' => $n($gm['transportArrearsPaid'] ?? $gm['transport_arrears_paid'] ?? 0),
            'gross' => $n($gm['grossArrear'] ?? $gm['gross_arrear'] ?? 0),
            'cpf' => $n($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? 0),
            'net' => $n($gm['netArrear'] ?? $gm['net_arrear'] ?? 0),
        ];
    }

    /** Stored totals of the whole draft: arrears lines and pay. */
    private function draftTotals(string $draftId): array
    {
        $t = ['da' => 0.0, 'tr' => 0.0, 'gross' => 0.0, 'cpf' => 0.0, 'net' => 0.0, 'grossPay' => 0.0, 'deductions' => 0.0, 'netPay' => 0.0, 'employees' => 0];
        foreach (DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draftId)->get() as $r) {
            foreach ($this->arrearsOf((array) json_decode((string) $r->row_payload, true)) as $k => $v) $t[$k] += $v;
            $t['grossPay'] += (float) $r->total_earnings;
            $t['deductions'] += (float) $r->total_deductions;
            $t['netPay'] += (float) $r->net_pay;
            $t['employees']++;
        }

        return array_map(fn ($v) => is_float($v) ? Money::roundMoney($v) : $v, $t);
    }

    private function printTotals(array $b, array $a): void
    {
        $p = fn (string $k) => $b[$k] === $a[$k] ? $this->f($a[$k]) : $this->f($b[$k]).' -> '.$this->f($a[$k]);
        $this->line("Draft totals ({$a['employees']} employees): DA arrears {$p('da')} | TR arrears {$p('tr')} | Gross arrears {$p('gross')} | DA CPF {$p('cpf')} | Net arrears {$p('net')}");
        $this->line("                       Gross pay {$p('grossPay')} | Total deductions {$p('deductions')} | Net pay {$p('netPay')}");
    }

    private function checkExpectations(array $t): bool
    {
        $ok = true;
        foreach (['da' => 'DA arrears', 'tr' => 'TR arrears', 'gross' => 'Gross arrears', 'cpf' => 'DA CPF'] as $k => $label) {
            $want = $this->option('expect-'.$k);
            if ($want === null || $want === '') continue;
            $want = (float) str_replace(',', '', (string) $want);
            if (abs($t[$k] - $want) > 0.001) {
                $this->error("EXPECTED {$label} {$this->f($want)}, the draft would hold {$this->f($t[$k])}.");
                $ok = false;
            } else {
                $this->info("OK {$label} = {$this->f($want)}");
            }
        }

        return $ok;
    }

    private function namesAgree(string $csvName, string $appName): bool
    {
        $tokens = function (string $n): array {
            $n = strtoupper((string) preg_replace('/[^A-Za-z ]+/', ' ', $n));
            $skip = ['SHRI', 'SMT', 'MRS', 'MR', 'MISS', 'MS', 'DR', 'KUM', 'KUMARI'];

            return array_values(array_filter(preg_split('/\s+/', $n), fn ($t) => strlen($t) >= 3 && ! in_array($t, $skip, true)));
        };

        return $appName !== '' && array_intersect($tokens($csvName), $tokens($appName)) !== [];
    }

    private function normCode(string $c): string
    {
        $c = strtoupper(trim($c));
        if (preg_match('/^\d+(\.0+)?$/', $c)) $c = ltrim((string) (int) $c, '0') ?: '0';

        return $c;
    }

    private function normCpf(string $c): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $c));
    }

    private function f(float|int $v): string
    {
        return number_format((float) $v, 0, '.', ',');
    }

    private function note(): string
    {
        return trim((string) $this->option('note')) ?: self::DEFAULT_NOTE;
    }

    private function refuse(string $m): int
    {
        $this->error($m);

        return self::FAILURE;
    }
}

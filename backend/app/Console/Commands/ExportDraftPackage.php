<?php

namespace App\Console\Commands;

use App\Services\PayrollDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Exports one open payroll draft as a JSON package that payroll:import-draft-package can load into ANOTHER database.
 *
 * Employees are keyed by employee code (cirt_users.employee_code, the payslip code) AND bank account number, never by a row id.
 * Every database id inside a row payload is replaced by a token and described by a natural key (see DraftPackageRefs), so the
 * package contains no local ids. Each row's payload is stored as an exact JSON string (leave lines, arrear lines, adjustments and
 * every other stored field travel inside it). The package carries per-employee stored and shown totals, the draft totals, and a
 * SHA-256 of its content; a sidecar <file>.sha256 holds the SHA-256 of the whole file.
 *
 *   php artisan payroll:export-draft-package --year=2026 --month=10 --out=D:\path\october-2026-draft-v22.package.json
 */
class ExportDraftPackage extends Command
{
    protected $signature = 'payroll:export-draft-package {--year=2026} {--month=10} {--out= : Output file (required)}';

    protected $description = 'Read-only: export an open payroll draft as a portable JSON package (no local ids)';

    public function handle(PayrollDraftService $drafts): int
    {
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('--out=<file> is required.');

            return self::FAILURE;
        }
        $draft = DB::table('cirt_payroll_drafts')->where('payroll_year', $year)->where('payroll_month', $month)->where('status', 'draft')->first();
        if (! $draft) {
            $this->error('No open draft for that period.');

            return self::FAILURE;
        }
        $rows = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->get();
        $shown = collect($drafts->getDraft((string) $draft->company_id, $year, $month)['employees'])->keyBy(fn ($e) => (string) $e['employeeUserId']);

        $refs = [];       // token index => descriptor
        $refIndex = [];   // description json => token index
        $tokenFor = function (string $id, string $ownMasterId, string $ownCode) use (&$refs, &$refIndex): string {
            $d = DraftPackageRefs::describe($id, $ownMasterId, $ownCode);
            if ($d === null) {
                throw new \RuntimeException("Id {$id} in the row of employee {$ownCode} belongs to no known table; the package cannot be made portable.");
            }
            $k = json_encode($d);
            if (! isset($refIndex[$k])) {
                $refIndex[$k] = count($refs) + 1;
                $refs[$refIndex[$k]] = $d;
            }

            return '@ref:'.$refIndex[$k];
        };

        $employees = [];
        $sum = ['stored' => ['gross' => 0.0, 'ded' => 0.0, 'net' => 0.0], 'shown' => ['gross' => 0.0, 'ded' => 0.0, 'net' => 0.0]];
        foreach ($rows as $r) {
            $user = DB::table('cirt_users')->where('id', $r->employee_user_id)->first(['employee_code', 'name']);
            $master = DB::table('cirt_payroll_master')->where('id', $r->payroll_master_id)->first(['bank_account_number']);
            if (! $user || ! $user->employee_code || ! $master) {
                $this->error("Draft row {$r->employee_code}: employee or payroll master not found locally.");

                return self::FAILURE;
            }
            $code = (string) $user->employee_code;
            $account = trim((string) ($master->bank_account_number ?? ''));
            $payload = json_decode((string) $r->row_payload, true);
            if (! is_array($payload)) {
                $this->error("Row {$code}: payload is not JSON.");

                return self::FAILURE;
            }
            $payloadAccount = trim((string) ($payload['bankAccountNumber'] ?? ''));
            if ($payloadAccount !== '' && $payloadAccount !== $account) {
                $this->warn("Row {$code}: draft payload account '{$payloadAccount}' differs from the master's '{$account}'; the master's is used as the key.");
            }
            $text = (string) $r->row_payload;
            // replace every id (every JSON string that is a uuid) by its token, in the exact text
            $text = preg_replace_callback('/"([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})"/i', fn ($m) => '"'.$tokenFor($m[1], (string) $r->payroll_master_id, $code).'"', $text);
            $sh = $shown[(string) $r->employee_user_id] ?? null;
            if (! $sh) {
                $this->error("Row {$code} is missing from the shown draft.");

                return self::FAILURE;
            }
            $employees[] = [
                'employeeCode' => $code,
                'accountNumber' => $account,
                'employeeName' => trim((string) $user->name),
                'draftColumns' => [
                    'employee_code' => $r->employee_code, 'pay_days' => $r->pay_days, 'gross_pay' => $r->gross_pay, 'total_earnings' => $r->total_earnings,
                    'total_deductions' => $r->total_deductions, 'total_arrears' => $r->total_arrears, 'net_pay' => $r->net_pay, 'remarks' => $r->remarks,
                ],
                'totals' => [
                    'stored' => ['gross' => (string) $r->gross_pay, 'deductions' => (string) $r->total_deductions, 'net' => (string) $r->net_pay],
                    'shown' => ['gross' => (string) round((float) $sh['grossPay'], 2), 'deductions' => (string) round((float) $sh['totalDeductions'], 2), 'net' => (string) round((float) $sh['netPay'], 2)],
                ],
                'rowPayloadJson' => $text,
            ];
            $sum['stored']['gross'] += (float) $r->gross_pay;
            $sum['stored']['ded'] += (float) $r->total_deductions;
            $sum['stored']['net'] += (float) $r->net_pay;
            $sum['shown']['gross'] += (float) $sh['grossPay'];
            $sum['shown']['ded'] += (float) $sh['totalDeductions'];
            $sum['shown']['net'] += (float) $sh['netPay'];
        }
        usort($employees, fn ($a, $b) => strcmp($a['employeeCode'], $b['employeeCode']));
        if (count(array_unique(array_column($employees, 'employeeCode'))) !== count($employees)) {
            $this->error('Two draft rows carry the same employee code.');

            return self::FAILURE;
        }
        ksort($refs);
        $round = fn (float $v): string => (string) round($v, 2);
        $body = [
            'format' => 'cirt-payroll-draft-package/1',
            'draft' => ['year' => $year, 'month' => $month, 'status' => 'draft', 'sourceVersion' => (int) $draft->version, 'sourceDatabase' => DB::connection()->getDatabaseName(), 'exportedAt' => now()->toIso8601String()],
            'totals' => [
                'employees' => count($employees),
                'stored' => ['gross' => $round($sum['stored']['gross']), 'deductions' => $round($sum['stored']['ded']), 'net' => $round($sum['stored']['net'])],
                'shown' => ['gross' => $round($sum['shown']['gross']), 'deductions' => $round($sum['shown']['ded']), 'net' => $round($sum['shown']['net'])],
            ],
            'refs' => array_combine(array_map(fn ($i) => (string) $i, array_keys($refs)), array_values($refs)),
            'employees' => $employees,
        ];
        $sha = hash('sha256', json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $file = json_encode(['sha256' => $sha] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        file_put_contents($out, $file);
        file_put_contents($out.'.sha256', strtoupper(hash('sha256', $file)).'  '.basename($out)."\r\n");

        $f = fn ($v) => number_format((float) $v, 0, '.', ',');
        $this->line(sprintf('Exported draft %04d-%02d v%d: %d employees, %d refs -> %s', $year, $month, $draft->version, count($employees), count($refs), $out));
        $this->line(sprintf('  stored : Gross %s | Total Deductions %s | Net %s', $f($body['totals']['stored']['gross']), $f($body['totals']['stored']['deductions']), $f($body['totals']['stored']['net'])));
        $this->line(sprintf('  shown  : Gross %s | Total Deductions %s | Net %s', $f($body['totals']['shown']['gross']), $f($body['totals']['shown']['deductions']), $f($body['totals']['shown']['net'])));
        $this->line('  content SHA-256 (inside the file): '.strtoupper($sha));
        $this->line('  file SHA-256: '.strtoupper(hash('sha256', $file)));
        $this->line('  refs: '.collect($refs)->groupBy('type')->map->count()->map(fn ($n, $t) => "{$t} x{$n}")->implode(', '));

        return self::SUCCESS;
    }
}

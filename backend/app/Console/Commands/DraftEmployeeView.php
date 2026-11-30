<?php

namespace App\Console\Commands;

use App\Services\PayrollDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. One employee of an open draft, as stored and as the Run Payroll screen shows it. Used by the October rollout
 * to check a known employee (gross / net) after the data steps. Changes nothing.
 *
 *   php artisan payroll:draft-employee 042 --year=2026 --month=10
 *   php artisan payroll:draft-employee Pathare            (a name fragment is accepted when it matches exactly one row)
 */
class DraftEmployeeView extends Command
{
    protected $signature = 'payroll:draft-employee {who : Employee code or a name fragment} {--year=2026} {--month=10}';

    protected $description = 'Read-only: one employee of an open payroll draft, as stored and as shown';

    public function handle(PayrollDraftService $drafts): int
    {
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        $draft = DB::table('cirt_payroll_drafts')->where('payroll_year', $year)->where('payroll_month', $month)->where('status', 'draft')->first();
        if (! $draft) { $this->error('No open draft for that period.'); return self::FAILURE; }
        $needle = mb_strtolower(trim((string) $this->argument('who')));
        $shown = collect($drafts->getDraft((string) $draft->company_id, $year, $month)['employees']);
        // The row's employee_code (statement code) or the payload's employeeCode (the code the row was generated with).
        $hit = $shown->filter(fn ($e) => mb_strtolower((string) ($e['employeeCode'] ?? '')) === $needle || mb_strtolower((string) ($e['rowPayload']['employeeCode'] ?? '')) === $needle)->values();
        if ($hit->isEmpty()) {
            $hit = $shown->filter(fn ($e) => str_contains(mb_strtolower((string) ($e['rowPayload']['employeeName'] ?? '')), $needle))->values();
        }
        if ($hit->count() !== 1) { $this->error("'{$this->argument('who')}' matches {$hit->count()} rows; expected exactly one."); return self::FAILURE; }
        $e = $hit->first();
        $stored = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->where('employee_user_id', (string) $e['employeeUserId'])->first();
        $f = fn ($v): string => number_format((float) $v, 0, '.', ',');
        $gm = (array) ($e['rowPayload']['governmentMonthly'] ?? []);
        $this->line(sprintf('Draft %04d-%02d v%d | code %s | %s', $year, $month, $draft->version, $e['rowPayload']['employeeCode'] ?? '?', trim((string) ($e['rowPayload']['employeeName'] ?? ''))));
        $this->line(sprintf('  stored : Gross %s | Total Deductions %s | Net %s', $f($stored->gross_pay ?? 0), $f($stored->total_deductions ?? 0), $f($stored->net_pay ?? 0)));
        $this->line(sprintf('  shown  : Gross %s | Total Deductions %s | Net %s', $f($e['grossPay']), $f($e['totalDeductions']), $f($e['netPay'])));
        $this->line(sprintf('  Basic %s | DA %s | HRA %s | DA arrears %s | TR arrears %s | Gross arrears %s | CPF Arr %s | Net arrears %s | Encash. %s | CPF %s | Quarter rent %s',
            $f($gm['basicPaid'] ?? 0), $f($gm['daPaid'] ?? 0), $f($gm['hraPaid'] ?? 0),
            $f($gm['daArrearsPaid'] ?? $gm['da_arrears_paid'] ?? 0), $f($gm['transportArrearsPaid'] ?? $gm['transport_arrears_paid'] ?? 0),
            $f($gm['grossArrear'] ?? $gm['gross_arrear'] ?? 0), $f($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? 0), $f($gm['netArrear'] ?? $gm['net_arrear'] ?? 0),
            $f($gm['encashment'] ?? $gm['encashmentPaid'] ?? 0), $f($gm['deductions']['cpf'] ?? 0), $f($gm['deductions']['quarterRent'] ?? 0)));
        $storedPayload = (array) json_decode((string) ($stored->row_payload ?? '{}'), true);
        $sgm = (array) ($storedPayload['governmentMonthly'] ?? []);
        $this->line(sprintf('  stored arrears: DA %s | TR %s | Gross %s | CPF Arr %s | Net %s | CPF %s',
            $f($sgm['daArrearsPaid'] ?? 0), $f($sgm['transportArrearsPaid'] ?? 0), $f($sgm['grossArrear'] ?? 0), $f($sgm['cpfArrear'] ?? 0), $f($sgm['netArrear'] ?? 0), $f($sgm['deductions']['cpf'] ?? 0)));

        return self::SUCCESS;
    }
}

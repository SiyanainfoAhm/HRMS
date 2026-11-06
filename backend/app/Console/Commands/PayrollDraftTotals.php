<?php

namespace App\Console\Commands;

use App\Services\PayrollDraftService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Prints the totals of one open payroll draft as stored and as the Run Payroll screen shows them (the screen
 * re-applies the current Quarters / electricity values), so a release can be checked against known figures
 * (Gross, Total Deductions, Net, CPF, CPF Arr, Special Allowance, Quarter Rent). Changes nothing.
 */
class PayrollDraftTotals extends Command
{
    protected $signature = 'payroll:draft-totals {--year=2026} {--month=10}';

    protected $description = 'Read-only: totals of an open payroll draft, as stored and as shown';

    public function handle(PayrollDraftService $drafts): int
    {
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        $draft = DB::table('cirt_payroll_drafts')->where('payroll_year', $year)->where('payroll_month', $month)->where('status', 'draft')->first();
        if (! $draft) {
            $this->warn(sprintf('No open draft for %04d-%02d.', $year, $month));

            return self::SUCCESS;
        }
        $stored = ['gross' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'cpf' => 0.0, 'cpfArr' => 0.0, 'sa' => 0.0, 'qr' => 0.0, 'qrN' => 0, 'n' => 0];
        foreach (DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draft->id)->get() as $r) {
            $p = json_decode((string) $r->row_payload, true) ?: [];
            $gm = (array) ($p['governmentMonthly'] ?? []);
            $stored['n']++;
            $stored['gross'] += (float) $r->gross_pay;
            $stored['ded'] += (float) $r->total_deductions;
            $stored['net'] += (float) $r->net_pay;
            $stored['cpf'] += (float) ($gm['deductions']['cpf'] ?? 0);
            $stored['cpfArr'] += (float) ($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? 0);
            $stored['sa'] += (float) ($gm['customEarnings']['special_allowance'] ?? 0);
            $qr = (float) ($gm['deductions']['quarterRent'] ?? 0);
            if ($qr > 0) {
                $stored['qr'] += $qr;
                $stored['qrN']++;
            }
        }
        $shown = ['gross' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'qr' => 0.0];
        foreach ($drafts->getDraft((string) $draft->company_id, $year, $month)['employees'] as $e) {
            $shown['gross'] += (float) $e['grossPay'];
            $shown['ded'] += (float) $e['totalDeductions'];
            $shown['net'] += (float) $e['netPay'];
            $shown['qr'] += (float) ($e['rowPayload']['governmentMonthly']['deductions']['quarterRent'] ?? 0);
        }
        $f = fn (float $v): string => number_format($v, 0, '.', ',');
        $this->line(sprintf('Draft %04d-%02d  version %d  last edited %s  employees %d', $year, $month, $draft->version, (string) $draft->updated_at, $stored['n']));
        $this->line(sprintf('  stored : Gross %s | Total Deductions %s | Net %s', $f($stored['gross']), $f($stored['ded']), $f($stored['net'])));
        $this->line(sprintf('  shown  : Gross %s | Total Deductions %s | Net %s | Quarter Rent %s', $f($shown['gross']), $f($shown['ded']), $f($shown['net']), $f($shown['qr'])));
        $this->line(sprintf('  CPF %s | CPF Arr (DA CPF) %s | Special Allowance %s | Quarter Rent %s for %d employee(s)', $f($stored['cpf']), $f($stored['cpfArr']), $f($stored['sa']), $f($stored['qr']), $stored['qrN']));

        return self::SUCCESS;
    }
}

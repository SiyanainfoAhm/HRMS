<?php

namespace App\Services;

use App\Models\HrmsPayrollPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finalise snapshot (Release 1 of the master-following drafts): when a month is generated, the complete calculated
 * salary of every employee (every stored earning, deduction, CPF, arrear and total line, net pay, bank account)
 * plus the one-month overrides of master values that were used, in cirt_payroll_finalised_snapshots.
 *
 * - Written only for months generated after this release. Months generated before it have no snapshot and keep
 *   today's behaviour everywhere.
 * - An audited amendment ("Audit Generated Payroll") or "complete missing payslips" of a month that HAS a snapshot
 *   refreshes it from the stored rows, so the snapshot always equals the approved figures of the month.
 * - Nothing here reads the Payroll Master: a later master change can never alter a snapshot.
 */
class PayrollFinalisedSnapshotService
{
    public const TABLE = 'cirt_payroll_finalised_snapshots';

    /** Monthly-row columns that are identity / bookkeeping, not salary. */
    private const NON_SALARY_COLUMNS = ['id', 'company_id', 'payroll_period_id', 'payroll_master_id', 'employee_user_id', 'payslip_id', 'created_at', 'updated_at'];

    public function hasSnapshot(string $companyId, string $periodId): bool
    {
        return DB::table(self::TABLE)->where('company_id', $companyId)->where('payroll_period_id', $periodId)->exists();
    }

    /**
     * Snapshot every generated employee of the period (insert or replace).
     *
     * @param array<string, array<string, mixed>> $overridesByEmployee employeeUserId => overrides used (from the run rows)
     */
    public function capture(HrmsPayrollPeriod $period, ?string $actorUserId, string $action, array $overridesByEmployee = []): int
    {
        $companyId = (string) $period->company_id;
        $start = $period->period_start ? \Illuminate\Support\Carbon::parse($period->period_start) : null;
        $year = (int) ($start?->year ?? 0);
        $month = (int) ($start?->month ?? 0);
        $existing = DB::table(self::TABLE)->where('payroll_period_id', $period->id)->pluck('overrides', 'employee_user_id')->all();

        $monthly = DB::table('cirt_monthly_payroll')->where('company_id', $companyId)->where('payroll_period_id', $period->id)->orderBy('id')->get();
        $payslips = DB::table('cirt_payslips')->where('company_id', $companyId)->where('payroll_period_id', $period->id)
            ->get(['employee_user_id', 'bank_account_number', 'net_pay'])->keyBy('employee_user_id');
        $users = DB::table('cirt_users')->whereIn('id', $monthly->pluck('employee_user_id')->unique()->all())
            ->get(['id', 'name', 'employee_code'])->keyBy('id');
        $now = now();
        $written = 0;

        foreach ($monthly as $row) {
            $uid = (string) $row->employee_user_id;
            $salary = [];
            foreach ((array) $row as $column => $value) {
                if (in_array($column, self::NON_SALARY_COLUMNS, true)) continue;
                $salary[$column] = is_string($value) && in_array($column, ['custom_earnings', 'custom_deductions', 'leave_lines'], true)
                    ? (json_decode($value, true) ?? $value)
                    : $value;
            }
            $overrides = $overridesByEmployee[$uid] ?? (isset($existing[$uid]) ? json_decode((string) $existing[$uid], true) : null);
            $user = $users->get($uid);
            DB::table(self::TABLE)->updateOrInsert(
                ['payroll_period_id' => $period->id, 'employee_user_id' => $uid],
                [
                    'id' => DB::table(self::TABLE)->where('payroll_period_id', $period->id)->where('employee_user_id', $uid)->value('id') ?? (string) Str::uuid(),
                    'company_id' => $companyId,
                    'payroll_year' => $year,
                    'payroll_month' => $month,
                    'monthly_payroll_id' => $row->id,
                    'employee_code' => $user->employee_code ?? null,
                    'employee_name' => $user->name ?? null,
                    'bank_account_number' => $payslips->get($uid)->bank_account_number ?? null,
                    'total_earnings' => (float) ($row->total_earnings ?? 0),
                    'total_deductions' => (float) ($row->total_deductions ?? 0),
                    'net_pay' => (float) ($row->net_salary ?? 0),
                    'salary' => json_encode($salary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'overrides' => $overrides ? json_encode($overrides, JSON_THROW_ON_ERROR) : null,
                    'captured_action' => $action,
                    'captured_by' => $actorUserId,
                    'captured_at' => $now,
                    'updated_at' => $now,
                    'created_at' => DB::table(self::TABLE)->where('payroll_period_id', $period->id)->where('employee_user_id', $uid)->value('created_at') ?? $now,
                ],
            );
            $written++;
        }
        // An employee no longer generated in the month (deleted by an amendment) leaves the snapshot too.
        DB::table(self::TABLE)->where('payroll_period_id', $period->id)
            ->whereNotIn('employee_user_id', $monthly->pluck('employee_user_id')->map(fn ($v) => (string) $v)->all())
            ->delete();

        return $written;
    }

    /** After an amendment / completion: refresh the snapshot of a month that has one; months without one stay without. */
    public function refreshIfPresent(HrmsPayrollPeriod $period, ?string $actorUserId, string $action, array $overridesByEmployee = []): void
    {
        if (! $this->hasSnapshot((string) $period->company_id, (string) $period->id)) return;
        $this->capture($period, $actorUserId, $action, $overridesByEmployee);
    }

    /**
     * The finalised net pay (and account) per employee of a month that has a snapshot, else null (old month).
     *
     * @return array<string, array{netPay: float, bankAccountNumber: ?string}>|null
     */
    public function netPayByEmployee(string $companyId, int $year, int $month): ?array
    {
        $rows = DB::table(self::TABLE)->where('company_id', $companyId)->where('payroll_year', $year)->where('payroll_month', $month)
            ->get(['employee_user_id', 'net_pay', 'bank_account_number']);
        if ($rows->isEmpty()) return null;
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->employee_user_id] = ['netPay' => round((float) $r->net_pay, 2), 'bankAccountNumber' => $r->bank_account_number];
        }

        return $out;
    }

    /**
     * Bank letter rows of a month with a snapshot: the amount is the finalised net pay. An employee who is not in the
     * finalised month is refused. A month without a snapshot is returned unchanged (today's behaviour).
     *
     * @param list<mixed> $employees
     * @return list<mixed>
     */
    public function applyFinalisedNetPay(string $companyId, int $year, int $month, array $employees): array
    {
        $finalised = $this->netPayByEmployee($companyId, $year, $month);
        if ($finalised === null) return $employees;
        $missing = [];
        foreach ($employees as $i => $row) {
            if (! is_array($row)) continue;
            $uid = trim((string) ($row['employeeUserId'] ?? $row['employee_user_id'] ?? ''));
            if (! isset($finalised[$uid])) {
                $missing[] = (string) ($row['employeeName'] ?? $row['employee_name'] ?? $row['employeeCode'] ?? $row['employee_code'] ?? $uid);
                continue;
            }
            unset($row['net_pay'], $row['amount'], $row['governmentMonthly'], $row['government_monthly']);
            $row['netPay'] = $finalised[$uid]['netPay'];
            $employees[$i] = $row;
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException('Bank letter cannot be generated. Not in the finalised payroll for this month: '.implode(', ', $missing).'.');
        }

        return $employees;
    }

    /**
     * Overrides used per employee, read from the run rows sent to Generate.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    public static function overridesFromRunRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) continue;
            $uid = (string) ($row['employeeUserId'] ?? $row['employee_user_id'] ?? '');
            $gr = $row['govRecalc'] ?? $row['gov_recalc'] ?? null;
            if ($uid === '' || ! is_array($gr)) continue;
            $master = $gr['masterOverrides'] ?? $gr['master_overrides'] ?? null;
            $earning = $gr['earningPaidOverrides'] ?? $gr['earning_paid_overrides'] ?? null;
            $deduction = $gr['deductionPaidOverrides'] ?? $gr['deduction_paid_overrides'] ?? null;
            $used = array_filter([
                'masterOverrides' => is_array($master) && $master !== [] ? $master : null,
                'earningPaidOverrides' => is_array($earning) && $earning !== [] ? $earning : null,
                'deductionPaidOverrides' => is_array($deduction) && $deduction !== [] ? $deduction : null,
            ]);
            if ($used !== []) $out[$uid] = $used;
        }

        return $out;
    }
}

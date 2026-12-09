<?php

namespace App\Support;

/**
 * Single PHP definition of which monthly lines make up gross, deductions and
 * net, mirroring SHEET_EARNING_KEYS / SHEET_DEDUCTION_KEYS in
 * src/lib/runPayrollSheetEdit.ts. Every line is a whole rupee (App\Support\Money), so the totals are exact sums.
 */
final class PayrollTotals
{
    public const EARNING_KEYS = [
        'basicPaid', 'daPaid', 'transportPaid', 'hraPaid', 'medicalPaid',
        'extraWorkAllowancePaid', 'nightAllowancePaid', 'uniformAllowancePaid', 'educationAllowancePaid',
        'daArrearsPaid', 'transportArrearsPaid', 'encashmentPaid', 'encashmentDaPaid',
        'incentive', 'prBonus', 'reimbursement',
    ];

    public const DEDUCTION_KEYS = [
        'incomeTax', 'pt', 'lic', 'cpf', 'daCpf', 'vpf', 'pfLoan', 'postOffice', 'creditSociety',
        'electricity', 'water', 'mess', 'loanRecovery', 'welfare', 'hpl', 'eol',
        'vehCharge', 'other', 'quarterRent',
    ];

    private const TOLERANCE = 0.01;

    public static function amount(mixed $value): float
    {
        return is_numeric($value) ? max(0.0, Money::roundMoney((float) $value)) : 0.0;
    }

    /**
     * THE arrears chain (mirror: arrearChain in src/lib/payrollArrearCalc.ts, shared fixture
     * tests/fixtures/arrear_chain_cases.json). DA, TR and CPF Arrears are the inputs; Gross Arrears = DA + TR
     * and Net Arrears = Gross - CPF Arrears are always derived, never typed. Gross Arrears is already inside the
     * DA and TR earning lines, so it is a memo (never added again); Net Arrears is a memo too.
     *
     * @return array{grossArrear: float, netArrear: float}
     */
    public static function arrearChain(mixed $da, mixed $tr, mixed $cpf): array
    {
        $n = static fn (mixed $v): float => Money::roundMoney(is_numeric($v) ? (float) $v : 0.0);
        $gross = Money::roundMoney($n($da) + $n($tr));

        return ['grossArrear' => $gross, 'netArrear' => Money::roundMoney($gross - $n($cpf))];
    }

    /** CPF rate on arrears, in percent (CIRT DA arrears statement: 12% of DA + TR arrears). */
    public const CPF_ARREAR_PERCENT = 12;

    /**
     * THE CPF on arrears (mirror: cpfOnArrears in src/lib/payrollArrearCalc.ts, shared fixture
     * tests/fixtures/cpf_arrear_cases.json): ROUND(12% x (DA arrears + TR arrears)), rounded once on the total,
     * and 0 for an employee who is not a CPF member. CPF Arr is derived, never typed.
     */
    public static function cpfOnArrears(mixed $da, mixed $tr, bool $cpfMember = true): float
    {
        if (! $cpfMember) return 0.0;
        $gross = self::arrearChain($da, $tr, 0)['grossArrear'];
        if ($gross <= 0) return 0.0;

        return Money::percentOf($gross, self::CPF_ARREAR_PERCENT);
    }

    /**
     * A CPF member for the month = the row carries a regular CPF deduction (> 0). GPF subscribers and others
     * without CPF have 0 there. (cpf_no is not used: GPF numbers are imported into the same column.)
     */
    public static function isCpfMember(array $gm): bool
    {
        $ded = is_array($gm['deductions'] ?? null) ? $gm['deductions'] : [];

        return self::amount($ded['cpf'] ?? $gm['cpf_amount'] ?? 0) > 0;
    }

    /** DA, TR and CPF Arrears of a monthly snapshot (camel or snake keys). */
    private static function arrearInputs(array $gm): array
    {
        return [
            self::amount($gm['daArrearsPaid'] ?? $gm['da_arrears_paid'] ?? 0),
            self::amount($gm['transportArrearsPaid'] ?? $gm['transport_arrears_paid'] ?? 0),
            self::amount($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? ($gm['arrearDeductions']['cpfArrear'] ?? 0)),
        ];
    }

    /** @return array<string, mixed> a row, snapshot or Eloquent model as a plain array */
    private static function asArray(array|object $source): array
    {
        if (is_array($source)) return $source;

        return $source instanceof \Illuminate\Contracts\Support\Arrayable ? $source->toArray() : (array) $source;
    }

    /**
     * THE DA CPF of an employee-month = CPF on the DA arrears = the CPF Arr line (mirror: daCpfOf in src/lib/daCpf.ts).
     * deductions.daCpf / da_cpf_amount is never read: it is not an input any more (always 0), and the amount is already
     * inside Total Deductions through CPF Arr. Accepts a monthly row (array or object, snake keys) or a monthly snapshot (camel keys).
     */
    public static function daCpf(array|object $source): float
    {
        $a = self::asArray($source);

        return self::amount($a['cpfArrear'] ?? $a['cpf_arrear'] ?? ($a['arrearDeductions']['cpfArrear'] ?? 0));
    }

    /** Total CPF = CPF + DA CPF (the employee's whole CPF recovery for the month). */
    public static function totalCpf(array|object $source): float
    {
        $a = self::asArray($source);
        $ded = is_array($a['deductions'] ?? null) ? $a['deductions'] : [];

        return Money::roundMoney(self::amount($ded['cpf'] ?? $a['cpf_amount'] ?? $a['cpf'] ?? 0) + self::daCpf($a));
    }

    /** Total arrears in a month = Gross Arrears = DA + TR, counted once. */
    public static function arrearsTotal(array $gm): float
    {
        [$da, $tr] = self::arrearInputs($gm);

        return self::arrearChain($da, $tr, 0)['grossArrear'];
    }

    /** Net Arrears memo = Gross Arrears - CPF Arr (Gross = DA + TR). Not part of any total. */
    public static function netArrear(array $gm): float
    {
        return self::arrearChain(...self::arrearInputs($gm))['netArrear'];
    }

    /** Sum of the fixed (non-custom) earning lines. */
    public static function fixedEarnings(array $gm): float
    {
        $sum = 0.0;
        foreach (self::EARNING_KEYS as $key) $sum += self::amount($gm[$key] ?? 0);

        return Money::roundMoney($sum);
    }

    /** Sum of the fixed (non-custom) deduction lines incl. CPF arrear. */
    public static function fixedDeductions(array $gm): float
    {
        $ded = is_array($gm['deductions'] ?? null) ? $gm['deductions'] : [];
        $sum = 0.0;
        foreach (self::DEDUCTION_KEYS as $key) $sum += self::amount($ded[$key] ?? 0);
        $sum += self::amount($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? 0);

        return Money::roundMoney($sum);
    }

    private static function bagSum(mixed $bag): float
    {
        if (! is_array($bag)) return 0.0;
        $sum = 0.0;
        foreach ($bag as $value) $sum += self::amount($value);

        return Money::roundMoney($sum);
    }

    /**
     * Check that the stored aggregates equal their displayed components and that
     * gross - deductions = net. Returns field => message, empty when consistent.
     * Custom fields only count when their definition says so, so the check bounds
     * the custom contribution between 0 and the sum of all custom values.
     *
     * @return array<string, string>
     */
    public static function reconcile(array $gm): array
    {
        $issues = [];
        $totalEarnings = $gm['totalEarnings'] ?? $gm['total_earnings'] ?? null;
        $totalDeductions = $gm['totalDeductions'] ?? $gm['total_deductions'] ?? null;
        $net = $gm['netSalary'] ?? $gm['net_salary'] ?? null;
        if (! is_numeric($totalEarnings) || ! is_numeric($totalDeductions) || ! is_numeric($net)) {
            return ['totals' => 'Gross, total deductions and net pay must all be present and numeric.'];
        }
        $te = (float) $totalEarnings;
        $td = (float) $totalDeductions;
        if (abs(($te - $td) - (float) $net) > self::TOLERANCE) {
            $issues['netSalary'] = sprintf('Net pay %.2f does not equal gross %.2f minus deductions %.2f.', (float) $net, $te, $td);
        }
        $fixedE = self::fixedEarnings($gm);
        $customE = self::bagSum($gm['customEarnings'] ?? $gm['custom_earnings'] ?? null);
        if ($te + self::TOLERANCE < $fixedE || $te - self::TOLERANCE > $fixedE + $customE) {
            $issues['totalEarnings'] = sprintf('Gross %.2f does not match the sum of its earning lines (%.2f).', $te, $fixedE);
        }
        $fixedD = self::fixedDeductions($gm);
        $customD = self::bagSum($gm['customDeductions'] ?? $gm['custom_deductions'] ?? null);
        if ($td + self::TOLERANCE < $fixedD || $td - self::TOLERANCE > $fixedD + $customD) {
            $issues['totalDeductions'] = sprintf('Total deductions %.2f do not match the sum of the deduction lines (%.2f).', $td, $fixedD);
        }

        return $issues;
    }
}

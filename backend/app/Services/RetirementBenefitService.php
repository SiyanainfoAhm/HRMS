<?php

namespace App\Services;

use App\Models\HrmsEmployee;
use App\Models\HrmsPayrollMaster;
use App\Models\HrmsUser;
use App\Support\Money;
use App\Support\SpreadsheetLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * CIRT retirement gratuity and leave encashment, recorded when an employee is deactivated in Payroll Master.
 *
 *   Gratuity         = (last drawn Basic + DA) x 15 x years of service / 26, whole rupees, at most Rs 25,00,000.
 *                      Years: completed years, plus one when the extra service is more than 6 months
 *                      (6 months 0 days -> not counted; 6 months 1 day -> counted).
 *   Leave encashment = (Basic + DA) / 30 x earned leave days at credit (at most 300), kept to the paisa.
 *
 * DA = Basic x DA % rounded to the rupee, the same DA the payroll pays. Service runs from the date of joining
 * through the deactivation date, both days included.
 */
class RetirementBenefitService
{
    public const TABLE = 'cirt_retirement_benefits';

    public const GRATUITY_CEILING = 2500000;

    public const MAX_EARNED_LEAVE_DAYS = 300;

    public const REASONS = ['retirement', 'resignation', 'death', 'other'];

    /** Payroll Master status -> reason: retired -> retirement, resigned -> resignation, deceased -> death. */
    public static function reasonForStatus(string $status): string
    {
        return match ($status) {
            'retired' => 'retirement',
            'resigned' => 'resignation',
            'deceased' => 'death',
            default => 'retirement',
        };
    }

    /**
     * Completed service from joining through the last working day (both included).
     * 01-07-1990 .. 31-12-2024 = 34 years 6 months 0 days.
     *
     * @return array{years: int, months: int, days: int}
     */
    public static function serviceLength(string $dateOfJoining, string $lastWorkingDate): array
    {
        $from = new \DateTimeImmutable($dateOfJoining);
        $to = (new \DateTimeImmutable($lastWorkingDate))->modify('+1 day');
        if ($to <= $from) {
            return ['years' => 0, 'months' => 0, 'days' => 0];
        }
        $d = $from->diff($to);

        return ['years' => $d->y, 'months' => $d->m, 'days' => $d->d];
    }

    /** 34y 5m -> 34; 34y 6m 0d -> 34; 34y 6m 1d -> 35; 34y 7m -> 35. */
    public static function gratuityYears(int $years, int $months, int $days): int
    {
        return ($months > 6 || ($months === 6 && $days > 0)) ? $years + 1 : $years;
    }

    /** @return array{amount: int, capped: bool} whole rupees */
    public static function gratuity(float $basic, float $daAmount, int $years): array
    {
        $monthly = (int) round(Money::roundMoney($basic) + Money::roundMoney($daAmount));
        $amount = Money::divRoundHalfUp(max(0, $monthly) * 15 * max(0, $years), 26);

        return $amount > self::GRATUITY_CEILING
            ? ['amount' => self::GRATUITY_CEILING, 'capped' => true]
            : ['amount' => $amount, 'capped' => false];
    }

    /** (Basic + DA) / 30 x days, days capped at 300; rounded once to the paisa. */
    public static function leaveEncashment(float $basic, float $daAmount, float $earnedLeaveDays): float
    {
        $days = min(max(0.0, $earnedLeaveDays), (float) self::MAX_EARNED_LEAVE_DAYS);
        $monthlyPaise = (int) round((Money::roundMoney($basic) + Money::roundMoney($daAmount)) * 100);
        $dayHundredths = (int) round($days * 100);

        return Money::divRoundHalfUp($monthlyPaise * $dayHundredths, 30 * 100) / 100;
    }

    /** Values the user may type over the calculation in the deactivate dialog (request / stored key => label). */
    public const EDITABLE = [
        'service_years' => 'Service years',
        'service_months' => 'Service months',
        'service_days' => 'Service days',
        'gratuity_years' => 'Years for gratuity',
        'last_basic' => 'Last Basic',
        'da_amount' => 'DA',
        'gratuity_amount' => 'Gratuity',
        'leave_encashment_amount' => 'Leave encashment',
    ];

    /**
     * Gratuity and leave encashment for an employee leaving on $deactivationDate, from the master being deactivated.
     *
     * $overrides holds values the user typed over the calculation (keys of EDITABLE). A typed value is used as it is
     * and everything that depends on it is recalculated from it, unless that was typed too:
     * service -> years for gratuity -> gratuity; Basic -> DA -> gratuity and leave encashment.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function calculate(HrmsPayrollMaster $master, string $deactivationDate, float $earnedLeaveDays, array $overrides = []): array
    {
        $auto = $this->calculateFromMaster($master, $deactivationDate, $earnedLeaveDays);
        $o = array_filter(
            array_intersect_key($overrides, self::EDITABLE),
            static fn ($v) => $v !== null && $v !== '' && is_numeric($v),
        );
        if ($o === []) {
            return $auto + ['editedFields' => [], 'auto' => self::autoValues($auto), 'gratuityAboveCeiling' => false];
        }

        $sy = isset($o['service_years']) ? (int) $o['service_years'] : $auto['serviceYears'];
        $sm = isset($o['service_months']) ? (int) $o['service_months'] : $auto['serviceMonths'];
        $sd = isset($o['service_days']) ? (int) $o['service_days'] : $auto['serviceDays'];
        $years = isset($o['gratuity_years']) ? (int) $o['gratuity_years'] : self::gratuityYears($sy, $sm, $sd);
        $basic = isset($o['last_basic']) ? Money::roundMoney((float) $o['last_basic']) : $auto['lastBasic'];
        $da = isset($o['da_amount']) ? Money::roundMoney((float) $o['da_amount']) : Money::percentOf($basic, (float) $auto['daPercent']);
        $formula = self::gratuity($basic, $da, $years);
        $gratuity = isset($o['gratuity_amount']) ? (int) round((float) $o['gratuity_amount']) : $formula['amount'];
        $encashment = isset($o['leave_encashment_amount'])
            ? round((float) $o['leave_encashment_amount'], 2)
            : self::leaveEncashment($basic, $da, $earnedLeaveDays);

        $result = array_merge($auto, [
            'serviceYears' => $sy,
            'serviceMonths' => $sm,
            'serviceDays' => $sd,
            'gratuityYears' => $years,
            'lastBasic' => $basic,
            'daAmount' => $da,
            'basicPlusDa' => $basic + $da,
            'gratuityAmount' => $gratuity,
            'gratuityCapped' => ! isset($o['gratuity_amount']) && $formula['capped'],
            'leaveEncashmentAmount' => $encashment,
        ]);
        // Recorded as edited: typed values that differ from the plain calculation.
        $camel = static fn (string $k): string => lcfirst(str_replace('_', '', ucwords($k, '_')));
        $edited = array_values(array_filter(
            array_keys($o),
            static fn (string $k) => abs((float) $result[$camel($k)] - (float) $auto[$camel($k)]) >= 0.005,
        ));

        return $result + [
            'editedFields' => $edited,
            'auto' => self::autoValues($auto),
            'gratuityAboveCeiling' => $gratuity > self::GRATUITY_CEILING,
        ];
    }

    /** @param array<string, mixed> $calc @return array<string, mixed> the plain calculation, for "calculated: ..." hints */
    private static function autoValues(array $calc): array
    {
        return array_intersect_key($calc, array_flip([
            'serviceYears', 'serviceMonths', 'serviceDays', 'gratuityYears', 'lastBasic', 'daAmount', 'gratuityAmount', 'leaveEncashmentAmount',
        ]));
    }

    /** @return array<string, mixed> */
    private function calculateFromMaster(HrmsPayrollMaster $master, string $deactivationDate, float $earnedLeaveDays): array
    {
        $userId = (string) ($master->employee_user_id ?? $master->user_id ?? '');
        $user = $userId !== '' ? HrmsUser::find($userId) : null;
        $employee = $userId !== '' ? HrmsEmployee::where('user_id', $userId)->first() : null;
        $doj = $user?->date_of_joining?->format('Y-m-d')
            ?? $employee?->date_of_joining?->format('Y-m-d')
            ?? $master->date_of_joining?->format('Y-m-d');
        if ($doj === null) {
            throw ValidationException::withMessages(['deactivation_date' => 'Enter the date of joining in Payroll Master first: gratuity needs the length of service.']);
        }
        if ($deactivationDate < $doj) {
            throw ValidationException::withMessages(['deactivation_date' => 'The deactivation date cannot be before the date of joining ('.date('d-m-Y', strtotime($doj)).').']);
        }
        if ($earnedLeaveDays < 0 || $earnedLeaveDays > self::MAX_EARNED_LEAVE_DAYS) {
            throw ValidationException::withMessages(['earned_leave_days' => 'Earned leave at credit must be between 0 and '.self::MAX_EARNED_LEAVE_DAYS.' days.']);
        }

        $basic = Money::roundMoney((float) ($master->gross_basic_pay ?? $master->gross_basic ?? 0));
        $daPercent = (float) ($master->da_percent ?? 0);
        $da = Money::percentOf($basic, $daPercent);
        $service = self::serviceLength($doj, $deactivationDate);
        $years = self::gratuityYears($service['years'], $service['months'], $service['days']);
        $gratuity = self::gratuity($basic, $da, $years);

        return [
            'employeeUserId' => $userId,
            'payrollMasterId' => (string) $master->id,
            'employeeCode' => $master->employee_code,
            'employeeName' => $master->name ?? $user?->name,
            'designation' => $master->designation,
            'dateOfJoining' => $doj,
            'deactivationDate' => $deactivationDate,
            'serviceYears' => $service['years'],
            'serviceMonths' => $service['months'],
            'serviceDays' => $service['days'],
            'gratuityYears' => $years,
            'lastBasic' => $basic,
            'daPercent' => $daPercent,
            'daAmount' => $da,
            'basicPlusDa' => $basic + $da,
            'gratuityAmount' => $gratuity['amount'],
            'gratuityCapped' => $gratuity['capped'],
            'gratuityCeiling' => self::GRATUITY_CEILING,
            'earnedLeaveDays' => round($earnedLeaveDays, 2),
            'leaveEncashmentAmount' => self::leaveEncashment($basic, $da, $earnedLeaveDays),
        ];
    }

    /**
     * Saves the calculation (one row per employee per deactivation date; recalculating the same date replaces it).
     *
     * @param  array<string, mixed>  $calc  from calculate()
     */
    public function record(string $companyId, array $calc, string $reason, ?string $actorId): void
    {
        $key = [
            'company_id' => $companyId,
            'employee_user_id' => $calc['employeeUserId'],
            'deactivation_date' => $calc['deactivationDate'],
        ];
        $values = [
            'payroll_master_id' => $calc['payrollMasterId'],
            'employee_code' => $calc['employeeCode'],
            'employee_name' => $calc['employeeName'],
            'designation' => $calc['designation'],
            'date_of_joining' => $calc['dateOfJoining'],
            'reason' => in_array($reason, self::REASONS, true) ? $reason : 'retirement',
            'service_years' => $calc['serviceYears'],
            'service_months' => $calc['serviceMonths'],
            'service_days' => $calc['serviceDays'],
            'gratuity_years' => $calc['gratuityYears'],
            'last_basic' => $calc['lastBasic'],
            'da_percent' => $calc['daPercent'],
            'da_amount' => $calc['daAmount'],
            'gratuity_amount' => $calc['gratuityAmount'],
            'gratuity_capped' => $calc['gratuityCapped'],
            'earned_leave_days' => $calc['earnedLeaveDays'],
            'leave_encashment_amount' => $calc['leaveEncashmentAmount'],
            'edited_fields' => ($calc['editedFields'] ?? []) === [] ? null : json_encode(array_values($calc['editedFields'])),
            'updated_by' => $actorId,
            'updated_at' => now(),
        ];
        $existing = DB::table(self::TABLE)->where($key)->value('id');
        if ($existing) {
            DB::table(self::TABLE)->where('id', $existing)->update($values);

            return;
        }
        DB::table(self::TABLE)->insert($key + $values + [
            'id' => (string) Str::uuid(),
            'created_by' => $actorId,
            'created_at' => now(),
        ]);
    }

    /**
     * The master was set back to Active: clear the leaving date that the deactivation set (only when it matches a
     * recorded deactivation, so a leaving date entered elsewhere is left alone) and remove that record.
     */
    public function undoOnReactivation(HrmsPayrollMaster $master): void
    {
        $userId = (string) ($master->employee_user_id ?? $master->user_id ?? '');
        if ($userId === '') {
            return;
        }
        $leaving = HrmsUser::where('id', $userId)->value('date_of_leaving');
        if ($leaving === null) {
            return;
        }
        $date = substr((string) $leaving, 0, 10);
        $record = DB::table(self::TABLE)->where('company_id', (string) $master->company_id)
            ->where('employee_user_id', $userId)->whereDate('deactivation_date', $date)->value('id');
        if (! $record) {
            return;
        }
        HrmsUser::where('id', $userId)->update(['date_of_leaving' => null]);
        HrmsEmployee::where('user_id', $userId)->whereDate('date_of_leaving', $date)->update(['date_of_leaving' => null]);
        DB::table(self::TABLE)->where('id', $record)->delete();
    }

    /** Latest recorded benefits of one employee (shown in Payroll Master), or null. */
    public function latestForEmployee(string $companyId, string $employeeUserId): ?object
    {
        return DB::table(self::TABLE)
            ->where('company_id', $companyId)
            ->where('employee_user_id', $employeeUserId)
            ->orderByDesc('deactivation_date')
            ->first();
    }

    /** Latest recorded benefits for one Payroll Master row (by master id, else by its employee), or null. */
    public function latestForMaster(string $companyId, HrmsPayrollMaster $master): ?object
    {
        $row = DB::table(self::TABLE)
            ->where('company_id', $companyId)
            ->where('payroll_master_id', (string) $master->id)
            ->orderByDesc('deactivation_date')
            ->first();
        if ($row !== null) {
            return $row;
        }
        $userId = (string) ($master->employee_user_id ?? $master->user_id ?? '');

        return $userId === '' ? null : $this->latestForEmployee($companyId, $userId);
    }

    /** @return list<object> employees whose deactivation date falls in the month, by employee code */
    public function rowsForMonth(string $companyId, int $year, int $month): array
    {
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to = date('Y-m-t', strtotime($from));

        $rows = DB::table(self::TABLE)
            ->where('company_id', $companyId)
            ->whereBetween('deactivation_date', [$from, $to])
            ->get()
            ->all();
        usort($rows, fn ($a, $b) => strnatcasecmp((string) $a->employee_code, (string) $b->employee_code));

        return $rows;
    }

    /** Gratuity tab (A..N). */
    public const GRATUITY_COLUMNS = [
        'Sl. No.', 'Emp Code', 'Employee Name', 'Designation', 'Date of Joining', 'Deactivation Date', 'Reason',
        'Service (Y-M-D)', 'Years for Gratuity', 'Last Basic', 'DA %', 'DA', 'Basic + DA', 'Gratuity',
    ];

    /** Leave Encashment tab (A..M). */
    public const LEAVE_COLUMNS = [
        'Sl. No.', 'Emp Code', 'Employee Name', 'Designation', 'Date of Joining', 'Deactivation Date', 'Reason',
        'Last Basic', 'DA %', 'DA', 'Basic + DA', 'Earned Leave Days', 'Leave Encashment',
    ];

    /** Stored edited_fields JSON -> "Years for gratuity, Gratuity" (empty when nothing was typed over). */
    public static function editedLabels(mixed $json): string
    {
        $keys = is_string($json) ? (json_decode($json, true) ?: []) : (is_array($json) ? $json : []);

        return implode(', ', array_map(static fn ($k) => self::EDITABLE[$k] ?? (string) $k, $keys));
    }

    /**
     * Two tabs: Gratuity and Leave Encashment. Every cell is a plain value (no formulas, no formula text).
     *
     * @param  list<object>  $rows
     */
    public function buildWorkbook(array $rows, int $year, int $month): Spreadsheet
    {
        $monthLabel = date('F Y', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $wb = new Spreadsheet;

        $gratuity = $wb->getActiveSheet()->setTitle('Gratuity');
        $this->fillTab($gratuity, 'Gratuity - '.$monthLabel, self::GRATUITY_COLUMNS, $rows, function (object $r): array {
            return [
                'H' => sprintf('%dy %dm %dd', $r->service_years, $r->service_months, $r->service_days),
                'I' => (int) $r->gratuity_years,
                'J' => (float) $r->last_basic,
                'K' => (float) $r->da_percent / 100,
                'L' => (float) $r->da_amount,
                'M' => (float) $r->last_basic + (float) $r->da_amount,
                'N' => (int) $r->gratuity_amount,
            ];
        }, ['N'], [
            'J:N' => SpreadsheetLayout::FORMAT_INTEGER,
        ], 'K');

        $leave = $wb->createSheet()->setTitle('Leave Encashment');
        $this->fillTab($leave, 'Leave Encashment - '.$monthLabel, self::LEAVE_COLUMNS, $rows, function (object $r): array {
            return [
                'H' => (float) $r->last_basic,
                'I' => (float) $r->da_percent / 100,
                'J' => (float) $r->da_amount,
                'K' => (float) $r->last_basic + (float) $r->da_amount,
                'L' => (float) $r->earned_leave_days,
                'M' => round((float) $r->leave_encashment_amount, 2),
            ];
        }, ['M'], [
            'H:K' => SpreadsheetLayout::FORMAT_INTEGER,
            'L:L' => '0.##',
            'M:M' => '#,##0.00',   // leave encashment keeps paise
        ], 'I');

        $wb->setActiveSheetIndex(0);

        return $wb;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<object>  $rows
     * @param  callable(object): array<string, mixed>  $tabValues  values from column H on, keyed by column letter
     * @param  list<string>  $totalColumns
     * @param  array<string, string>  $formats  "J:N" => number format
     */
    private function fillTab(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws,
        string $title,
        array $columns,
        array $rows,
        callable $tabValues,
        array $totalColumns,
        array $formats,
        string $percentColumn,
    ): void {
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($columns));
        $ws->setCellValue('A1', $title);
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $header = 3;
        foreach ($columns as $i => $label) {
            $ws->setCellValue([$i + 1, $header], $label);
        }

        $line = $header + 1;
        $totals = array_fill_keys($totalColumns, 0.0);
        foreach ($rows as $n => $r) {
            $ws->setCellValue("A{$line}", $n + 1);
            $ws->setCellValueExplicit("B{$line}", (string) $r->employee_code, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ws->setCellValue("C{$line}", (string) $r->employee_name);
            $ws->setCellValue("D{$line}", (string) ($r->designation ?? ''));
            $ws->setCellValue("E{$line}", $r->date_of_joining);
            $ws->setCellValue("F{$line}", $r->deactivation_date);
            $ws->setCellValue("G{$line}", ucfirst((string) $r->reason));
            foreach ($tabValues($r) as $col => $value) {
                $ws->setCellValue("{$col}{$line}", $value);
                if (array_key_exists($col, $totals)) {
                    $totals[$col] += (float) $value;
                }
            }
            $line++;
        }
        if ($rows !== []) {
            $ws->setCellValue("A{$line}", 'Total');
            foreach ($totals as $col => $sum) {
                $ws->setCellValue("{$col}{$line}", round($sum, 2));
            }
            $ws->getStyle("A{$line}:{$last}{$line}")->getFont()->setBold(true);
        } else {
            $ws->setCellValue("A{$line}", 'No employee was deactivated in this month.');
        }
        foreach ($formats as $range => $format) {
            [$from, $to] = explode(':', $range);
            $ws->getStyle($from.($header + 1).":{$to}{$line}")->getNumberFormat()->setFormatCode($format);
        }

        SpreadsheetLayout::finish($ws, [
            'header_row' => $header,
            'freeze' => 'D'.($header + 1),
            'date_columns' => ['E' => SpreadsheetLayout::FORMAT_DATE, 'F' => SpreadsheetLayout::FORMAT_DATE],
            'text_columns' => ['B'],
            'percent_columns' => [$percentColumn],
            'landscape' => true,
            'fit_width' => true,
        ]);
    }
}

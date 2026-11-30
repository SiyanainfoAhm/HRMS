<?php

namespace Tests\Database;

use App\Http\Controllers\Api\V1\PayrollController;
use App\Models\HrmsGovernmentMonthlyPayroll;
use App\Models\HrmsMonthlyPayrollAudit;
use App\Models\HrmsUser;
use App\Services\PayrollAmendmentService;
use Illuminate\Support\Facades\DB;

/**
 * An amendment that adds HPL / EOL leave saves the leave lines and adjustments with the cut pay, as Generate does.
 * Before this, the amended row kept the original run's empty list: Run Payroll showed "No leave this month" while
 * Basic / DA / HRA / Medical already had the EOL taken off and the audit showed EOL Days 0 -> 2.
 */
final class AmendLeaveLinesTest extends DatabaseTestCase
{
    private function octoberRow(): HrmsGovernmentMonthlyPayroll
    {
        return HrmsGovernmentMonthlyPayroll::query()
            ->where('payroll_period_id', $this->world->periods['oct'])
            ->where('employee_user_id', $this->world->employees[1]['id'])
            ->firstOrFail();
    }

    /** @param array<string, mixed> $gm */
    private function amend(HrmsGovernmentMonthlyPayroll $row, array $gm, string $reason = 'EOL 2 days missed'): void
    {
        $actor = HrmsUser::query()->findOrFail($this->world->adminId);
        app(PayrollAmendmentService::class)->amendGeneratedRows($actor, $reason, [[
            'monthlyPayrollId' => (string) $row->id,
            'payDays' => 31,
            'governmentMonthly' => $gm,
        ]]);
    }

    public function test_amended_eol_saves_the_lines_and_adjustment_and_audits_them(): void
    {
        $row = $this->octoberRow();
        DB::table('cirt_monthly_payroll')->where('id', $row->id)->update(['leave_lines' => '[]']);

        $this->amend($row, [
            'eolDays' => 2,
            'eolAdjustment' => 7612,
            'hplAdjustment' => 0,
            'leaveLines' => [['type' => 'EOL', 'month' => 10, 'year' => 2026, 'days' => 2, 'daysInMonth' => 31]],
            'basicPaid' => 71565,
        ]);

        $saved = DB::table('cirt_monthly_payroll')->where('id', $row->id)->first();
        $this->assertSame(2, (int) $saved->eol_days);
        $lines = json_decode((string) $saved->leave_lines, true);
        $this->assertSame([['type' => 'EOL', 'month' => 10, 'year' => 2026, 'days' => 2, 'daysInMonth' => 31]], $lines);
        $this->assertEquals(7612, (float) $saved->eol_adjustment);

        $audit = HrmsMonthlyPayrollAudit::query()->where('monthly_payroll_id', $row->id)->latest('created_at')->firstOrFail();
        $byField = collect($audit->changed_fields)->keyBy('field');
        $this->assertSame('Leave Lines', $byField['leaveLines']['label'] ?? null);
        $this->assertNull($byField['leaveLines']['before']);
        $this->assertSame('EOL 2 days (Oct 2026)', $byField['leaveLines']['after']);
    }

    public function test_an_amendment_that_does_not_send_lines_keeps_the_saved_ones(): void
    {
        $row = $this->octoberRow();
        $stored = json_encode([['type' => 'HPL', 'month' => 9, 'year' => 2026, 'days' => 3]]);
        DB::table('cirt_monthly_payroll')->where('id', $row->id)->update(['leave_lines' => $stored, 'hpl_days' => 3, 'hpl_adjustment' => 1500]);

        $this->amend($row->fresh(), ['deductions' => ['water' => 400], 'hplDays' => 3], 'Water missed');

        $saved = DB::table('cirt_monthly_payroll')->where('id', $row->id)->first();
        $this->assertSame($stored, $saved->leave_lines);
        $this->assertEquals(1500, (float) $saved->hpl_adjustment);
        $this->assertEquals(400, (float) $saved->water_amount);
    }

    public function test_an_empty_saved_list_with_leave_days_is_not_shown_as_no_leave(): void
    {
        $row = $this->octoberRow();
        $read = new \ReflectionMethod(PayrollController::class, 'savedLeaveLines');
        $controller = app(PayrollController::class);

        // Amended before the fix: empty list kept, EOL days saved. Null lets the screen build the line from eolDays.
        $row->forceFill(['leave_lines' => '[]', 'eol_days' => 2, 'hpl_days' => 0]);
        $this->assertNull($read->invoke($controller, $row));

        // A row with no leave keeps its empty list.
        $row->forceFill(['leave_lines' => '[]', 'eol_days' => 0, 'hpl_days' => 0]);
        $this->assertSame([], $read->invoke($controller, $row));

        $row->forceFill(['leave_lines' => json_encode([['type' => 'EOL', 'month' => 10, 'year' => 2026, 'days' => 2]]), 'eol_days' => 2]);
        $this->assertSame([['type' => 'EOL', 'month' => 10, 'year' => 2026, 'days' => 2]], $read->invoke($controller, $row));
    }
}

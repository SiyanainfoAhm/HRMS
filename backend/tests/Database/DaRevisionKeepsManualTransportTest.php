<?php

namespace Tests\Database;

use App\Services\PayrollMasterService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * A Settings DA change (from a date onwards, or for a past period) recalculates every employee's transport DA, but a
 * transport that was entered by hand (a director's transport set to 0) must stay as entered, and Settings is told.
 */
final class DaRevisionKeepsManualTransportTest extends DatabaseTestCase
{
    private function current(string $code): object
    {
        return DB::table('cirt_payroll_master')->whereNull('effective_to')
            ->where('company_id', $this->world->company)->where('employee_code', $code)->first();
    }

    private function zeroTransport(string $code): void
    {
        DB::table('cirt_payroll_master')->whereNull('effective_to')->where('company_id', $this->world->company)
            ->where('employee_code', $code)->update(['transport_base' => 0, 'transport_da' => 0, 'transport_total' => 0]);
    }

    public function test_onwards_revision_keeps_hand_entered_transport_and_reports_it(): void
    {
        $svc = app(PayrollMasterService::class);
        // Bring every master to its slab values first (TestWorld seeds a bare 3600 base that is not the slab).
        DB::table('cirt_payroll_master')->where('company_id', $this->world->company)
            ->update(['transport_base' => null, 'transport_da' => null, 'transport_total' => null]);
        $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 60, 30, '2026-04-01', null, $this->world->adminId);
        $this->zeroTransport('T1');
        $t2Before = $this->current('T2');

        $r = $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 66, 30, '2027-01-01', null, $this->world->adminId);
        $this->assertSame([], $r['errors']);
        $this->assertSame(['T1 · Test Employee A (transport)'], $r['keptManual']);

        $t1 = $this->current('T1');
        $this->assertEqualsWithDelta(66, (float) $t1->da_percent, 0.001);
        $this->assertEquals([0.0, 0.0, 0.0], [(float) $t1->transport_base, (float) $t1->transport_da, (float) $t1->transport_total], 'transport stays 0');
        $this->assertEqualsWithDelta(43100 + Money::percentOf(43100, 66) + Money::percentOf(43100, 30) + 3000, (float) $t1->total_earnings, 0.001, 'no transport in total earnings');

        // Everyone else: same base, transport DA follows the new DA.
        $t2 = $this->current('T2');
        $this->assertEquals((float) $t2Before->transport_base, (float) $t2->transport_base);
        $this->assertGreaterThan(0, (float) $t2->transport_base);
        $this->assertEqualsWithDelta(Money::percentOf((float) $t2->transport_base, 66), (float) $t2->transport_da, 0.001);
        $this->assertEqualsWithDelta((float) $t2->transport_base + (float) $t2->transport_da, (float) $t2->transport_total, 0.001);
    }

    public function test_da_arrears_give_no_transport_arrear_for_months_paid_without_transport(): void
    {
        // Aug-Oct 2026 are generated at 63% in TestWorld; DA goes to 66% from 1 Aug -> arrears when November is run.
        \Illuminate\Support\Facades\Cache::forever('cirt.default_company_id', $this->world->company);
        $request = \Illuminate\Http\Request::create('/api/v1/company/me', 'PUT', [
            'default_da_percent' => 66, 'default_hra_percent' => 30, 'payroll_revision_effective_from' => '2026-08-01',
        ]);
        $request->setUserResolver(fn () => \App\Models\HrmsUser::query()->findOrFail($this->world->adminId));
        $res = app(\App\Http\Controllers\Api\V1\CompanyController::class)->updateMe($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        DB::table('cirt_monthly_payroll')->where('employee_user_id', $this->world->employees[0]['id'])
            ->update(['transport_actual' => 0, 'transport_paid' => 0]); // T1 paid no transport

        $totals = app(\App\Services\PayrollArrearService::class)->previewArrearsForRun($this->world->company, 2026, 11)['employeeTotals'];
        $t1 = $totals[$this->world->employees[0]['id']] ?? null;
        $t2 = $totals[$this->world->employees[1]['id']] ?? null;
        $this->assertNotNull($t1, 'T1 still gets DA arrears');
        $this->assertGreaterThan(0, (float) $t1['daArrear']);
        $this->assertEquals(0.0, (float) $t1['transportArrear'], 'no transport arrear for months without transport');
        $this->assertGreaterThan(0, (float) $t2['transportArrear'], 'others still get transport arrears');
    }

    public function test_past_period_keeps_hand_entered_transport(): void
    {
        $svc = app(PayrollMasterService::class);
        $this->zeroTransport('T1'); // before the DA history is built: every version of T1 has transport 0
        $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 60, 30, '2026-01-01', null, $this->world->adminId);
        $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 63, 30, '2026-07-01', null, $this->world->adminId);

        $r = $svc->applyInstituteDaForPastPeriod($this->world->company, 58, '2026-04-01', '2026-05-31', null, $this->world->adminId);
        $this->assertContains('T1 · Test Employee A (transport)', $r['keptManual']);

        $may = $svc->getPayrollMasterForDate($this->world->company, $this->world->employees[0]['id'], '2026-05-15');
        $this->assertEqualsWithDelta(58, (float) $may->da_percent, 0.001);
        $this->assertEquals(0.0, (float) $may->transport_total, 'May version keeps transport 0');
        $t1 = $this->current('T1');
        $this->assertEquals(0.0, (float) $t1->transport_total, 'current row keeps transport 0');

        $mayT2 = $svc->getPayrollMasterForDate($this->world->company, $this->world->employees[1]['id'], '2026-05-15');
        $this->assertEqualsWithDelta(Money::percentOf((float) $mayT2->transport_base, 58), (float) $mayT2->transport_da, 0.001, 'others follow 58%');
    }
}

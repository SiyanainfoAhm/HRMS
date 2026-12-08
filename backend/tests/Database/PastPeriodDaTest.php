<?php

namespace Tests\Database;

use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Models\HrmsUser;
use App\Services\PayrollMasterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * DA for a past period ("60% from 01-04-2026 to 30-06-2026"): the months in the period run at that DA, every other
 * month (December included) keeps the current DA, and the institute default stays. Also the live situation (current
 * masters at 63% effective 01-07-2026 whose older 60% versions were archived as never-effective) and the repair of
 * a test database where 60% was saved "from 1 April onwards".
 */
final class PastPeriodDaTest extends DatabaseTestCase
{
    private function admin(): HrmsUser
    {
        return HrmsUser::query()->findOrFail($this->world->adminId);
    }

    /** DA % per employee code that Run Payroll uses for the month. */
    private function daFor(int $year, int $month): array
    {
        $request = Request::create('/api/v1/payroll/run', 'GET', ['year' => $year, 'month' => $month, 'runDay' => 28, 'all' => 1]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(PayrollController::class)->runPreview($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $out = [];
        foreach ($res->getData(true)["preview"]["rows"] as $r) {
            if (! isset($r["daPercent"])) $this->fail("no daPercent: ".json_encode(array_slice($r, 0, 12)));
            $out[(string) $r["employeeCode"]] = (float) $r["daPercent"];
        }

        return $out;
    }

    private function saveSettings(array $body): \Illuminate\Http\JsonResponse
    {
        Cache::forever('cirt.default_company_id', $this->world->company);
        $request = Request::create('/api/v1/company/me', 'PUT', $body);
        $request->setUserResolver(fn () => $this->admin());

        return app(CompanyController::class)->updateMe($request);
    }

    private function assertAll(float $da, array $byCode, string $msg): void
    {
        $this->assertNotEmpty($byCode);
        foreach ($byCode as $code => $v) $this->assertEqualsWithDelta($da, $v, 0.001, "{$msg} ({$code})");
    }

    public function test_past_period_from_settings_changes_only_those_months(): void
    {
        $this->assertAll(63, $this->daFor(2026, 5), 'before');
        $res = $this->saveSettings([
            'default_da_percent' => 60, 'default_hra_percent' => 30,
            'payroll_revision_effective_from' => '2026-04-01', 'payroll_revision_effective_to' => '2026-06-30',
        ]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame(count($this->world->employees), $res->getData(true)['payroll_revision']['revised']);

        $this->assertAll(63, $this->daFor(2026, 3), 'March: before the period');
        foreach ([4, 5, 6] as $m) $this->assertAll(60, $this->daFor(2026, $m), "month {$m}: in the period");
        $this->assertAll(63, $this->daFor(2026, 7), 'July: after the period');
        $this->assertAll(63, $this->daFor(2026, 12), 'December: current DA');
        $this->assertEquals(63.0, (float) DB::table('cirt_institute')->where('id', $this->world->company)->value('default_da_percent'), 'institute default unchanged');
        $this->assertEqualsWithDelta(63, (float) DB::table('cirt_payroll_master')->whereNull('effective_to')->where('company_id', $this->world->company)->value('da_percent'), 0.001, 'current rows keep 63%');
        $this->assertSame(0, DB::table('cirt_da_revision_events')->where('company_id', $this->world->company)->where('effective_from', '2026-04-01')->count(), 'no arrears event');

        // The period's versions carry the recalculated DA amount, not just the percent.
        $v = app(PayrollMasterService::class)->getPayrollMasterForDate($this->world->company, $this->world->employees[0]['id'], '2026-05-15');
        $this->assertEqualsWithDelta(60, (float) $v->da_percent, 0.001);
        $this->assertEqualsWithDelta(round(43100 * 0.60), (float) $v->da_amount, 1, 'DA amount follows 60%');

        // Saving the same period again changes nothing further (still 60 inside, 63 outside).
        $this->saveSettings(['default_da_percent' => 60, 'payroll_revision_effective_from' => '2026-04-01', 'payroll_revision_effective_to' => '2026-06-30']);
        $this->assertAll(60, $this->daFor(2026, 5), 'repeat: May');
        $this->assertAll(63, $this->daFor(2026, 3), 'repeat: March');
        $this->assertAll(63, $this->daFor(2026, 12), 'repeat: December');
    }

    public function test_custom_cpf_fixed_zero_also_applies_in_months_of_an_older_version(): void
    {
        // 082 Devendra Singh on live: Custom CPF, fixed 0. Months of the 60% period use a history version, which
        // has no CPF columns; they used to fall back to the institute CPF.
        $t1 = $this->world->employees[0];
        DB::table('cirt_payroll_master')->where('id', $t1['master'])
            ->update(['cpf_use_company_settings' => false, 'cpf_calculation_mode' => 'fixed_amount', 'cpf_fixed_amount' => 0]);
        $res = $this->saveSettings(['default_da_percent' => 60, 'payroll_revision_effective_from' => '2026-04-01', 'payroll_revision_effective_to' => '2026-06-30']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        $cpf = function (int $month): array {
            $request = Request::create('/api/v1/payroll/run', 'GET', ['year' => 2026, 'month' => $month, 'runDay' => 28, 'all' => 1]);
            $request->setUserResolver(fn () => $this->admin());
            $out = [];
            foreach (app(PayrollController::class)->runPreview($request)->getData(true)['preview']['rows'] as $r) {
                $out[(string) $r['employeeCode']] = [(float) $r['daPercent'], $r['govRecalc']['cpfConfig']['cpfCalculationMode'], (float) $r['govRecalc']['cpfConfig']['cpfFixedAmount']];
            }

            return $out;
        };
        foreach ([5, 12] as $month) {
            $rows = $cpf($month);
            $this->assertSame([$month === 5 ? 60.0 : 63.0, 'fixed_amount', 0.0], $rows[$t1['code']], "T1 month {$month}: custom CPF fixed 0");
            $this->assertSame('percentage', $rows[$this->world->employees[1]['code']][1], "T2 month {$month}: institute CPF as before");
        }
    }

    public function test_live_shape_current_63_from_july_with_never_effective_60_rows(): void
    {
        // Live: masters at 63% effective 01-07-2026; the 60% versions were archived "from Aug 2 to Jun 30" (superseded).
        DB::table('cirt_payroll_master')->where('company_id', $this->world->company)->whereNull('effective_to')
            ->update(['effective_from' => '2026-07-01', 'effective_start_date' => '2026-07-01']);
        $this->assertAll(63, $this->daFor(2026, 5), 'today: May falls back to the current 63% (the bug)');

        $res = $this->saveSettings(['default_da_percent' => 60, 'payroll_revision_effective_from' => '2026-04-01', 'payroll_revision_effective_to' => '2026-06-30']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        foreach ([4, 5, 6] as $m) $this->assertAll(60, $this->daFor(2026, $m), "month {$m}");
        foreach ([7, 11, 12] as $m) $this->assertAll(63, $this->daFor(2026, $m), "month {$m}"); // Aug-Oct are generated in TestWorld
        $this->assertSame('2026-07-01', substr((string) DB::table('cirt_payroll_master')->whereNull('effective_to')->where('company_id', $this->world->company)->value('effective_from'), 0, 10), 'current rows untouched');
    }

    public function test_repair_of_60_saved_from_april_onwards(): void
    {
        // What happened on the test server: 60% saved "from 1 April" with no end date -> December at 60%.
        $svc = app(PayrollMasterService::class);
        $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 60, 30, '2026-04-01', null, $this->world->adminId);
        $this->assertAll(60, $this->daFor(2026, 12), 'the reported problem');

        // Repair in Settings: DA 63% from 1 July (no end date) = from then onwards.
        $svc->applyInstituteDaHraRevisionToPayrollMasters($this->world->company, 63, 30, '2026-07-01', null, $this->world->adminId);
        foreach ([4, 5, 6] as $m) $this->assertAll(60, $this->daFor(2026, $m), "month {$m}");
        foreach ([7, 12] as $m) $this->assertAll(63, $this->daFor(2026, $m), "month {$m}");
    }

    public function test_a_period_touching_a_generated_month_is_refused(): void
    {
        // TestWorld has August, September and October 2026 generated.
        $historyBefore = DB::table('cirt_payroll_master_history')->where('company_id', $this->world->company)->count();
        $res = $this->saveSettings(['default_da_percent' => 60, 'payroll_revision_effective_from' => '2026-06-01', 'payroll_revision_effective_to' => '2026-08-31']);
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('Aug 2026', (string) $res->getData(true)['error']);
        $this->assertSame($historyBefore, DB::table('cirt_payroll_master_history')->where('company_id', $this->world->company)->count(), 'nothing written');
        $this->assertAll(63, $this->daFor(2026, 6), 'June unchanged');

        $hra = $this->saveSettings(['default_da_percent' => 60, 'default_hra_percent' => 27, 'payroll_revision_effective_from' => '2026-04-01', 'payroll_revision_effective_to' => '2026-06-30']);
        $this->assertSame(422, $hra->getStatusCode(), 'past period is DA only');
    }
}

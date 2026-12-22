<?php

namespace Tests\Database;

use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\PayrollMasterController;
use App\Http\Controllers\Api\V1\PostPayrollDownloadController;
use App\Models\HrmsUser;
use App\Services\AuthService;
use App\Services\RetirementBenefitService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Deactivation with a date in Payroll Master: gratuity + leave encashment recorded, the employee stays in Run Payroll
 * for that month with pay days up to the date and drops out the month after, the Post-payroll "Gratuity & Leave
 * Encashment" Excel lists them; plus login with the employee code.
 */
final class RetirementBenefitsTest extends DatabaseTestCase
{
    private function admin(): HrmsUser
    {
        return HrmsUser::query()->findOrFail($this->world->adminId);
    }

    private function emp(string $code): array
    {
        foreach ($this->world->employees as $e) {
            if ($e['code'] === $code) return $e;
        }
        $this->fail("No test employee {$code}");
    }

    private function call(string $method, string $uri, string $verb, array $params, mixed ...$args)
    {
        $request = Request::create($uri, $verb, $params);
        $request->setUserResolver(fn () => $this->admin());
        $controller = match ($method) {
            'deactivate', 'retirementBenefitPreview', 'retirementBenefitDownload' => app(PayrollMasterController::class),
            'runPreview' => app(PayrollController::class),
            'download' => app(PostPayrollDownloadController::class),
        };

        return $controller->{$method}($request, ...$args);
    }

    /** Run Payroll rows (code => row) for a month, run day 31. */
    private function runRows(int $year, int $month): array
    {
        $res = $this->call('runPreview', '/api/v1/payroll/run', 'GET', ['year' => $year, 'month' => $month, 'runDay' => 31, 'all' => 1]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $out = [];
        foreach ($res->getData(true)['preview']['rows'] as $r) $out[(string) $r['employeeCode']] = $r;

        return $out;
    }

    private function deactivate(string $code, array $body): \Illuminate\Http\JsonResponse
    {
        return $this->call('deactivate', '/api/v1/payroll/master/x/deactivate', 'POST', $body, $this->emp($code)['master']);
    }

    public function test_preview_calculates_without_saving(): void
    {
        // T2: Basic 76,500, DA 63% = 48,195, joined 01-01-2020; leaving 15-12-2026 = 6 y 11 m 15 d -> 7 years.
        $res = $this->call('retirementBenefitPreview', '/x', 'GET', ['deactivation_date' => '2026-12-15', 'earned_leave_days' => 120], $this->emp('T2')['master']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $c = $res->getData(true)['retirementBenefit'];
        $this->assertSame([6, 11, 15, 7], [$c['serviceYears'], $c['serviceMonths'], $c['serviceDays'], $c['gratuityYears']]);
        $this->assertEquals(76500, $c['lastBasic']);
        $this->assertEquals(48195, $c['daAmount']);
        $this->assertSame(503576, $c['gratuityAmount'], '1,24,695 x 15 x 7 / 26 = 5,03,575.96');
        $this->assertEquals(498780.0, $c['leaveEncashmentAmount'], '1,24,695 / 30 x 120');
        $this->assertSame(0, DB::table(RetirementBenefitService::TABLE)->count(), 'preview saves nothing');
        $this->assertSame('active', DB::table('cirt_payroll_master')->where('id', $this->emp('T2')['master'])->value('status'));
    }

    public function test_typed_values_replace_the_calculation_and_what_depends_on_them_follows(): void
    {
        $preview = fn (array $extra) => $this->call('retirementBenefitPreview', '/x', 'GET',
            ['deactivation_date' => '2026-12-15', 'earned_leave_days' => 120] + $extra, $this->emp('T2')['master'])->getData(true)['retirementBenefit'];

        // Service typed as 5 y 2 m 0 d (e.g. a break excluded): years for gratuity 5, gratuity follows.
        $c = $preview(['service_years' => 5, 'service_months' => 2, 'service_days' => 0]);
        $this->assertSame([5, 2, 0, 5], [$c['serviceYears'], $c['serviceMonths'], $c['serviceDays'], $c['gratuityYears']]);
        $this->assertSame(359697, $c['gratuityAmount'], '1,24,695 x 15 x 5 / 26');
        $this->assertSame(['service_years', 'service_months', 'service_days'], $c['editedFields']);
        $this->assertSame(7, $c['auto']['gratuityYears']);

        // Basic typed: DA follows the DA % (63%), then gratuity and leave encashment follow.
        $c = $preview(['last_basic' => 80000]);
        $this->assertEquals(50400, $c['daAmount']);
        $this->assertSame(Money::divRoundHalfUp(130400 * 15 * 7, 26), $c['gratuityAmount']);
        $this->assertEquals(521600.0, $c['leaveEncashmentAmount'], '1,30,400 / 30 x 120');
        $this->assertSame(['last_basic'], $c['editedFields']);

        // Amounts typed directly win; above the ceiling is allowed but flagged.
        $c = $preview(['gratuity_years' => 8, 'gratuity_amount' => 2600000, 'leave_encashment_amount' => 12345.67]);
        $this->assertSame(2600000, $c['gratuityAmount']);
        $this->assertTrue($c['gratuityAboveCeiling']);
        $this->assertEquals(12345.67, $c['leaveEncashmentAmount']);
        $this->assertSame(['gratuity_years', 'gratuity_amount', 'leave_encashment_amount'], $c['editedFields']);

        // A typed value equal to the calculation is not "edited".
        $this->assertSame([], $preview(['gratuity_years' => 7])['editedFields']);

        // Invalid typed values are refused.
        try {
            $this->call('retirementBenefitPreview', '/x', 'GET', ['deactivation_date' => '2026-12-15', 'service_months' => 12], $this->emp('T2')['master']);
            $this->fail('12 service months accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('service_months', $e->errors()); // a 422 JSON response over HTTP
        }

        // Confirm records the typed values and which ones were typed; the Excel lists them.
        $res = $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 120, 'gratuity_years' => 6, 'leave_encashment_amount' => 400000]);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $row = DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $this->emp('T2')['id'])->first();
        $this->assertSame(6, (int) $row->gratuity_years);
        $this->assertSame(Money::divRoundHalfUp(124695 * 15 * 6, 26), (int) $row->gratuity_amount);
        $this->assertEquals(400000.0, (float) $row->leave_encashment_amount);
        $this->assertSame(['gratuity_years', 'leave_encashment_amount'], json_decode((string) $row->edited_fields, true));
        $this->assertSame('Years for gratuity, Leave encashment', RetirementBenefitService::editedLabels($row->edited_fields));
        $book = app(RetirementBenefitService::class)->buildWorkbook([$row], 2026, 12);
        $gratuity = $book->getSheetByName('Gratuity');
        $leave = $book->getSheetByName('Leave Encashment');
        // No "Edited by user" column on either tab: the typed amounts are shown as recorded.
        $this->assertNotContains('Edited by user', $gratuity->rangeToArray('A3:Z3')[0]);
        $this->assertNotContains('Edited by user', $leave->rangeToArray('A3:Z3')[0]);
        $this->assertSame('Gratuity', $gratuity->getCell('N3')->getValue(), 'Gratuity is the last column');
        $this->assertNull($gratuity->getCell('O3')->getValue());
        $this->assertSame('Leave Encashment', $leave->getCell('M3')->getValue(), 'Leave Encashment is the last column');
        $this->assertNull($leave->getCell('N3')->getValue());
        $this->assertEquals(400000.0, $leave->getCell('M4')->getValue(), 'typed leave encashment as recorded');
    }

    public function test_deactivation_date_keeps_the_employee_in_that_months_payroll_only(): void
    {
        $res = $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 120.5, 'reason' => 'retirement']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $t2 = $this->emp('T2');
        $this->assertSame('inactive', DB::table('cirt_payroll_master')->where('id', $t2['master'])->value('status'));
        $this->assertSame('2026-12-15', substr((string) DB::table('cirt_users')->where('id', $t2['id'])->value('date_of_leaving'), 0, 10));
        $row = DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $t2['id'])->first();
        $this->assertNotNull($row);
        $this->assertSame(503576, (int) $row->gratuity_amount);
        $this->assertEquals(500858.25, (float) $row->leave_encashment_amount, '1,24,695 / 30 x 120.5 keeps paise');
        $this->assertEquals(120.5, (float) $row->earned_leave_days);

        // A plain deactivation (no date, e.g. discarding an unsaved new master) stays as before: out of Run Payroll.
        $plain = $this->deactivate('T3', []);
        $this->assertSame(200, $plain->getStatusCode());
        $this->assertNull(DB::table('cirt_users')->where('id', $this->emp('T3')['id'])->value('date_of_leaving'));

        $nov = $this->runRows(2026, 11);
        $this->assertSame(30, $nov['T2']['payDays'], 'November: full month');
        $dec = $this->runRows(2026, 12);
        $this->assertArrayHasKey('T2', $dec, 'December: still in Run Payroll');
        $this->assertSame(15, $dec['T2']['payDays'], 'paid up to the 15th');
        $this->assertSame('2026-12-15', $dec['T2']['dateOfLeaving']);
        $this->assertSame(31, $dec['T1']['payDays']);
        $this->assertArrayNotHasKey('T3', $dec, 'deactivated without a date: not in Run Payroll');
        $this->assertArrayNotHasKey('T2', $this->runRows(2027, 1), 'January: gone');

        // Deactivating again for the same date replaces the record (no duplicate).
        $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 300]);
        $this->assertSame(1, DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $t2['id'])->count());
        $this->assertEquals(1246950.0, (float) DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $t2['id'])->value('leave_encashment_amount'));
    }

    public function test_setting_the_employee_back_to_active_undoes_the_deactivation(): void
    {
        $t2 = $this->emp('T2');
        DB::table('cirt_employees')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $t2['id'], 'company_id' => $this->world->company, 'first_name' => 'Test', 'email' => 't2@test.invalid', 'is_active' => true]);
        $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 10]);
        $this->assertNotNull(DB::table('cirt_employees')->where('user_id', $t2['id'])->value('date_of_leaving'));

        \App\Models\HrmsPayrollMaster::findOrFail($t2['master'])->update(['status' => 'active']);
        $this->assertNull(DB::table('cirt_users')->where('id', $t2['id'])->value('date_of_leaving'));
        $this->assertNull(DB::table('cirt_employees')->where('user_id', $t2['id'])->value('date_of_leaving'));
        $this->assertSame(0, DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $t2['id'])->count());
        $this->assertSame(31, $this->runRows(2026, 12)['T2']['payDays'], 'full month again');

        // A leaving date entered elsewhere (Employees screen), with no deactivation record, is left alone.
        DB::table('cirt_users')->where('id', $t2['id'])->update(['date_of_leaving' => '2027-03-31']);
        \App\Models\HrmsPayrollMaster::findOrFail($t2['master'])->update(['status' => 'inactive']);
        \App\Models\HrmsPayrollMaster::findOrFail($t2['master'])->update(['status' => 'active']);
        $this->assertSame('2027-03-31', substr((string) DB::table('cirt_users')->where('id', $t2['id'])->value('date_of_leaving'), 0, 10));
    }

    public function test_status_retired_resigned_deceased_from_the_edit_form(): void
    {
        // Edit form: Status -> retired opens the same dialog; the master gets that status, the reason follows it.
        $res = $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 10, 'status' => 'retired']);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame('retired', DB::table('cirt_payroll_master')->where('id', $this->emp('T2')['master'])->value('status'));
        $this->assertSame('retirement', DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $this->emp('T2')['id'])->value('reason'));

        $this->deactivate('T4', ['deactivationDate' => '2026-12-10', 'status' => 'resigned']);
        $this->deactivate('T5', ['deactivationDate' => '2026-12-05', 'status' => 'deceased']);
        $this->assertSame('resignation', DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $this->emp('T4')['id'])->value('reason'));
        $this->assertSame('death', DB::table(RetirementBenefitService::TABLE)->where('employee_user_id', $this->emp('T5')['id'])->value('reason'));

        $dec = $this->runRows(2026, 12);
        $this->assertSame([15, 10, 5], [$dec['T2']['payDays'], $dec['T4']['payDays'], $dec['T5']['payDays']], 'paid up to each leaving date');
        $jan = $this->runRows(2027, 1);
        foreach (['T2', 'T4', 'T5'] as $code) $this->assertArrayNotHasKey($code, $jan);

        // Retired -> Active undoes it.
        \App\Models\HrmsPayrollMaster::findOrFail($this->emp('T2')['master'])->update(['status' => 'active']);
        $this->assertNull(DB::table('cirt_users')->where('id', $this->emp('T2')['id'])->value('date_of_leaving'));
        $this->assertSame(31, $this->runRows(2026, 12)['T2']['payDays']);
    }

    public function test_invalid_input_is_refused_and_nothing_changes(): void
    {
        $before = $this->deactivate('T2', ['deactivationDate' => '2019-12-31']);
        $this->assertSame(422, $before->getStatusCode());
        $this->assertStringContainsString('before the date of joining', (string) $before->getData(true)['error']);
        try {
            $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 301]);
            $this->fail('more than 300 earned leave days must be refused');
        } catch (\Illuminate\Validation\ValidationException) {
            // 422 from validation
        }
        $this->assertSame('active', DB::table('cirt_payroll_master')->where('id', $this->emp('T2')['master'])->value('status'));
        $this->assertSame(0, DB::table(RetirementBenefitService::TABLE)->count());
    }

    public function test_excel_of_one_employee_downloads_right_after_deactivation_without_a_payroll_month(): void
    {
        $master = $this->emp('T2')['master'];
        $none = $this->call('retirementBenefitDownload', '/x', 'GET', [], $master);
        $this->assertSame(404, $none->getStatusCode(), 'nothing recorded yet');

        // A month with no generated payroll at all.
        $this->deactivate('T2', ['deactivationDate' => '2027-03-15', 'earnedLeaveDays' => 100]);
        $this->deactivate('T1', ['deactivationDate' => '2027-03-31', 'earnedLeaveDays' => 0]);

        $res = $this->call('retirementBenefitDownload', '/x', 'GET', [], $master);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('Gratuity_Leave_Encashment_T2_20270315.xlsx', (string) $res->headers->get('content-disposition'));
        $book = IOFactory::load($res->getFile()->getPathname());
        $this->assertSame(['Gratuity', 'Leave Encashment'], $book->getSheetNames());
        foreach ($book->getAllSheets() as $ws) {
            $this->assertSame('T2', $ws->getCell('B4')->getValue(), 'only this employee');
            $this->assertSame('Total', $ws->getCell('A5')->getValue());
        }
    }

    public function test_post_payroll_excel_lists_the_months_leavers(): void
    {
        $this->deactivate('T2', ['deactivationDate' => '2026-12-15', 'earnedLeaveDays' => 100]);
        $this->deactivate('T1', ['deactivationDate' => '2026-12-31', 'earnedLeaveDays' => 0, 'reason' => 'resignation']);

        $res = $this->call('download', '/x', 'GET', ['year' => 2026, 'month' => 12], 'retirement-benefits');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('Gratuity_Leave_Encashment_202612.xlsx', (string) $res->headers->get('content-disposition'));
        $book = IOFactory::load($res->getFile()->getPathname());
        $this->assertSame(['Gratuity', 'Leave Encashment'], $book->getSheetNames(), 'two tabs');
        $g = $book->getSheetByName('Gratuity');
        $l = $book->getSheetByName('Leave Encashment');
        $this->assertSame(RetirementBenefitService::GRATUITY_COLUMNS, $g->rangeToArray('A3:N3')[0]);
        $this->assertSame(RetirementBenefitService::LEAVE_COLUMNS, $l->rangeToArray('A3:M3')[0]);
        $this->assertNotContains('Edited by user', RetirementBenefitService::GRATUITY_COLUMNS);
        $this->assertNotContains('Edited by user', RetirementBenefitService::LEAVE_COLUMNS);
        $this->assertNull($g->getCell('A2')->getValue(), 'no formula text under the title');
        $this->assertNull($l->getCell('A2')->getValue(), 'no formula text under the title');
        foreach ([$g, $l] as $ws) {
            foreach ($ws->getCellCollection()->getCoordinates() as $coord) {
                $this->assertFalse($ws->getCell($coord)->isFormula(), "{$ws->getTitle()}!{$coord} is a formula");
            }
            $this->assertSame(['T1', 'T2'], [$ws->getCell('B4')->getValue(), $ws->getCell('B5')->getValue()], 'by employee code');
            $this->assertSame('Total', $ws->getCell('A6')->getValue());
        }
        // T2: gratuity 5,03,576; 1,24,695 / 30 x 100 = 4,15,650
        $this->assertEquals(503576, $g->getCell('N5')->getValue());
        $this->assertEquals((float) $g->getCell('N4')->getValue() + 503576, $g->getCell('N6')->getValue());
        $this->assertEquals(415650.0, $l->getCell('M5')->getValue());
        $this->assertEquals(100, $l->getCell('L5')->getValue(), 'earned leave days');
        $this->assertSame('#,##0.00', $l->getStyle('M5')->getNumberFormat()->getFormatCode(), 'leave encashment shows paise');
        $this->assertEquals((float) $l->getCell('M4')->getValue() + 415650.0, $l->getCell('M6')->getValue());

        try {
            $this->call('download', '/x', 'GET', ['year' => 2026, 'month' => 11], 'retirement-benefits');
            $this->fail('a month with no leavers must be a 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertSame('No employee was deactivated in November 2026, so there is no gratuity / leave encashment to download.', $e->getMessage());
        }
    }

    public function test_login_with_employee_code_or_email(): void
    {
        $auth = app(AuthService::class);
        $t2 = $this->emp('T2');
        $this->assertSame($t2['id'], (string) $auth->findUserForLogin('T2')?->id, 'employee code');
        $this->assertSame($t2['id'], (string) $auth->findUserForLogin('  t2 ')?->id, 'case and spaces do not matter');
        $this->assertSame($t2['id'], (string) $auth->findUserForLogin('t2@test.invalid')?->id, 'email still works');
        $this->assertNull($auth->findUserForLogin('T99'));
        $this->assertNull($auth->findUserForLogin(''));

        // Codes are unique per company, but "t2" and "T2" could both exist: such an ambiguous code never signs in.
        DB::table('cirt_users')->where('id', $this->emp('T3')['id'])->update(['employee_code' => 't2']);
        $this->assertNull($auth->findUserForLogin('T2'));
    }

    public function test_a_deactivated_employee_can_sign_in_up_to_the_last_day_and_not_after(): void
    {
        $auth = app(AuthService::class);
        $t2 = $this->emp('T2');
        DB::table('cirt_users')->where('id', $t2['id'])->update(['password_hash' => \Illuminate\Support\Facades\Hash::make('secret-pass')]);
        $this->assertSame(200, $this->deactivate('T2', ['deactivation_date' => '2026-12-15', 'earned_leave_days' => 10])->getStatusCode());

        $login = function (string $id) use ($auth): ?string {
            try {
                $auth->login($id, 'secret-pass');

                return null;
            } catch (\Illuminate\Validation\ValidationException $e) {
                return collect($e->errors())->flatten()->first();
            }
        };
        $me = function (string $token): \Symfony\Component\HttpFoundation\Response {
            $this->app['auth']->forgetGuards();
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}"];

            return $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle(Request::create('/api/v1/auth/me', 'GET', [], [], [], $server));
        };

        try {
            // Last day, late evening India time: still allowed, by email and by employee code.
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-15 23:30', 'Asia/Kolkata'));
            $this->assertNull($login('T2'));
            $this->assertNull($login('t2@test.invalid'));
            $user = HrmsUser::findOrFail($t2['id']);
            $token = $user->createToken('hrms-web', ['sv:'.$user->auth_session_version])->plainTextToken;
            $this->assertSame(200, $me($token)->getStatusCode(), 'session works on the last day');

            // Next day: sign-in refused with the date, and the open session is ended (401 the web app clears cookies on).
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-16 00:05', 'Asia/Kolkata'));
            $this->assertSame('Your access ended after your last working day (15-12-2026). Please contact the administrator.', $login('T2'));
            $this->assertNotNull($login('t2@test.invalid'));
            $res = $me($token);
            $this->assertSame(401, $res->getStatusCode());
            $this->assertMatchesRegularExpression('/session expired.*15-12-2026/i', (string) $res->getContent());
            // A wrong password still says only "invalid": the leaving date is not revealed without the password.
            try {
                $auth->login('T2', 'wrong');
                $this->fail('wrong password must be refused');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertSame('Invalid email / employee code or password.', collect($e->errors())->flatten()->first());
            }
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        // Reactivated (leaving date cleared): access is back.
        DB::table('cirt_users')->where('id', $t2['id'])->update(['date_of_leaving' => null]);
        $this->assertNull($login('T2'));
        // Everyone else is untouched.
        DB::table('cirt_users')->where('id', $this->emp('T3')['id'])->update(['password_hash' => \Illuminate\Support\Facades\Hash::make('secret-pass')]);
        $this->assertNull($login('T3'));
    }

    public function test_login_request_accepts_an_employee_code(): void
    {
        $rules = (new \App\Http\Requests\Auth\LoginRequest)->rules();
        $ok = fn (string $id) => \Illuminate\Support\Facades\Validator::make(['email' => $id, 'password' => 'x'], $rules)->passes();
        $this->assertTrue($ok('065'));
        $this->assertTrue($ok('EMP-JTWVW6VP'));
        $this->assertTrue($ok('name@cirtpune.org'));
        $this->assertTrue($ok('admin@cirt'));
        $this->assertFalse($ok('bad@'));
        $this->assertFalse($ok('-065'));
    }
}

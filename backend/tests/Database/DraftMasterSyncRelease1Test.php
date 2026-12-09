<?php

namespace Tests\Database;

use App\Exceptions\PayrollConcurrencyException;
use App\Http\Controllers\Api\V1\PayrollBankLetterController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Models\HrmsUser;
use App\Services\PayrollDraftService;
use App\Services\PayrollFinalisedSnapshotService;
use App\Services\PostPayrollDownloadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Release 1 of the master-following Run Payroll drafts, server side (TestWorld):
 *  - draft save stores each employee's master baseline (banner) without touching the rows; override tokens;
 *  - (i) two users saving the same draft version: the second is rejected, nothing overwritten;
 *  - Generate writes the finalise snapshot (complete salary + overrides used);
 *  - (g) a master change after finalise leaves Paybill, Excel and bank letter of that month identical;
 *  - (h) a back-dated DA change leaves the finalised month unchanged and shows in the next month's arrears;
 *  - (f) the next month starts from the master with no overrides and no run inputs carried over;
 *  - months generated before the release (no snapshot) keep today's behaviour.
 */
final class DraftMasterSyncRelease1Test extends DatabaseTestCase
{
    use FinalizedPayrollSnapshot;

    private const YEAR = 2026;
    private const MONTH = 11;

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

    /** GET payroll/run rows for a month. */
    private function preview(int $year, int $month): array
    {
        $request = Request::create('/api/v1/payroll/run', 'GET', ['year' => $year, 'month' => $month, 'runDay' => 31, 'all' => 1]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(PayrollController::class)->runPreview($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        return $res->getData(true)['preview'];
    }

    /**
     * The rows the screen sends to Generate: each preview row with its calculated monthly sheet (a fixed, consistent
     * stand-in for the browser calculation; what matters here is what is stored and read back).
     *
     * @param array<string, array<string, mixed>> $masterOverrides code => masterOverrides
     */
    private function generatedRows(array $preview, array $masterOverrides = []): array
    {
        $rows = [];
        foreach ($preview['rows'] as $r) {
            $gr = $r['govRecalc'];
            $code = (string) $r['employeeCode'];
            $basic = (float) ($masterOverrides[$code]['grossBasic'] ?? $gr['grossBasic']);
            $da = round($basic * (float) $gr['daPercent'] / 100);
            $hra = ($r['hasQuarter'] ?? false) ? 0.0 : round($basic * (float) $gr['hraPercent'] / 100);
            $medical = (float) $gr['medicalFixed'];
            $transport = 5868.0;
            $cpf = round(0.12 * ($basic + $da + $hra + $medical + $transport));
            $ded = ['pt' => 200.0, 'water' => 314.0, 'mess' => 25.0, 'cpf' => $cpf, 'electricity' => 49.0, 'quarterRent' => (float) ($r['quarterRent'] ?? 0)];
            $earn = $basic + $da + $hra + $medical + $transport;
            $totalDed = array_sum($ded);
            $gm = [
                'basicActual' => $basic, 'basicPaid' => $basic, 'daActual' => $da, 'daPaid' => $da, 'hraActual' => $hra, 'hraPaid' => $hra,
                'medicalActual' => $medical, 'medicalPaid' => $medical, 'transportActual' => $transport, 'transportPaid' => $transport,
                'deductions' => $ded, 'electricityMode' => 'manual_fixed', 'electricityApplicable' => true, 'electricityUnitsConsumed' => 0,
                'hasQuarter' => (bool) ($r['hasQuarter'] ?? false),
                'totalEarnings' => $earn, 'totalDeductions' => $totalDed, 'netSalary' => $earn - $totalDed,
            ];
            if (isset($masterOverrides[$code])) $gr['masterOverrides'] = $masterOverrides[$code];
            $rows[] = array_merge($r, [
                'governmentMonthly' => $gm, 'govRecalc' => $gr, 'payDays' => 30,
                'grossPay' => $earn, 'deductions' => $totalDed, 'netPay' => $earn - $totalDed, 'takeHome' => $earn - $totalDed,
            ]);
        }

        return $rows;
    }

    private function generate(int $year, int $month, array $rows): void
    {
        $request = Request::create('/api/v1/payroll/run', 'POST', ['year' => $year, 'month' => $month, 'runDay' => 30, 'rows' => $rows]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(PayrollController::class)->run($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }

    private function periodId(int $year, int $month): string
    {
        return (string) DB::table('cirt_payroll_periods')->where('company_id', $this->world->company)
            ->whereDate('period_start', sprintf('%04d-%02d-01', $year, $month))->value('id');
    }

    /** Everything a user downloads for a finalised month, reduced to comparable values. */
    private function downloads(int $year, int $month): array
    {
        $svc = app(PostPayrollDownloadService::class);
        $ym = $year * 100 + $month;
        $rows = $svc->rows($this->world->company, $ym, $ym);
        $paybill = $this->cells($svc->buildPaybill($rows, $ym, $svc->hiddenExcelFieldKeys($this->world->company)));

        $request = Request::create('/api/v1/payroll/export', 'GET', ['period_id' => $this->periodId($year, $month)]);
        $request->setUserResolver(fn () => $this->admin());
        $excel = app(PayrollController::class)->export($request)->getData(true);
        unset($excel['generatedAt'], $excel['exportedAt']);

        $preview = $this->preview($year, $month);
        $this->assertTrue((bool) $preview['alreadyRun']);
        $letterRows = array_map(fn ($r) => [
            'employeeUserId' => $r['employeeUserId'], 'employeeCode' => $r['employeeCode'], 'employeeName' => $r['employeeName'],
            'bankAccountNumber' => preg_replace('/\s+/', '', (string) ($r['bankAccountNumber'] ?? '')), 'netPay' => $r['netPay'],
        ], $preview['rows']);

        return ['paybill' => $paybill, 'excel' => $excel, 'bankLetter' => $this->bankLetterText($year, $month, $letterRows), 'letterRows' => $letterRows];
    }

    private function cells(Spreadsheet $wb): array
    {
        $out = [];
        foreach ($wb->getAllSheets() as $ws) {
            $out[$ws->getTitle()] = $ws->toArray(null, true, false, true);
        }

        return $out;
    }

    private function bankLetterText(int $year, int $month, array $employees): string
    {
        $request = Request::create('/api/v1/payroll/bank-letter', 'POST', [
            'year' => $year, 'month' => $month, 'source' => 'finalized', 'employeeCount' => count($employees), 'employees' => $employees,
        ]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(PayrollBankLetterController::class)->store($request);
        $this->assertInstanceOf(BinaryFileResponse::class, $res, method_exists($res, 'getContent') ? (string) $res->getContent() : '');
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($res->getFile()->getPathname()) === true);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($res->getFile()->getPathname());

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($xml)));
    }

    // ---------------------------------------------------------------- draft save (banner baseline, override tokens)

    private function draftRow(string $code, array $govRecalc = [], array $gm = []): array
    {
        $e = $this->emp($code);

        return [
            'employeeUserId' => $e['id'], 'employeeCode' => $code, 'payDays' => 30,
            'rowPayload' => [
                'employeeUserId' => $e['id'], 'employeeCode' => $code, 'payrollMode' => 'government', 'payDays' => 30,
                'governmentMonthly' => array_merge([
                    'basicPaid' => 43100, 'daPaid' => 27153, 'hraPaid' => 12930, 'medicalPaid' => 3000, 'transportPaid' => 5868,
                    'deductions' => ['pt' => 200, 'cpf' => 11046, 'water' => 314, 'mess' => 25, 'electricity' => 49],
                    'electricityMode' => 'manual_fixed', 'electricityApplicable' => true, 'electricityUnitsConsumed' => 0,
                    'totalEarnings' => 92051, 'totalDeductions' => 11634, 'netSalary' => 80417,
                ], $gm),
                'govRecalc' => array_merge([
                    'grossBasic' => 43100, 'daPercent' => 63, 'hraPercent' => 30, 'medicalFixed' => 3000, 'payLevel' => 10, 'draftModel' => 2,
                    'electricityMode' => 'manual_fixed', 'electricityApplicable' => true, 'electricityManualOverride' => false,
                    'deductionDefaults' => ['pt' => 200, 'water' => 314, 'mess' => 25, 'electricity' => 49],
                ], $govRecalc),
            ],
        ];
    }

    private function baseline(float $basic): array
    {
        // As the proxy sends it: snake_case keys.
        return ['gross_basic' => $basic, 'da_percent' => 63, 'hra_percent' => 30, 'medical_fixed' => 3000, 'transport' => 5868,
            'pt' => 200, 'income_tax' => 0, 'water' => 314, 'quarter_rent' => 0, 'cpf' => 11046, 'total_deductions' => 11634, 'net_pay' => 80417];
    }

    public function test_draft_save_stores_every_employees_master_baseline_without_touching_the_rows(): void
    {
        $svc = app(PayrollDraftService::class);
        $t1 = $this->emp('T1');
        $t2 = $this->emp('T2');
        $first = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId,
            [$this->draftRow('T1'), $this->draftRow('T2')], null, true,
            [$t1['id'] => $this->baseline(43100), $t2['id'] => $this->baseline(76500), 'not-a-uuid!' => $this->baseline(1)]);
        $stored = collect($first['employees'])->keyBy('employeeUserId');
        $this->assertSame(43100.0, (float) $stored[$t1['id']]['masterBaseline']['grossBasic'], 'camelCase baseline stored from snake_case input');
        $this->assertSame(80417.0, (float) $stored[$t1['id']]['masterBaseline']['netPay']);
        $this->assertSame(76500.0, (float) $stored[$t2['id']]['masterBaseline']['grossBasic']);
        $versionT2 = DB::table('cirt_payroll_draft_employees')->where('employee_user_id', $t2['id'])->value('version');
        $payloadT2 = DB::table('cirt_payroll_draft_employees')->where('employee_user_id', $t2['id'])->value('row_payload');

        // Second save edits T1 only, but refreshes every employee's baseline (the screen sends all of them).
        $patch = $this->draftRow('T1', [], ['deductions' => ['pt' => 200, 'cpf' => 11046, 'water' => 314, 'mess' => 650, 'electricity' => 49]]);
        $patch['changedFields'] = ['govDeduction_mess'];
        $patch['rowPayload']['govRecalc']['deductionPaidOverrides'] = ['mess' => 650];
        $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$patch], (int) $first['draft']['version'], false,
            [$t1['id'] => $this->baseline(43100), $t2['id'] => $this->baseline(80000)]);
        $this->assertSame(80000.0, (float) json_decode((string) DB::table('cirt_payroll_draft_employees')->where('employee_user_id', $t2['id'])->value('master_baseline'), true)['grossBasic']);
        $this->assertSame($versionT2, DB::table('cirt_payroll_draft_employees')->where('employee_user_id', $t2['id'])->value('version'), 'baseline does not bump the row');
        $this->assertSame($payloadT2, DB::table('cirt_payroll_draft_employees')->where('employee_user_id', $t2['id'])->value('row_payload'), 'baseline does not touch the row');

        // A save without baselines (older screen) leaves them as they were.
        $draft = $svc->getDraft($this->world->company, self::YEAR, 12);
        $this->assertSame(80000.0, (float) collect($draft['employees'])->firstWhere('employeeUserId', $t2['id'])['masterBaseline']['grossBasic']);
    }

    public function test_save_through_the_controller_accepts_baselines_as_the_proxy_sends_them(): void
    {
        $t1 = $this->emp('T1');
        // The Next.js proxy turns top-level keys to snake_case (rowPayload content stays camelCase).
        $request = Request::create('/api/v1/payroll/drafts', 'POST', [
            'year' => self::YEAR, 'month' => 12, 'replace_all_employees' => true,
            'employees' => [['employee_user_id' => $t1['id'], 'employee_code' => 'T1', 'pay_days' => 30, 'row_payload' => $this->draftRow('T1')['rowPayload']]],
            'master_baselines' => [$t1['id'] => $this->baseline(43100)],
        ]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(\App\Http\Controllers\Api\V1\PayrollDraftController::class)->store($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $emp = collect($res->getData(true)['employees'])->firstWhere('employeeUserId', $t1['id']);
        $this->assertSame(43100.0, (float) $emp['masterBaseline']['grossBasic']);
        $this->assertSame(11046.0, (float) $emp['masterBaseline']['cpf']);
    }

    public function test_basic_override_tokens_store_and_clear_the_one_month_override(): void
    {
        $svc = app(PayrollDraftService::class);
        $t1 = $this->emp('T1');
        $first = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$this->draftRow('T1', ['earningPaidOverrides' => ['basicPaid' => 1]])], null, true);
        $version = (int) $first['draft']['version'];

        // (c) Basic typed: this month's Basic rate is stored as an override with the recalculated row.
        $typed = $this->draftRow('T1', ['grossBasic' => 50000, 'masterOverrides' => ['grossBasic' => 50000]], ['basicPaid' => 50000, 'daPaid' => 31500, 'totalEarnings' => 98318]);
        $typed['changedFields'] = ['govEarning_basicPaid'];
        $saved = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$typed], $version, false);
        $payload = collect($saved['employees'])->firstWhere('employeeUserId', $t1['id'])['rowPayload'];
        $this->assertSame(50000, (int) $payload['govRecalc']['masterOverrides']['grossBasic']);
        $this->assertSame(50000, (int) $payload['govRecalc']['grossBasic']);
        $this->assertSame(31500, (int) $payload['governmentMonthly']['daPaid'], 'the row recalculated from the override is stored');
        $this->assertArrayNotHasKey('basicPaid', $payload['govRecalc']['earningPaidOverrides'] ?? [], 'a stale paid Basic freeze is removed');

        // A leave change keeps the Basic override (the screen sends what is left after clearing day-dependent ones).
        $leave = $this->draftRow('T1', ['grossBasic' => 50000, 'masterOverrides' => ['grossBasic' => 50000], 'leaveLines' => [['type' => 'EOL', 'month' => 12, 'year' => 2026, 'days' => 1]], 'eolDays' => 1, 'hplDays' => 0]);
        $leave['changedFields'] = ['leaveLines'];
        $stored = $this->draftEmployee((string) $first['draft']['id'], $t1['id'])->value('row_payload');
        $before = json_decode((string) $stored, true);
        $before['govRecalc']['masterOverrides']['daPaid'] = 1; // a day-dependent override that the leave change clears
        $this->draftEmployee((string) $first['draft']['id'], $t1['id'])->update(['row_payload' => json_encode($before)]);
        $saved = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$leave], (int) $saved['draft']['version'], false);
        $payload = collect($saved['employees'])->firstWhere('employeeUserId', $t1['id'])['rowPayload'];
        $this->assertSame(['grossBasic' => 50000], array_map('intval', $payload['govRecalc']['masterOverrides']), 'leave change: Basic kept, DA override cleared');

        // (e) "Use master": the override goes.
        $clear = $this->draftRow('T1', ['grossBasic' => 43100]);
        $clear['changedFields'] = ['clearMasterOverride_grossBasic'];
        $saved = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$clear], (int) $saved['draft']['version'], false);
        $payload = collect($saved['employees'])->firstWhere('employeeUserId', $t1['id'])['rowPayload'];
        $this->assertArrayNotHasKey('grossBasic', $payload['govRecalc']['masterOverrides'] ?? []);
        $this->assertSame(43100, (int) $payload['govRecalc']['grossBasic']);

        $bad = $this->draftRow('T1');
        $bad['changedFields'] = ['clearMasterOverride_lic'];
        try {
            $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$bad], (int) $saved['draft']['version'], false);
            $this->fail('unknown override key accepted');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Unsupported payroll draft field', json_encode($e->errors()));
        }
    }

    public function test_i_two_users_saving_the_same_draft_version_second_is_rejected_and_nothing_is_overwritten(): void
    {
        $svc = app(PayrollDraftService::class);
        $first = $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$this->draftRow('T1')], null, true);
        $version = (int) $first['draft']['version'];

        $userA = $this->draftRow('T1', ['deductionPaidOverrides' => ['mess' => 600]], ['deductions' => ['mess' => 600]]);
        $userA['changedFields'] = ['govDeduction_mess'];
        $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$userA], $version, false);

        $userB = $this->draftRow('T1', ['deductionPaidOverrides' => ['mess' => 900]], ['deductions' => ['mess' => 900]]);
        $userB['changedFields'] = ['govDeduction_mess'];
        try {
            $svc->saveDraft($this->world->company, self::YEAR, 12, $this->world->adminId, [$userB], $version, false);
            $this->fail('stale version accepted');
        } catch (PayrollConcurrencyException $e) {
            $this->assertSame($version + 1, $e->currentRevision ?? $version + 1);
        }
        $payload = json_decode((string) $this->draftEmployee((string) $first['draft']['id'], $this->emp('T1')['id'])->value('row_payload'), true);
        $this->assertSame(600, (int) $payload['govRecalc']['deductionPaidOverrides']['mess'], 'first user\'s save stands');
        $this->assertSame(600, (int) $payload['governmentMonthly']['deductions']['mess']);
        $this->assertSame($version + 1, (int) DB::table('cirt_payroll_drafts')->where('id', $first['draft']['id'])->value('version'), 'the rejected save changed nothing');
    }

    private function draftEmployee(string $draftId, string $userId): \Illuminate\Database\Query\Builder
    {
        return DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $draftId)->where('employee_user_id', $userId);
    }

    // ---------------------------------------------------------------- finalise snapshot, (g), (h), (f)

    public function test_generate_writes_the_finalise_snapshot_with_overrides_used(): void
    {
        $t1 = $this->emp('T1');
        $this->generate(self::YEAR, self::MONTH, $this->generatedRows($this->preview(self::YEAR, self::MONTH), ['T1' => ['grossBasic' => 50000]]));
        $periodId = $this->periodId(self::YEAR, self::MONTH);
        $snap = DB::table('cirt_payroll_finalised_snapshots')->where('payroll_period_id', $periodId)->get()->keyBy('employee_user_id');
        $monthly = DB::table('cirt_monthly_payroll')->where('payroll_period_id', $periodId)->get()->keyBy('employee_user_id');
        $this->assertCount(count($this->world->employees), $snap, 'one snapshot row per generated employee');
        foreach ($monthly as $uid => $m) {
            $s = $snap[$uid];
            $this->assertSame((float) $m->net_salary, (float) $s->net_pay, 'net pay');
            $this->assertSame((float) $m->total_earnings, (float) $s->total_earnings);
            $this->assertSame((float) $m->total_deductions, (float) $s->total_deductions);
            $salary = json_decode($s->salary, true);
            foreach (['basic_paid', 'da_paid', 'hra_paid', 'cpf_amount', 'pt_amount', 'water_amount', 'net_salary'] as $col) {
                $this->assertSame((float) $m->{$col}, (float) $salary[$col], "salary line {$col}");
            }
            $this->assertSame('generated', $s->captured_action);
        }
        $this->assertSame(['masterOverrides' => ['grossBasic' => 50000]], json_decode((string) $snap[$t1['id']]->overrides, true), 'overrides used are recorded');
        $this->assertSame(50000.0, (float) $monthly[$t1['id']]->basic_paid);
        $this->assertNull($snap[$this->emp('T2')['id']]->overrides);
    }

    public function test_g_master_change_after_finalise_leaves_paybill_excel_and_bank_letter_identical(): void
    {
        $this->generate(self::YEAR, self::MONTH, $this->generatedRows($this->preview(self::YEAR, self::MONTH)));
        $before = $this->downloads(self::YEAR, self::MONTH);
        $finalized = $this->finalizedSnapshot();

        // Jan: Master user raises Basic, DA % and Water for everyone.
        DB::table('cirt_payroll_master')->where('company_id', $this->world->company)->update([
            'gross_basic' => DB::raw('gross_basic + 5000'), 'gross_basic_pay' => DB::raw('gross_basic_pay + 5000'),
            'da_percent' => 70, 'water' => 999, 'water_default' => 999,
        ]);

        $after = $this->downloads(self::YEAR, self::MONTH);
        $this->assertEquals($before['paybill'], $after['paybill'], '(g) Paybill identical');
        $this->assertEquals($before['excel'], $after['excel'], '(g) Excel identical');
        $this->assertSame($before['bankLetter'], $after['bankLetter'], '(g) bank letter identical');
        $this->assertFinalizedUnchanged($finalized, 'a master change');

        // The bank letter pays the finalised net pay even if the browser sends another amount.
        $tampered = $before['letterRows'];
        $tampered[0]['netPay'] = 1;
        $this->assertSame($before['bankLetter'], $this->bankLetterText(self::YEAR, self::MONTH, $tampered), 'snapshot amount wins');
    }

    public function test_h_backdated_da_change_after_finalise_leaves_the_month_unchanged_and_flows_into_next_months_arrears(): void
    {
        $this->generate(self::YEAR, self::MONTH, $this->generatedRows($this->preview(self::YEAR, self::MONTH)));
        $periodId = $this->periodId(self::YEAR, self::MONTH);
        $novBefore = DB::table('cirt_monthly_payroll')->where('payroll_period_id', $periodId)->orderBy('id')->get()->toArray();
        $snapBefore = DB::table('cirt_payroll_finalised_snapshots')->where('payroll_period_id', $periodId)->orderBy('id')->get(['employee_user_id', 'net_pay', 'salary'])->toArray();
        $decBefore = collect($this->preview(self::YEAR, 12)['rows'])->keyBy('employeeCode');

        // DA 63% -> 66% effective 1 Nov 2026, entered in December (after November was finalised).
        app(\App\Services\PayrollArrearService::class)->createRevisionEvent($this->world->company, 63, 66, '2026-11-01', 'Back-dated DA', $this->world->adminId);
        DB::table('cirt_institute')->where('id', $this->world->company)->update(['default_da_percent' => 66]);
        DB::table('cirt_payroll_master')->where('company_id', $this->world->company)->update(['da_percent' => 66]);

        $this->assertEquals($novBefore, DB::table('cirt_monthly_payroll')->where('payroll_period_id', $periodId)->orderBy('id')->get()->toArray(), '(h) November unchanged');
        $this->assertEquals($snapBefore, DB::table('cirt_payroll_finalised_snapshots')->where('payroll_period_id', $periodId)->orderBy('id')->get(['employee_user_id', 'net_pay', 'salary'])->toArray(), '(h) November snapshot unchanged');

        $dec = collect($this->preview(self::YEAR, 12)['rows'])->keyBy('employeeCode');
        $t1 = $dec['T1'];
        $this->assertGreaterThan((float) ($decBefore['T1']['daArrear'] ?? 0), (float) ($t1['daArrear'] ?? 0), '(h) December carries the November DA arrear');
        $basic = (float) DB::table('cirt_monthly_payroll')->where('payroll_period_id', $periodId)->where('employee_user_id', $this->emp('T1')['id'])->value('basic_paid');
        $this->assertEqualsWithDelta(round($basic * 0.03), (float) $t1['daArrear'] - (float) ($decBefore['T1']['daArrear'] ?? 0), 1.0, '(h) arrear = 3% of November Basic');
        $this->assertSame(66.0, (float) $t1['govRecalc']['daPercent'], '(h) December itself uses the new DA');
    }

    public function test_f_next_month_starts_from_the_master_without_overrides_or_run_inputs(): void
    {
        $this->generate(self::YEAR, self::MONTH, $this->generatedRows($this->preview(self::YEAR, self::MONTH), ['T1' => ['grossBasic' => 50000, 'water' => 0]]));
        $dec = collect($this->preview(self::YEAR, 12)['rows'])->keyBy('employeeCode');
        foreach ($dec as $code => $r) {
            $gr = $r['govRecalc'];
            $master = DB::table('cirt_payroll_master')->where('employee_code', $code)->where('company_id', $this->world->company)->first();
            $this->assertSame((float) $master->gross_basic_pay, (float) $gr['grossBasic'], "(f) {$code} Basic fresh from master");
            $this->assertArrayNotHasKey('masterOverrides', $gr, "(f) {$code} no override copied");
            $this->assertSame(0.0, (float) ($gr['hplDays'] ?? 0) + (float) ($gr['eolDays'] ?? 0), "(f) {$code} no leave carried");
            $this->assertSame(0.0, (float) ($gr['electricityUnitsConsumed'] ?? 0), "(f) {$code} no units carried");
            $this->assertSame(0.0, (float) ($gr['nightHours'] ?? 0), "(f) {$code} no night hours carried");
        }
        $this->assertSame(43100.0, (float) $dec['T1']['govRecalc']['grossBasic'], '(f) November\'s Basic override is not December\'s');
        $this->assertSame(314.0, (float) $dec['T1']['govRecalc']['deductionDefaults']['water'], '(f) Water from master');
        $this->assertFalse((bool) app(PayrollDraftService::class)->getDraft($this->world->company, self::YEAR, 12)['exists'], '(f) no December draft is created');
    }

    public function test_old_month_without_snapshot_keeps_todays_behaviour(): void
    {
        $periodId = $this->world->periods['oct'];
        $this->assertFalse(app(PayrollFinalisedSnapshotService::class)->hasSnapshot($this->world->company, $periodId));

        // Bank letter: the amounts sent are used exactly as today.
        $preview = $this->preview(2026, 10);
        $rows = array_map(fn ($r) => [
            'employeeUserId' => $r['employeeUserId'], 'employeeCode' => $r['employeeCode'], 'employeeName' => $r['employeeName'],
            'bankAccountNumber' => preg_replace('/\s+/', '', (string) ($r['bankAccountNumber'] ?? '')), 'netPay' => $r['netPay'],
        ], $preview['rows']);
        $rows[0]['netPay'] = 12345;
        $this->assertStringContainsString('12,345', $this->bankLetterText(2026, 10, $rows), 'old month: browser amount used as before');

        // An amendment of an old month does not create a snapshot for it.
        app(PayrollFinalisedSnapshotService::class)->refreshIfPresent(\App\Models\HrmsPayrollPeriod::query()->findOrFail($periodId), $this->world->adminId, 'amended');
        $this->assertSame(0, DB::table('cirt_payroll_finalised_snapshots')->where('payroll_period_id', $periodId)->count());
    }
}

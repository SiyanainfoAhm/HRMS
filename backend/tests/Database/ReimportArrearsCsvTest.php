<?php

namespace Tests\Database;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * payroll:reimport-arrears-csv on the synthetic TestWorld draft (Jan 2030): match by code / cpf_no, dry run changes nothing,
 * apply (typed APPLY, own pg_dump) stores DA / TR and the derived Gross / CPF Arr (12% of DA + TR, 0 without CPF) / Net,
 * with audit entries; a second run changes nothing; a CSV whose CPF disagrees with the rule is refused.
 */
final class ReimportArrearsCsvTest extends DatabaseTestCase
{
    private string $draftId;

    private string $csv;

    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->draftId = (string) DB::table('cirt_payroll_drafts')->where('company_id', $this->world->company)->where('payroll_year', 2030)->where('payroll_month', 1)->value('id');
        $t1 = DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $this->draftId)->first();
        $p = json_decode($t1->row_payload, true);
        // T1 holds the October state: DA 7749 + TR 324 entered, CPF Arr 930 (12% of DA only).
        $p['governmentMonthly'] = array_merge($p['governmentMonthly'], ['daArrearsPaid' => 7749, 'transportArrearsPaid' => 324, 'grossArrear' => 8073, 'cpfArrear' => 930, 'netArrear' => 7143,
            'totalEarnings' => 96126 + 8073, 'totalDeductions' => 1000 + 930, 'netSalary' => 96126 + 8073 - 1930]);
        $p += ['daArrear' => 7749, 'transportArrear' => 324, 'cpfArrear' => 930];
        DB::table('cirt_payroll_draft_employees')->where('id', $t1->id)->update(['row_payload' => json_encode($p), 'total_earnings' => 104199, 'total_deductions' => 1930, 'net_pay' => 102269]);
        // T2: no regular CPF (GPF subscriber); T3: pays CPF, CSV row carries a wrong code and is matched by cpf_no.
        foreach ([[1, 0], [2, 800]] as [$i, $cpf]) {
            $e = $this->world->employees[$i];
            $q = json_decode($t1->row_payload, true);
            $q['employeeUserId'] = $e['id'];
            $q['employeeName'] = $e['name'];
            $q['employeeCode'] = $e['code'];
            $q['governmentMonthly']['deductions']['cpf'] = $cpf;
            $q['governmentMonthly']['totalDeductions'] = 200 + $cpf + 388;
            $q['governmentMonthly']['netSalary'] = 96126 - (200 + $cpf + 388);
            DB::table('cirt_payroll_draft_employees')->insert([
                'id' => (string) Str::uuid(), 'payroll_draft_id' => $this->draftId, 'employee_user_id' => $e['id'], 'employee_code' => $e['code'], 'payroll_master_id' => $e['master'],
                'pay_days' => 31, 'gross_pay' => 96126, 'total_earnings' => 96126, 'total_deductions' => 588 + $cpf, 'net_pay' => 96126 - 588 - $cpf,
                'row_payload' => json_encode($q), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->csv = tempnam(sys_get_temp_dir(), 'arr').'.csv';
        $this->backupDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'arrears-test-'.Str::random(6);
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        foreach (glob($this->backupDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) @unlink($f);
        @rmdir($this->backupDir);
        parent::tearDown();
    }

    private function writeCsv(string $t2Cpf = '0'): void
    {
        file_put_contents($this->csv, "\xEF\xBB\xBFemp_code,cpf_no,name,da_arrears,tr_arrears,gross_arrears,cpf_arrears,net_arrears\n"
            ."T1,CPF0001,SHRI TEST EMPLOYEE A,\"7,749\",324,\"8,073\",969,\"7,104\"\n"
            ."T2,,DR TEST EMPLOYEE B,16443,0,16443,{$t2Cpf},".(16443 - (int) $t2Cpf)."\n"
            ."X3,CPF0003,MRS TEST EMPLOYEE C,5769,324,6093,731,5362\n"
            ."999,,SHRI NOBODY HERE,100,0,100,12,88\n"
            .",,TOTAL,30061,648,30709,1712,28997\n");
    }

    private function runCommand(array $opts, array $inputs = []): array
    {
        $cmd = $this->app->make(Kernel::class)->all()['payroll:reimport-arrears-csv'];
        $tester = new CommandTester($cmd);
        $tester->setInputs($inputs);
        $admin = DB::table('cirt_users')->where('id', $this->world->adminId)->value('email');
        $code = $tester->execute(['file' => $this->csv, '--year' => 2030, '--month' => 1, '--user' => $admin, '--backup-dir' => $this->backupDir] + $opts);

        return [$code, $tester->getDisplay()];
    }

    private function rows(): array
    {
        return DB::table('cirt_payroll_draft_employees')->where('payroll_draft_id', $this->draftId)->orderBy('employee_code')->get()
            ->mapWithKeys(fn ($r) => [$r->employee_code => ['gm' => json_decode($r->row_payload, true)['governmentMonthly'], 'row' => json_decode($r->row_payload, true), 'net_pay' => (float) $r->net_pay, 'version' => (int) $r->version]])->all();
    }

    public function test_dry_run_then_apply_then_idempotent_second_run(): void
    {
        $this->writeCsv();
        $before = $this->rows();

        [$code, $out] = $this->runCommand([]);
        $this->assertSame(1, $code, 'dry run reports that --apply would refuse (an unmatched CSV row)');
        $this->assertStringContainsString('999', $out);
        $this->assertStringContainsString('SHRI NOBODY HERE', $out);
        $this->assertStringContainsString('(matched by cpf_no)', $out);
        $this->assertStringContainsString('930->969', $out, 'T1 CPF Arr now -> new');
        $this->assertSame($before, $this->rows(), 'dry run: nothing saved');

        $expect = ['--expect-da' => '29961', '--expect-tr' => '648', '--expect-gross' => '30609', '--expect-cpf' => '1700'];
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true] + $expect);
        $this->assertSame(1, $code, 'the synthetic T1 holds an open quarter the save applies: a side effect, so --apply would refuse');
        $this->assertStringContainsString('~ T1 governmentMonthly.hraPaid: 12930 -> 0', $out);
        $this->assertStringContainsString('--allow-side-effects', $out);
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--apply' => true] + $expect, ['APPLY']);
        $this->assertSame(1, $code, 'apply with side effects: refused and rolled back');
        $this->assertStringContainsString('REFUSING, rolled back', $out);
        $this->assertSame($before, $this->rows(), 'refused apply: nothing saved');
        foreach (glob($this->backupDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) @unlink($f);
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--allow-side-effects' => true] + $expect);
        $this->assertSame(0, $code, $out);
        $this->assertSame($before, $this->rows(), 'dry run with the allowances: still nothing saved');

        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--allow-side-effects' => true, '--apply' => true, '--show' => 'T1'] + $expect, ['APPLY']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Backup verified', $out);
        $this->assertStringContainsString('Post-check', $out);
        $this->assertMatchesRegularExpression('/SHOW T1 .*DA 7,749 \| TR 324 \| Gross 8,073 \| CPF Arr \(DA CPF\) 969 \| Net arrears 7,104/', $out);
        $this->assertCount(1, glob($this->backupDir.DIRECTORY_SEPARATOR.'*.dump'));

        $r = $this->rows();
        foreach (['T1' => [7749, 324, 8073, 969, 7104], 'T2' => [16443, 0, 16443, 0, 16443], 'T3' => [5769, 324, 6093, 731, 5362]] as $c => [$da, $tr, $g, $cpf, $net]) {
            $gm = $r[$c]['gm'];
            $this->assertEquals([$da, $tr, $g, $cpf, $net], [$gm['daArrearsPaid'], $gm['transportArrearsPaid'], $gm['grossArrear'], $gm['cpfArrear'], $gm['netArrear']], "$c arrears");
            $this->assertEquals($cpf, $r[$c]['row']['cpfArrear'], "$c row-level CPF Arr");
            $this->assertEquals($gm['totalEarnings'] - $gm['totalDeductions'], $gm['netSalary'], "$c net = gross - deductions");
            $this->assertEquals($gm['netSalary'], $r[$c]['net_pay'], "$c stored net pay column");
        }
        $this->assertEquals(3, DB::table('cirt_payroll_draft_audits')->where('payroll_draft_id', $this->draftId)->where('action', 'employee_updated')->count());
        $log = DB::table('cirt_activity_logs')->where('company_id', $this->world->company)->where('action', 'payroll.draft_arrears_reimported')->first();
        $this->assertNotNull($log);
        $this->assertSame(1700.0, (float) json_decode($log->new_value, true)['cpf']);
        $this->assertSame(2, (int) DB::table('cirt_payroll_drafts')->where('id', $this->draftId)->value('version'));

        $after = $this->rows();
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--apply' => true] + $expect, ['APPLY']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Nothing to change', $out);
        $this->assertSame($after, $this->rows(), 'second run: nothing changed');
        $this->assertCount(1, glob($this->backupDir.DIRECTORY_SEPARATOR.'*.dump'), 'no second backup');
    }

    public function test_a_csv_cpf_that_disagrees_with_the_rule_is_refused(): void
    {
        $this->writeCsv('1973');   // the CSV charges CPF to T2, who pays no regular CPF
        $before = $this->rows();
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--apply' => true], ['APPLY']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('REFUSING', $out);
        $this->assertStringContainsString('the app derives 0', $out);
        $this->assertSame($before, $this->rows());
    }

    public function test_anything_but_apply_stops_and_unexpected_totals_roll_back(): void
    {
        $this->writeCsv();
        $before = $this->rows();
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--apply' => true], ['apply']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Stopped by you', $out);
        [$code, $out] = $this->runCommand(['--allow-unmatched' => true, '--expect-cpf' => '1734'], []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('EXPECTED DA CPF 1,734', $out);
        $this->assertSame($before, $this->rows());
    }
}

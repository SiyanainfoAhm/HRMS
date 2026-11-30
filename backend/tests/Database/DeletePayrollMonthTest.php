<?php

namespace Tests\Database;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * payroll:delete-month on the synthetic TestWorld (generated Aug / Sep / Oct 2026): a dry run changes nothing; the apply
 * (typed DELETE OCTOBER 2026, own pg_dump) removes October's period, payslips, monthly rows, drafts and its arrear batch,
 * sets an earlier arrear line that October paid back to UNPAID, keeps Aug / Sep, and records one Payroll Reset entry.
 * A month with a later generated month is refused.
 */
final class DeletePayrollMonthTest extends DatabaseTestCase
{
    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'delete-month-test-'.Str::random(6);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->backupDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) @unlink($f);
        @rmdir($this->backupDir);
        parent::tearDown();
    }

    private function runCommand(int $month, array $opts = [], array $inputs = []): array
    {
        $tester = new CommandTester($this->app->make(Kernel::class)->all()['payroll:delete-month']);
        $tester->setInputs($inputs);
        $admin = DB::table('cirt_users')->where('id', $this->world->adminId)->value('email');
        $code = $tester->execute(['--year' => 2026, '--month' => $month, '--user' => $admin, '--company' => $this->world->company, '--backup-dir' => $this->backupDir] + $opts);

        return [$code, $tester->getDisplay()];
    }

    /** A September arrear line that October paid, and October's own arrear batch. */
    private function seedArrears(): array
    {
        $c = $this->world->company;
        $emp = $this->world->employees[0]['id'];
        $event = (string) Str::uuid();
        DB::table('cirt_da_revision_events')->insert(['id' => $event, 'company_id' => $c, 'old_da_percent' => 60, 'new_da_percent' => 63, 'effective_from' => '2026-07-01']);
        $batch = fn (int $runMonth, string $period, string $status) => tap((string) Str::uuid(), fn ($id) => DB::table('cirt_payroll_arrear_batches')->insert([
            'id' => $id, 'company_id' => $c, 'payroll_period_id' => $period, 'da_revision_event_id' => $event, 'run_month' => $runMonth, 'run_year' => 2026,
            'arrear_from' => '2026-07-01', 'arrear_to' => '2026-07-31', 'status' => $status,
        ]));
        $sepBatch = $batch(9, $this->world->periods['sep'], 'finalized');
        $octBatch = $batch(10, $this->world->periods['oct'], 'finalized');
        $octMonthly = (string) DB::table('cirt_monthly_payroll')->where('payroll_period_id', $this->world->periods['oct'])->where('employee_user_id', $emp)->value('id');
        $line = fn (string $batchId, array $extra) => tap((string) Str::uuid(), fn ($id) => DB::table('cirt_payroll_arrear_lines')->insert($extra + [
            'id' => $id, 'arrear_batch_id' => $batchId, 'employee_user_id' => $emp, 'company_id' => $c, 'arrear_month' => 7, 'arrear_year' => 2026,
            'da_arrear' => 1293, 'gross_arrear' => 1293, 'net_arrear' => 1138, 'cpf_arrear' => 155, 'da_revision_event_id' => $event,
        ]));
        $paidByOct = $line($sepBatch, [
            'status' => 'PAID', 'is_locked' => true, 'payroll_period_id' => $this->world->periods['oct'], 'paid_in_period_id' => $this->world->periods['oct'],
            'paid_in_payroll_id' => $octMonthly, 'paid_in_month' => '2026-10-01', 'paid_at' => now(), 'included_in_payroll_period_id' => $this->world->periods['oct'],
            'included_in_month' => 10, 'included_in_year' => 2026, 'included_in_payroll_id' => $octMonthly,
        ]);
        $octLine = $line($octBatch, ['arrear_month' => 8, 'status' => 'PAID', 'is_locked' => true, 'payroll_period_id' => $this->world->periods['oct'], 'paid_in_period_id' => $this->world->periods['oct']]);

        return [$paidByOct, $octLine, $octBatch];
    }

    private function counts(): array
    {
        return [
            'periods' => DB::table('cirt_payroll_periods')->where('company_id', $this->world->company)->count(),
            'payslips' => DB::table('cirt_payslips')->where('company_id', $this->world->company)->count(),
            'monthly' => DB::table('cirt_monthly_payroll')->where('company_id', $this->world->company)->count(),
            'lines' => DB::table('cirt_payroll_arrear_lines')->where('company_id', $this->world->company)->count(),
        ];
    }

    public function test_dry_run_then_apply_deletes_october_only_and_unpays_its_arrears(): void
    {
        [$paidByOct, $octLine, $octBatch] = $this->seedArrears();
        DB::table('cirt_payroll_drafts')->insert(['id' => (string) Str::uuid(), 'company_id' => $this->world->company, 'payroll_year' => 2026, 'payroll_month' => 10, 'status' => 'finalized', 'version' => 3]);
        $employees = count($this->world->employees);
        $before = $this->counts();

        [$code, $out] = $this->runCommand(10);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Dry run', $out);
        $this->assertStringContainsString('earlier arrear lines set back to UNPAID', $out);
        $this->assertSame($before, $this->counts(), 'dry run: nothing changed');

        [$code, $out] = $this->runCommand(10, ['--apply' => true], ['DELETE OCTOBER']);
        $this->assertSame(1, $code, 'a wrong confirmation stops');
        $this->assertSame($before, $this->counts());

        [$code, $out] = $this->runCommand(10, ['--apply' => true], ['DELETE OCTOBER 2026']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Backup verified', $out);

        $after = $this->counts();
        $this->assertSame($before['periods'] - 1, $after['periods'], 'October period gone, Aug / Sep kept');
        $this->assertSame($before['payslips'] - $employees, $after['payslips']);
        $this->assertSame($before['monthly'] - $employees, $after['monthly']);
        $this->assertSame(0, DB::table('cirt_monthly_payroll')->whereDate('month_year', '2026-10-01')->where('company_id', $this->world->company)->count());
        $this->assertSame(0, DB::table('cirt_payroll_drafts')->where('company_id', $this->world->company)->where('payroll_year', 2026)->where('payroll_month', 10)->count());
        $this->assertSame(0, DB::table('cirt_payroll_arrear_batches')->where('id', $octBatch)->count());
        $this->assertSame(0, DB::table('cirt_payroll_arrear_lines')->where('id', $octLine)->count());

        $line = DB::table('cirt_payroll_arrear_lines')->where('id', $paidByOct)->first();
        $this->assertSame('UNPAID', $line->status);
        $this->assertFalse((bool) $line->is_locked);
        $this->assertSame($this->world->periods['sep'], $line->payroll_period_id, 'back on its own batch period');
        foreach (['paid_in_period_id', 'paid_in_payroll_id', 'paid_in_month', 'paid_at', 'included_in_payroll_period_id', 'included_in_month', 'included_in_year', 'included_in_payroll_id'] as $col) {
            $this->assertNull($line->{$col}, $col);
        }

        $log = DB::table('cirt_activity_logs')->where('company_id', $this->world->company)->where('action', 'payroll.reset')->first();
        $this->assertNotNull($log);
        $this->assertSame(10, (int) $log->payroll_month);

        [$code, $out] = $this->runCommand(10);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to delete for October 2026', $out, 'second run finds nothing');
    }

    public function test_a_month_with_a_later_generated_month_is_refused(): void
    {
        $before = $this->counts();
        [$code, $out] = $this->runCommand(9, ['--apply' => true], ['DELETE SEPTEMBER 2026']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('later month (October 2026)', $out);
        $this->assertSame($before, $this->counts());
    }

    public function test_a_locked_month_is_refused(): void
    {
        DB::table('cirt_payroll_periods')->where('id', $this->world->periods['oct'])->update(['is_locked' => true]);
        [$code, $out] = $this->runCommand(10);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is locked', $out);
    }
}

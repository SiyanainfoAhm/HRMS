<?php

namespace Tests\Database;

use App\Services\PayrollDraftService;
use App\Services\PayrollFieldService;
use Illuminate\Validation\ValidationException;
use App\Services\PostPayrollDownloadService;
use App\Support\PayrollExportTotals;
use App\Support\PayrollFieldRegistry;
use App\Support\PayrollTotals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Special Pay" (SP Pay) and "Std Licence Fee" are retired: quarter rent is the Quarter Rent line and every special
 * amount is in Special Allowance. Nothing reads, writes, totals, seeds or exports them any more, and the database has
 * no column for them (migration 2026_11_06_100000).
 */
final class RetiredPayrollFieldsTest extends DatabaseTestCase
{
    public function test_the_seven_columns_and_the_two_field_definitions_are_gone(): void
    {
        foreach (['cirt_monthly_payroll' => ['sp_pay_actual', 'sp_pay_paid', 'std_licence_fee_amount'],
            'cirt_payroll_master' => ['standard_licence_fee', 'std_licence_fee_default'],
            'cirt_payroll_master_history' => ['standard_licence_fee', 'std_licence_fee_default']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} is dropped");
            }
        }
        $this->assertSame(0, DB::table('cirt_payroll_field_definitions')->whereIn('field_key', ['sp_pay', 'standard_licence_fee'])->count());
    }

    public function test_no_registry_total_or_export_list_carries_them(): void
    {
        $seeded = array_column(PayrollFieldRegistry::systemFieldDefinitions(), 'field_key');
        $this->assertNotContains('sp_pay', $seeded);
        $this->assertNotContains('standard_licence_fee', $seeded);
        $this->assertNotContains('sp_pay', PayrollFieldRegistry::EXTRA_CPF_BASIS_KEYS);
        $this->assertNotContains('sp_pay', PayrollFieldRegistry::MASTER_VALUE_SYSTEM_KEYS);
        $this->assertNotContains('spPayPaid', PayrollTotals::EARNING_KEYS);
        $this->assertNotContains('stdLicenceFee', PayrollTotals::DEDUCTION_KEYS);
        $this->assertNotContains('sp_pay_paid', (new \ReflectionClassConstant(PayrollExportTotals::class, 'EARNING_COLUMNS'))->getValue());
        $this->assertNotContains('std_licence_fee_amount', (new \ReflectionClassConstant(PayrollExportTotals::class, 'DEDUCTION_COLUMNS'))->getValue());
        $this->assertArrayNotHasKey('sp.pay', PostPayrollDownloadService::PAYBILL_EARNINGS);
        $this->assertArrayNotHasKey('Std.Lic.Fee', PostPayrollDownloadService::PAYBILL_DEDUCTIONS);
    }

    public function test_a_leftover_key_in_an_old_draft_does_not_reach_the_totals(): void
    {
        $svc = app(PayrollDraftService::class);
        $m = new \ReflectionMethod($svc, 'recalculateDraftTotals');
        $m->setAccessible(true);
        $payload = ['governmentMonthly' => ['basicPaid' => 1000, 'spPayPaid' => 500, 'customEarnings' => ['special_allowance' => 200],
            'deductions' => ['pt' => 100, 'stdLicenceFee' => 50]]];
        $out = $m->invoke($svc, $payload, []);
        $this->assertEquals(1200, $out['governmentMonthly']['totalEarnings'], 'Basic + Special Allowance only');
        $this->assertEquals(100, $out['governmentMonthly']['totalDeductions'], 'PT only');
    }
    public function test_telephone_allowance_is_not_seeded_any_more(): void
    {
        app(PayrollFieldService::class)->listFields($this->world->company);
        $this->assertSame(0, DB::table('cirt_payroll_field_definitions')->where('company_id', $this->world->company)->where('field_key', 'telephone_allowance')->count());
    }

    public function test_dropdown_is_refused_for_earnings_and_deductions_only(): void
    {
        $svc = app(PayrollFieldService::class);
        foreach (['earnings', 'deductions'] as $group) {
            try {
                $svc->createField($this->world->company, ['field_label' => "DD {$group}", 'field_group' => $group, 'field_type' => 'dropdown', 'dropdown_options' => ['a', 'b']]);
                $this->fail("dropdown must be refused for {$group}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('field_type', $e->errors());
            }
        }
        $ok = $svc->createField($this->world->company, ['field_label' => 'DD basic', 'field_group' => 'basic', 'field_type' => 'dropdown', 'dropdown_options' => ['a', 'b']]);
        $this->assertSame('dropdown', $ok['fieldType'], 'other groups keep the Dropdown type');

        $number = $svc->createField($this->world->company, ['field_label' => 'Plain earning', 'field_group' => 'earnings', 'field_type' => 'number']);
        try {
            $svc->updateField($this->world->company, $number['id'], ['field_type' => 'dropdown']);
            $this->fail('changing an earning to dropdown must be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('field_type', $e->errors());
        }
    }

    public function test_an_older_dropdown_deduction_can_still_be_deactivated_or_changed_to_number(): void
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('cirt_payroll_field_definitions')->insert([
            'id' => $id, 'company_id' => $this->world->company, 'field_label' => 'Old dropdown deduction', 'field_key' => 'old_dd_deduction', 'field_group' => 'deductions',
            'field_type' => 'dropdown', 'calculation_type' => 'manual_entry', 'is_required' => false, 'show_in_payroll_master' => false, 'show_in_run_payroll' => true,
            'show_in_salary_slip' => true, 'include_in_total_earnings' => false, 'include_in_total_deductions' => true, 'is_system' => false, 'is_active' => true,
            'display_order' => 500, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $svc = app(PayrollFieldService::class);
        $svc->updateField($this->world->company, $id, ['is_active' => false]);
        $this->assertSame(0, (int) DB::table('cirt_payroll_field_definitions')->where('id', $id)->value('is_active'));
        $svc->updateField($this->world->company, $id, ['field_type' => 'number']);
        $this->assertSame('number', DB::table('cirt_payroll_field_definitions')->where('id', $id)->value('field_type'));
    }
    public function test_telephone_migration_refuses_a_non_zero_value_and_strips_a_zero_key_from_a_draft(): void
    {
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_06_200000_remove_telephone_allowance_field.php';
        $row = DB::table('cirt_payroll_draft_employees')->join('cirt_payroll_drafts as d', 'd.id', '=', 'cirt_payroll_draft_employees.payroll_draft_id')
            ->where('d.company_id', $this->world->company)->first(['cirt_payroll_draft_employees.id as rid', 'cirt_payroll_draft_employees.row_payload as payload']);
        $this->assertNotNull($row, 'TestWorld seeds a draft row');
        $p = json_decode($row->payload, true);
        $p['governmentMonthly']['customEarnings']['telephone_allowance'] = 350;
        DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->update(['row_payload' => json_encode($p)]);
        try {
            $migration->up();
            $this->fail('a non-zero Telephone Allowance must stop the migration');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('telephone_allowance = 350', $e->getMessage());
        }
        $this->assertStringContainsString('telephone_allowance', DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->value('row_payload'), 'refused: nothing changed');

        $p['governmentMonthly']['customEarnings']['telephone_allowance'] = 0;
        DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->update(['row_payload' => json_encode($p)]);
        $migration->up();
        $this->assertStringNotContainsString('telephone_allowance', DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->value('row_payload'));
    }
    public function test_the_audit_command_catches_telephone_allowance_in_a_draft_and_in_generated_payroll(): void
    {
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'), 'a clean database passes');

        $row = DB::table('cirt_payroll_draft_employees')->join('cirt_payroll_drafts as d', 'd.id', '=', 'cirt_payroll_draft_employees.payroll_draft_id')
            ->where('d.company_id', $this->world->company)->first(['cirt_payroll_draft_employees.id as rid', 'cirt_payroll_draft_employees.row_payload as payload']);
        $p = json_decode($row->payload, true);
        $p['governmentMonthly']['customEarnings']['telephone_allowance'] = 350;
        DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->update(['row_payload' => json_encode($p)]);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'));
        $this->assertStringContainsString('telephone_allowance = 350', \Illuminate\Support\Facades\Artisan::output());
        $p['governmentMonthly']['customEarnings']['telephone_allowance'] = 0;
        DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->update(['row_payload' => json_encode($p)]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'), 'a zero key is fine');

        // Generated (finalized) payroll: a custom earning bag with an amount.
        $id = DB::table('cirt_monthly_payroll')->where('company_id', $this->world->company)->value('id');
        DB::table('cirt_monthly_payroll')->where('id', $id)->update(['custom_earnings' => json_encode(['telephone_allowance' => 200])]);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'));
        $this->assertStringContainsString('cirt_monthly_payroll.custom_earnings', \Illuminate\Support\Facades\Artisan::output());
        DB::table('cirt_monthly_payroll')->where('id', $id)->update(['custom_earnings' => json_encode(['telephone_allowance' => 0])]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'));

        // A stored employee value against the field.
        DB::table('cirt_payroll_field_values')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'company_id' => $this->world->company, 'employee_id' => $this->world->employees[0]['id'], 'payroll_master_id' => $this->world->employees[0]['master'],
            'field_definition_id' => (string) \Illuminate\Support\Str::uuid(), 'field_key' => 'telephone_allowance', 'field_value' => '500', 'recurrence' => 'recurring', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('payroll:retired-fields-audit'));
        $this->assertStringContainsString("telephone_allowance, master", \Illuminate\Support\Facades\Artisan::output());
    }
    public function test_a_non_zero_advance_is_reported_for_information_and_never_fails_the_audit(): void
    {
        $art = \Illuminate\Support\Facades\Artisan::class;
        $this->assertSame(0, $art::call('payroll:retired-fields-audit'));
        $this->assertStringContainsString('no non-zero Advance anywhere', $art::output());

        $masterId = $this->world->employees[0]['master'];
        DB::table('cirt_payroll_master')->where('id', $masterId)->update(['advance' => 250]);
        $this->assertSame(0, $art::call('payroll:retired-fields-audit'), 'Advance never changes the exit code');
        $out = $art::output();
        $this->assertStringContainsString('information only', $out);
        $this->assertStringContainsString('cirt_payroll_master.advance = 250', $out);

        $row = DB::table('cirt_payroll_draft_employees')->join('cirt_payroll_drafts as d', 'd.id', '=', 'cirt_payroll_draft_employees.payroll_draft_id')
            ->where('d.company_id', $this->world->company)->first(['cirt_payroll_draft_employees.id as rid', 'cirt_payroll_draft_employees.row_payload as payload']);
        $p = json_decode($row->payload, true);
        $p['governmentMonthly']['customDeductions']['advance'] = 75;
        DB::table('cirt_payroll_draft_employees')->where('id', $row->rid)->update(['row_payload' => json_encode($p)]);
        $this->assertSame(0, $art::call('payroll:retired-fields-audit'));
        $this->assertStringContainsString('customDeductions.advance = 75', $art::output());
    }
    public function test_draft_totals_command_is_read_only_and_prints_stored_and_shown_totals(): void
    {
        $before = DB::table('cirt_payroll_draft_employees')->orderBy('id')->pluck('row_payload', 'id')->all();
        $art = \Illuminate\Support\Facades\Artisan::class;
        $this->assertSame(0, $art::call('payroll:draft-totals', ['--year' => 2030, '--month' => 1]));
        $out = $art::output();
        $this->assertStringContainsString('Draft 2030-01', $out);
        $this->assertStringContainsString('stored :', $out);
        $this->assertStringContainsString('shown  :', $out);
        $this->assertSame(0, $art::call('payroll:draft-totals', ['--year' => 2031, '--month' => 1]));
        $this->assertStringContainsString('No open draft for 2031-01', $art::output());
        $this->assertSame($before, DB::table('cirt_payroll_draft_employees')->orderBy('id')->pluck('row_payload', 'id')->all(), 'nothing was written');
    }
}

<?php

namespace Tests\Database;

use App\Services\PayrollFieldService;
use App\Services\PostPayrollDownloadService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Settings > Payroll Fields > "Show in Excel exports" for Paybill and Division-Wise, and a working "Include in total deductions".
 * TestWorld: three generated months of 2026 (Aug, Sep, Oct), a few employees, rolled back after each test.
 */
final class ExcelVisibilityTest extends DatabaseTestCase
{
    private const YM = 202609;

    private PostPayrollDownloadService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new PostPayrollDownloadService;
        // A Uniform, Welfare and CPF Arr amount on every September row, with the totals kept in step.
        DB::table('cirt_monthly_payroll')->where('company_id', $this->world->company)->whereDate('month_year', '2026-09-01')->update([
            'uniform_allowance_paid' => 500, 'welfare_amount' => 40, 'cpf_arrear' => 100,
            'total_earnings' => DB::raw('total_earnings + 500'), 'total_deductions' => DB::raw('total_deductions + 40 + 100'),
        ]);
    }

    private function rows(): array
    {
        return $this->svc->rows($this->world->company, self::YM, self::YM);
    }

    /** @return array{0: list<string>, 1: list<array<string, mixed>>} header row and the data rows keyed by header */
    private function paybill(array $hidden): array
    {
        $path = $this->svc->save($this->svc->buildPaybill($this->rows(), self::YM, $hidden));
        $ws = IOFactory::load($path)->getSheetByName('Paybill');
        unlink($path);
        $maxCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestDataColumn());
        $heads = [];
        for ($c = 1; $c <= $maxCol; $c++) $heads[$c] = (string) $ws->getCell([$c, 3])->getValue();
        $data = [];
        for ($r = 4; $r <= 3 + count($this->rows()); $r++) {
            $row = [];
            foreach ($heads as $c => $h) $row[$h] = $ws->getCell([$c, $r])->getValue();
            $data[] = $row;
        }

        return [array_values($heads), $data];
    }

    public function test_hidden_field_keys_come_from_the_settings_and_default_to_none(): void
    {
        $this->assertSame([], $this->svc->hiddenExcelFieldKeys($this->world->company));
        DB::table('cirt_payroll_field_definitions')->where('company_id', $this->world->company)->where('field_key', 'uniform_allowance')->update(['show_in_excel_exports' => false]);
        $this->assertSame(['uniform_allowance'], $this->svc->hiddenExcelFieldKeys($this->world->company));
    }

    public function test_paybill_is_unchanged_when_nothing_is_hidden(): void
    {
        $this->assertSame($this->paybill([]), $this->paybill(['some_custom_field_not_in_paybill']));
    }

    public function test_paybill_hidden_earning_leaves_its_column_and_folds_into_custom_earnings(): void
    {
        [$baseHead, $base] = $this->paybill([]);
        [$head, $hidden] = $this->paybill(['uniform_allowance']);
        $this->assertContains('UNIFORM', $baseHead);
        $this->assertNotContains('UNIFORM', $head);
        $this->assertSame(array_values(array_diff($baseHead, ['UNIFORM'])), $head, 'only the UNIFORM column is gone');
        foreach ($base as $i => $row) {
            $this->assertEquals(500, $row['UNIFORM']);
            $this->assertEquals($row['Custom Earnings'] + 500, $hidden[$i]['Custom Earnings'], 'the amount moves into Custom Earnings');
            $this->assertEquals($row['Tot. Pay'], $hidden[$i]['Tot. Pay'], 'Tot. Pay unchanged');
            $this->assertEquals($row['Net Pay'], $hidden[$i]['Net Pay']);
        }
    }

    public function test_paybill_hidden_deductions_fold_into_custom_deductions_and_cpf_arr_follows_its_field(): void
    {
        [, $base] = $this->paybill([]);
        [$head, $hidden] = $this->paybill(['welfare', 'cpf_arrears']);
        $this->assertNotContains('WEL', $head);
        $this->assertNotContains('CPF Arr', $head);
        foreach ($base as $i => $row) {
            $this->assertEquals($row['Custom Deductions'] + $row['WEL'] + $row['CPF Arr'], $hidden[$i]['Custom Deductions']);
            $this->assertEquals($row['TOT.DED.'], $hidden[$i]['TOT.DED.']);
        }
    }

    public function test_paybill_zero_field_just_disappears(): void
    {
        DB::table('cirt_monthly_payroll')->where('company_id', $this->world->company)->whereDate('month_year', '2026-09-01')->update(['uniform_allowance_paid' => 0, 'total_earnings' => DB::raw('total_earnings - 500')]);
        [$baseHead, $base] = $this->paybill([]);
        [$head, $hidden] = $this->paybill(['uniform_allowance']);
        $this->assertSame(array_values(array_diff($baseHead, ['UNIFORM'])), $head);
        foreach ($base as $i => $row) {
            unset($row['UNIFORM']);
            $this->assertEquals($row, $hidden[$i], 'every other cell identical');
        }
    }

    public function test_division_wise_keeps_totals_and_drops_cpf_columns_with_their_fields(): void
    {
        $names = $this->svc->settingsDivisionNames($this->world->company);
        $full = $this->svc->divisionWiseTable($this->rows(), $names);
        $this->assertSame($full, $this->svc->divisionWiseTable($this->rows(), $names, []), 'nothing hidden: unchanged');
        $this->assertSame($full, $this->svc->divisionWiseTable($this->rows(), $names, ['uniform_allowance']), 'Uniform has no Division-Wise column: unchanged');

        $noCpf = $this->svc->divisionWiseTable($this->rows(), $names, ['cpf']);
        $this->assertSame(['Division', 'Employee Code', 'Name', 'Designation', 'Pay Level', 'Month', 'Year', 'Category', 'Gross Salary', 'Total Deductions', 'Net Pay', 'DA CPF'], $noCpf['headers']);
        $this->assertSame([8, 9, 10, 11], $noCpf['moneyColumns']);
        $this->assertSame(array_slice($full['totals'], 0, 11), array_slice($noCpf['totals'], 0, 11), 'Gross / Deductions / Net totals unchanged');
        $this->assertCount(count($noCpf['headers']), $noCpf['rows'][0]);

        $noArr = $this->svc->divisionWiseTable($this->rows(), $names, ['cpf_arrears']);
        $this->assertSame(['Division', 'Employee Code', 'Name', 'Designation', 'Pay Level', 'Month', 'Year', 'Category', 'Gross Salary', 'Total Deductions', 'Net Pay', 'CPF'], $noArr['headers']);

        $path = $this->svc->save($this->svc->buildDivisionWise($this->rows(), self::YM, $names, ['cpf']));
        $wb = IOFactory::load($path);
        unlink($path);
        $this->assertSame(['Division-Wise', 'Division', 'Count', 'Pay Level'], $wb->getSheetNames(), 'still a full workbook');
        $this->assertNotContains('CPF', array_map(fn ($c) => $wb->getSheetByName('Division')->getCell([$c, 3])->getValue(), range(1, 9)), 'the Division sheet CPF block follows the cpf field');
    }

    public function test_a_deductions_field_follows_its_include_tick_and_numeric_statutory_is_always_deducted(): void
    {
        $svc = app(PayrollFieldService::class);
        $ticked = $svc->createField($this->world->company, ['field_label' => 'Club ticked', 'field_group' => 'deductions', 'field_type' => 'number', 'include_in_total_deductions' => true]);
        $unticked = $svc->createField($this->world->company, ['field_label' => 'Club unticked', 'field_group' => 'deductions', 'field_type' => 'number', 'include_in_total_deductions' => false]);
        $defaulted = $svc->createField($this->world->company, ['field_label' => 'Club default', 'field_group' => 'deductions', 'field_type' => 'number']);
        $statutory = $svc->createField($this->world->company, ['field_label' => 'Stat amount', 'field_group' => 'statutory', 'field_type' => 'number', 'include_in_total_deductions' => false]);
        $this->assertTrue($ticked['includeInTotalDeductions']);
        $this->assertFalse($unticked['includeInTotalDeductions'], 'an unticked Deductions field stays unticked');
        $this->assertTrue($defaulted['includeInTotalDeductions'], 'default for a new Deductions field is ticked');
        $this->assertTrue($statutory['includeInTotalDeductions'], 'numeric Statutory is always deducted');

        $bag = $svc->customDeductionsForTotal($this->world->company, [
            $ticked['fieldKey'] => '100', $unticked['fieldKey'] => '50', $statutory['fieldKey'] => '30',
        ]);
        $this->assertSame([$ticked['fieldKey'] => 100.0, $statutory['fieldKey'] => 30.0], $bag, 'the unticked field is not in the deductions total');

        $updated = $svc->updateField($this->world->company, $unticked['id'], ['include_in_total_deductions' => true]);
        $this->assertTrue($updated['includeInTotalDeductions']);
        $off = $svc->updateField($this->world->company, $ticked['id'], ['include_in_total_deductions' => false]);
        $this->assertFalse($off['includeInTotalDeductions'], 'can be unticked again');
    }

    public function test_show_in_excel_exports_is_saved_listed_and_defaults_to_ticked(): void
    {
        $svc = app(PayrollFieldService::class);
        $new = $svc->createField($this->world->company, ['field_label' => 'Excel default', 'field_group' => 'earnings', 'field_type' => 'number']);
        $this->assertTrue($new['showInExcelExports']);
        $off = $svc->updateField($this->world->company, $new['id'], ['showInExcelExports' => false]);
        $this->assertFalse($off['showInExcelExports']);
        $system = (array) DB::table('cirt_payroll_field_definitions')->where('company_id', $this->world->company)->where('field_key', 'uniform_allowance')->first();
        $this->assertTrue((bool) $system['show_in_excel_exports'], 'every existing field is ticked');
        $changed = $svc->updateField($this->world->company, $system['id'], ['show_in_excel_exports' => false]);
        $this->assertFalse($changed['showInExcelExports'], 'a system field can be unticked too');
        $this->assertContains('Excel default', array_column($svc->listFields($this->world->company), 'fieldLabel'));
    }
}

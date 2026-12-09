<?php

namespace Tests\Database;

use App\Http\Controllers\Api\V1\PayrollBankLetterController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Models\HrmsUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Bank Letter of a GENERATED month (TestWorld October 2026). The generated Run Payroll rows used to carry no bank details,
 * so the browser found no account number for anyone and refused every format. Each row now has the account from the
 * payslip (saved at Generate), else the current Payroll Master, else the employee's own saved bank details; the letter
 * downloads as a Word file that opens and lists every account. An employee with no account anywhere is named, nothing else.
 */
final class GeneratedBankLetterTest extends DatabaseTestCase
{
    private const YEAR = 2026;
    private const MONTH = 10;

    private function admin(): HrmsUser
    {
        return HrmsUser::query()->findOrFail($this->world->adminId);
    }

    /** @return array<string, array<string, mixed>> generated October rows keyed by employee code */
    private function generatedRows(): array
    {
        $request = Request::create('/api/v1/payroll/run', 'GET', ['year' => self::YEAR, 'month' => self::MONTH, 'runDay' => 31, 'all' => 1]);
        $request->setUserResolver(fn () => $this->admin());
        $res = app(PayrollController::class)->runPreview($request);
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $preview = $res->getData(true)['preview'];
        $this->assertTrue((bool) ($preview['alreadyRun'] ?? false), 'October is a generated month');

        return collect($preview['rows'])->keyBy('employeeCode')->all();
    }

    /** The body the browser sends (mapRowToBankLetterEmployee). */
    private function letter(array $rows)
    {
        $employees = array_values(array_map(fn ($r) => [
            'employeeUserId' => $r['employeeUserId'], 'employeeCode' => $r['employeeCode'], 'employeeName' => $r['employeeName'],
            'bankAccountNumber' => preg_replace('/\s+/', '', (string) ($r['bankAccountNumber'] ?? '')), 'netPay' => $r['netPay'],
        ], $rows));
        $request = Request::create('/api/v1/payroll/bank-letter', 'POST', [
            'year' => self::YEAR, 'month' => self::MONTH, 'source' => 'finalized', 'employeeCount' => count($employees), 'employees' => $employees,
        ]);
        $request->setUserResolver(fn () => $this->admin());

        return app(PayrollBankLetterController::class)->store($request);
    }

    private function userId(string $code): string
    {
        foreach ($this->world->employees as $e) {
            if ($e['code'] === $code) return $e['id'];
        }
        $this->fail("No test employee {$code}");
    }

    public function test_generated_month_rows_carry_bank_details_and_the_word_letter_downloads(): void
    {
        // T2 added the account on their own profile (Master has none); T3's payslip kept the account from Generate.
        DB::table('cirt_payroll_master')->where('employee_user_id', $this->userId('T2'))->update(['bank_account_number' => null]);
        DB::table('cirt_users')->where('id', $this->userId('T2'))->update(['bank_account_number' => '00123456789012']);
        DB::table('cirt_payslips')->where('employee_user_id', $this->userId('T3'))->where('payroll_period_id', $this->world->periods['oct'])
            ->update(['bank_account_number' => '555566667777']);
        // T5's Master record is closed (no open Master now) and the profile has no account: the Master October was
        // generated from still has it.
        DB::table('cirt_payroll_master')->where('employee_user_id', $this->userId('T5'))->update(['effective_to' => '2026-10-31']);
        DB::table('cirt_users')->where('id', $this->userId('T5'))->update(['bank_account_number' => null]);

        $rows = $this->generatedRows();
        $this->assertSame('900000000001', $rows['T1']['bankAccountNumber'], 'from the Payroll Master');
        $this->assertSame('00123456789012', $rows['T2']['bankAccountNumber'], 'from the employee\'s own saved details, leading zeros kept');
        $this->assertSame('555566667777', $rows['T3']['bankAccountNumber'], 'the account saved on the payslip at Generate');
        $this->assertSame('900000000005', $rows['T5']['bankAccountNumber'], 'from the Master the month was generated from');
        foreach ($rows as $code => $r) {
            $this->assertNotSame('', (string) ($r['bankAccountNumber'] ?? ''), "{$code} has an account");
        }

        $res = $this->letter($rows);
        $this->assertInstanceOf(BinaryFileResponse::class, $res, method_exists($res, 'getContent') ? (string) $res->getContent() : '');
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="Bank Letter Oct 2026.docx"', (string) $res->headers->get('Content-Disposition'));

        // The file is a real Word document: open it and read the table.
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($res->getFile()->getPathname()) === true, 'docx opens');
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($res->getFile()->getPathname());
        foreach (['900000000001', '00123456789012', '555566667777', 'October 2026'] as $text) {
            $this->assertStringContainsString($text, $xml);
        }
        $this->assertStringNotContainsString('${', $xml, 'every placeholder was filled');
    }

    public function test_an_employee_with_no_account_anywhere_is_named(): void
    {
        DB::table('cirt_payroll_master')->where('employee_user_id', $this->userId('T4'))->update(['bank_account_number' => null]);
        DB::table('cirt_users')->where('id', $this->userId('T4'))->update(['bank_account_number' => null]);

        $rows = $this->generatedRows();
        $this->assertNull($rows['T4']['bankAccountNumber']);
        $this->assertSame('900000000001', $rows['T1']['bankAccountNumber'], 'the others still have theirs');

        $res = $this->letter($rows);
        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame('Bank letter cannot be generated. Missing account number for: Test Employee D.', $res->getData(true)['error']);
    }
}

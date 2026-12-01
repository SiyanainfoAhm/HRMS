<?php

namespace App\Services;

use App\Models\HrmsPayrollMaster;
use App\Models\HrmsUser;
use Carbon\Carbon;
use InvalidArgumentException;
use PhpOffice\PhpWord\TemplateProcessor;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PayrollBankLetterService
{
    public const TEMPLATE_RELATIVE = 'templates/Bank Letter.docx';

    /** @var array<int, string> */
    private const MONTH_NAMES = [
        1 => 'January',
        2 => 'February',
        3 => 'March',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'August',
        9 => 'September',
        10 => 'October',
        11 => 'November',
        12 => 'December',
    ];

    /** @var array<int, string> */
    private const SHORT_MONTHS = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'May',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Aug',
        9 => 'Sep',
        10 => 'Oct',
        11 => 'Nov',
        12 => 'Dec',
    ];

    public function templatePath(): string
    {
        return $this->storageAppPath(self::TEMPLATE_RELATIVE);
    }

    public function letterDateNow(): string
    {
        $tz = 'Asia/Kolkata';
        try {
            if (function_exists('app') && app()->bound('config')) {
                $configured = config('app.timezone');
                if (is_string($configured) && $configured !== '') {
                    $tz = $configured;
                }
            }
        } catch (\Throwable) {
            // Unit tests may run without a full Laravel application.
        }

        return Carbon::now($tz)->format('d/m/Y');
    }

    public function salaryMonthLabel(int $month, int $year): string
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid payroll month.');
        }

        return self::MONTH_NAMES[$month].' '.$year;
    }

    public function downloadFilename(int $month, int $year): string
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid payroll month.');
        }

        return 'Bank Letter '.self::SHORT_MONTHS[$month].' '.$year.'.docx';
    }

    /** Indian grouping, whole rupees (App\Support\Money), e.g. 21,39,931 */
    public function formatAmount(float|int|string $amount): string
    {
        $n = \App\Support\Money::roundMoney($amount);
        $negative = $n < 0;
        $n = abs($n);
        $decimals = \App\Support\Money::WHOLE_RUPEES ? 0 : 2;
        $parts = explode('.', number_format($n, $decimals, '.', ''));
        $int = $parts[0];
        $dec = $parts[1] ?? '';
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        if ($rest !== '' && $rest !== false) {
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest.','.$last3;
        } else {
            $int = $last3;
        }

        return ($negative ? '-' : '').$int.($dec !== '' ? '.'.$dec : '');
    }

    /**
     * Normalize and validate employee rows for the bank letter.
     *
     * @param  array<int, array<string, mixed>>  $employees
     * @return array{rows: list<array{employee_user_id: string, employee_code: string, employee_name: string, account_number: string, amount: float}>, total: float}
     */
    public function normalizeEmployees(
        string $companyId,
        array $employees,
        ?int $expectedCount = null,
        bool $skipCompanyCheck = false,
    ): array {
        if ($employees === []) {
            throw new InvalidArgumentException('Bank letter cannot be generated. No employees were provided.');
        }

        if ($expectedCount !== null && count($employees) !== $expectedCount) {
            throw new InvalidArgumentException('Employee count does not match the payroll run.');
        }

        $normalized = [];
        $seen = [];
        $missingAccount = [];
        $missingCode = [];
        $missingName = [];
        $missingAmount = [];
        $invalidAmount = [];
        $userIds = [];

        foreach ($employees as $index => $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException('Invalid employee row at index '.$index.'.');
            }

            $uid = trim((string) ($row['employeeUserId'] ?? $row['employee_user_id'] ?? ''));
            $code = trim((string) ($row['employeeCode'] ?? $row['employee_code'] ?? ''));
            $name = trim((string) ($row['employeeName'] ?? $row['employee_name'] ?? ''));
            $account = $this->accountAsText(
                $row['bankAccountNumber'] ?? $row['bank_account_number'] ?? $row['accountNumber'] ?? $row['account_number'] ?? null
            );

            $amountRaw = $row['netPay']
                ?? $row['net_pay']
                ?? $row['amount']
                ?? null;
            if ($amountRaw === null && is_array($row['governmentMonthly'] ?? null)) {
                $gm = $row['governmentMonthly'];
                $amountRaw = $gm['netSalary'] ?? $gm['net_salary'] ?? null;
            }
            if ($amountRaw === null && is_array($row['government_monthly'] ?? null)) {
                $gm = $row['government_monthly'];
                $amountRaw = $gm['netSalary'] ?? $gm['net_salary'] ?? null;
            }

            if ($uid === '') {
                throw new InvalidArgumentException('Each employee must include employee_user_id.');
            }
            if (isset($seen[$uid])) {
                throw new InvalidArgumentException('Duplicate employee_user_id in bank letter request.');
            }
            $seen[$uid] = true;
            $userIds[] = $uid;

            if ($code === '') {
                $missingCode[] = $name !== '' ? $name : $uid;
            }
            if ($name === '') {
                $missingName[] = $code !== '' ? $code : $uid;
            }
            if ($account === '') {
                $missingAccount[] = $name !== '' ? $name : ($code !== '' ? $code : $uid);
            }

            if ($amountRaw === null || $amountRaw === '') {
                $missingAmount[] = $name !== '' ? $name : ($code !== '' ? $code : $uid);
                $amount = null;
            } else {
                $amount = \App\Support\Money::roundMoney($amountRaw);
                if (! is_finite($amount) || $amount < 0) {
                    $invalidAmount[] = $name !== '' ? $name : $uid;
                }
            }

            $normalized[] = [
                'employee_user_id' => $uid,
                'employee_code' => $code,
                'employee_name' => $name,
                'account_number' => $account,
                'amount' => $amount ?? 0.0,
            ];
        }

        if ($missingAccount !== []) {
            throw new InvalidArgumentException(
                'Bank letter cannot be generated. Missing account number for: '.implode(', ', $missingAccount).'.'
            );
        }
        if ($missingCode !== []) {
            throw new InvalidArgumentException(
                'Bank letter cannot be generated. Missing employee ID for: '.implode(', ', $missingCode).'.'
            );
        }
        if ($missingName !== []) {
            throw new InvalidArgumentException(
                'Bank letter cannot be generated. Missing employee name for: '.implode(', ', $missingName).'.'
            );
        }
        if ($missingAmount !== []) {
            throw new InvalidArgumentException(
                'Bank letter cannot be generated. Missing net salary for: '.implode(', ', $missingAmount).'.'
            );
        }
        if ($invalidAmount !== []) {
            throw new InvalidArgumentException(
                'Bank letter cannot be generated. Invalid net salary for: '.implode(', ', $invalidAmount).'.'
            );
        }

        if (! $skipCompanyCheck) {
            $this->assertEmployeesBelongToCompany($companyId, $userIds);
        }

        $total = 0.0;
        foreach ($normalized as $row) {
            $total += $row['amount'];
        }

        return [
            'rows' => $normalized,
            'total' => \App\Support\Money::roundMoney($total),
        ];
    }

    /**
     * @param  list<string>  $userIds
     */
    public function assertEmployeesBelongToCompany(string $companyId, array $userIds): void
    {
        $unique = array_values(array_unique($userIds));
        $found = HrmsUser::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $unique)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $foundSet = array_fill_keys($found, true);
        $missing = [];
        foreach ($unique as $uid) {
            if (! isset($foundSet[$uid])) {
                $inMaster = HrmsPayrollMaster::query()
                    ->where('company_id', $companyId)
                    ->where(function ($q) use ($uid) {
                        $q->where('employee_user_id', $uid)->orWhere('user_id', $uid);
                    })
                    ->exists();
                if (! $inMaster) {
                    $missing[] = $uid;
                }
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException('One or more employees do not belong to this company.');
        }
    }

    /**
     * @param  list<array{employee_user_id: string, employee_code: string, employee_name: string, account_number: string, amount: float}>  $rows
     */
    public function generateDownloadResponse(
        int $month,
        int $year,
        array $rows,
        float $total,
        ?string $letterDate = null,
    ): BinaryFileResponse {
        $path = $this->generateToTempFile($month, $year, $rows, $total, $letterDate);
        $filename = $this->downloadFilename($month, $year);

        return response()
            ->download(
                $path,
                $filename,
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                ]
            )
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  list<array{employee_user_id: string, employee_code: string, employee_name: string, account_number: string, amount: float}>  $rows
     */
    public function generateToTempFile(
        int $month,
        int $year,
        array $rows,
        float $total,
        ?string $letterDate = null,
    ): string {
        $template = $this->templatePath();
        if (! is_file($template)) {
            throw new InvalidArgumentException('Bank letter template is not available.');
        }

        $tmpDir = $this->storageAppPath('tmp');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $safeName = 'bank-letter-'.bin2hex(random_bytes(8)).'.docx';
        $tmpPath = $tmpDir.DIRECTORY_SEPARATOR.$safeName;

        $processor = new TemplateProcessor($template);
        $processor->setValue('letter_date', $letterDate ?? $this->letterDateNow());
        $processor->setValue('salary_month', $this->salaryMonthLabel($month, $year));
        $processor->setValue('total_amount', $this->formatAmount($total));

        $count = count($rows);
        $processor->cloneRow('sr_no', $count);

        foreach ($rows as $i => $row) {
            $n = $i + 1;
            $processor->setValue('sr_no#'.$n, (string) $n);
            $processor->setValue('employee_code#'.$n, $row['employee_code']);
            $processor->setValue('employee_name#'.$n, $row['employee_name']);
            // Always set as string — preserve leading zeros; never cast to int/float.
            $processor->setValue('account_number#'.$n, (string) $row['account_number']);
            $processor->setValue('amount#'.$n, $this->formatAmount($row['amount']));
        }

        $processor->saveAs($tmpPath);
        $this->applyFanfoldLayout($tmpPath);

        return $tmpPath;
    }

    private const FOOTER_PART = 'word/footerFanfold.xml';
    private const FOOTER_REL_ID = 'rIdFanfoldFooter';

    /**
     * Print layout for the dot matrix fanfold paper (PrintPaper: 10 x 12 in), applied to the generated letter; the text,
     * table and amounts are not touched. Page size and tractor-hole margins; Arial 10-11 pt, no shading; the table header
     * row repeats on every page and no row splits; the closing text and signature stay together; "Page x of y" footer.
     */
    public function applyFanfoldLayout(string $docxPath): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($docxPath) !== true) {
            throw new \RuntimeException('Cannot reopen the bank letter to set its page layout.');
        }
        $doc = $zip->getFromName('word/document.xml');
        $styles = $zip->getFromName('word/styles.xml');
        $rels = $zip->getFromName('word/_rels/document.xml.rels');
        $types = $zip->getFromName('[Content_Types].xml');
        if ($doc === false || $rels === false || $types === false || ! str_contains($doc, '<w:sectPr')) {
            $zip->close();
            throw new \RuntimeException('Bank letter template is missing its document parts.');
        }

        // Page: 10 x 12 in, side margins clear the tractor holes, footer inside the bottom margin.
        $side = \App\Support\PrintPaper::cmToTwips(\App\Support\PrintPaper::BANK_LETTER_MARGIN_SIDE_CM);
        $tb = \App\Support\PrintPaper::cmToTwips(\App\Support\PrintPaper::BANK_LETTER_MARGIN_TOP_BOTTOM_CM);
        $w = \App\Support\PrintPaper::inchesToTwips(\App\Support\PrintPaper::BANK_LETTER_WIDTH_IN);
        $h = \App\Support\PrintPaper::inchesToTwips(\App\Support\PrintPaper::BANK_LETTER_HEIGHT_IN);
        $footer = (int) round($tb / 2);
        $doc = preg_replace('/<w:pgSz\b[^>]*\/>/', '<w:pgSz w:w="'.$w.'" w:h="'.$h.'"/>', $doc);
        $doc = preg_replace('/<w:pgMar\b[^>]*\/>/', '<w:pgMar w:top="'.$tb.'" w:right="'.$side.'" w:bottom="'.$tb.'" w:left="'.$side.'" w:header="'.$footer.'" w:footer="'.$footer.'" w:gutter="0"/>', $doc);
        $doc = preg_replace('/<w:footerReference\b[^>]*\/>/', '', $doc);
        $doc = preg_replace('/(<w:sectPr\b[^>]*>)/', '$1<w:footerReference w:type="default" r:id="'.self::FOOTER_REL_ID.'"/>', $doc, 1);

        $doc = $this->splitLetterTable($doc);

        // Arial 10-11 pt, no shading.
        $arial = '<w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:eastAsia="Arial" w:cs="Arial"/>';
        $font = fn (string $xml) => preg_replace_callback('/<w:(sz|szCs) w:val="(\d+)"\/>/', fn ($m) => '<w:'.$m[1].' w:val="'.max(20, min(22, (int) $m[2])).'"/>',
            preg_replace('/<w:rFonts\b[^>]*\/>/', $arial, $xml));
        $noShade = fn (string $xml) => preg_replace('/<w:shd\b(?![^>]*w:fill="(?:auto|FFFFFF)")[^>]*\/>/i', '', $xml);
        $doc = $noShade($font($doc));
        if ($styles !== false) {
            $zip->addFromString('word/styles.xml', $noShade($font($styles)));
        }

        // "Page x of y" footer.
        $run = fn (string $inner) => '<w:r><w:rPr>'.$arial.'<w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr>'.$inner.'</w:r>';
        $field = fn (string $code) => '<w:fldSimple w:instr=" '.$code.' ">'.$run('<w:t>1</w:t>').'</w:fldSimple>';
        $zip->addFromString(self::FOOTER_PART, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'.$run('<w:t xml:space="preserve">Page </w:t>').$field('PAGE')
            .$run('<w:t xml:space="preserve"> of </w:t>').$field('NUMPAGES').'</w:p></w:ftr>');
        if (! str_contains($rels, self::FOOTER_REL_ID)) {
            $rels = str_replace('</Relationships>', '<Relationship Id="'.self::FOOTER_REL_ID.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="'.basename(self::FOOTER_PART).'"/></Relationships>', $rels);
        }
        if (! str_contains($types, '/'.self::FOOTER_PART)) {
            $types = str_replace('</Types>', '<Override PartName="/'.self::FOOTER_PART.'" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>', $types);
        }

        $zip->addFromString('word/document.xml', $doc);
        $zip->addFromString('word/_rels/document.xml.rels', $rels);
        $zip->addFromString('[Content_Types].xml', $types);
        $zip->close();
    }

    /**
     * The template lays out the WHOLE letter as one table (letter head, address and opening text, then the column
     * headings, one row per employee, TOTAL, then the closing text and signature). Word repeats heading rows only at
     * the top of a table, so it is split into three: [letter head] [headings + employees + TOTAL] [closing + signature].
     * Every row: never split across pages. Headings: repeat on every page. TOTAL and the closing / signature rows: kept
     * together, so the signature never lands alone on a page. Without the "SRNO" / "TOTAL" rows the table is left whole
     * (rows still never split).
     */
    private function splitLetterTable(string $doc): string
    {
        if (! preg_match('/<w:tbl>(.*)<\/w:tbl>/s', $doc, $t, PREG_OFFSET_CAPTURE)) {
            return $doc;
        }
        $inner = $t[1][0];
        preg_match('/<w:tblPr>.*?<\/w:tblPr>/s', $inner, $tblPr);
        preg_match('/<w:tblGrid>.*?<\/w:tblGrid>/s', $inner, $grid);
        preg_match_all('/<w:tr\b.*?<\/w:tr>/s', $inner, $rows);
        $rows = array_map(fn ($row) => $this->rowProps($row, cantSplit: true), $rows[0]);
        $text = fn (string $row) => trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<w:tab/>', ' ', $row))));

        $head = null;
        $total = null;
        foreach ($rows as $i => $row) {
            if ($head === null && str_starts_with(str_replace(' ', '', $text($row)), 'SRNO')) $head = $i;
            elseif ($head !== null && preg_match('/\bTOTAL\b/', $text($row))) $total = $i; // the last TOTAL row
        }
        $table = fn (array $r) => '<w:tbl>'.($tblPr[0] ?? '').($grid[0] ?? '').implode('', $r).'</w:tbl>';
        if ($head === null || $total === null || $total <= $head) {
            return substr($doc, 0, $t[0][1]).$table($rows).substr($doc, $t[0][1] + strlen($t[0][0]));
        }

        $rows[$head] = $this->rowProps($rows[$head], cantSplit: true, header: true);
        for ($i = $total + 1; $i < count($rows); $i++) {
            $rows[$i] = $this->rightAlignSpacePaddedLines($rows[$i]);
        }
        // From the last employee row on: the last employee, TOTAL and the closing / signature move as one block.
        for ($i = max($head + 1, $total - 1); $i < count($rows) - 1; $i++) {
            $rows[$i] = $this->keepWithNext($rows[$i]);
        }
        // Word joins tables that touch: a 1 pt paragraph keeps them apart without visible space.
        $gap = '<w:p><w:pPr><w:keepNext/><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/></w:pPr></w:p>';
        $tables = $table(array_slice($rows, 0, $head)).$gap
            .$table(array_slice($rows, $head, $total - $head)).$gap // headings + employees (TOTAL starts the kept block)
            .$table(array_slice($rows, $total));

        return substr($doc, 0, $t[0][1]).$tables.substr($doc, $t[0][1] + strlen($t[0][0]));
    }

    /**
     * "Yours Faithfully" / "Head-ASD" are pushed right with 40+ typed spaces; in Arial those spaces are wider and the line
     * wraps ("Yours" / "Faithfully"). Such a line (10+ leading spaces) loses the padding and is right-aligned instead:
     * same words, alignment no longer depends on the font.
     */
    private function rightAlignSpacePaddedLines(string $row): string
    {
        return preg_replace_callback('/<w:p\b(?:[^>]*[^\/>])?>.*?<\/w:p>/s', function ($m) { // not a self-closing <w:p/>
            $p = $m[0];
            preg_match_all('/<w:t(?:\s[^>]*)?>([^<]*)<\/w:t>/', $p, $t);
            if (! preg_match('/^ {10,}\S/', implode('', $t[1]))) {
                return $p;
            }
            $trimming = true;
            $p = preg_replace_callback('/(<w:t(?:\s[^>]*)?>)([^<]*)(<\/w:t>)/', function ($t) use (&$trimming) {
                if (! $trimming) return $t[0];
                $text = ltrim($t[2], ' ');
                if ($text !== '') $trimming = false;

                return $t[1].$text.$t[3];
            }, $p);
            $p = preg_replace('/<w:jc\b[^>]*\/>/', '', $p);
            if (str_contains($p, '<w:pPr>')) {
                // jc sits after spacing / ind and before the paragraph mark's rPr.
                return str_contains($p, '<w:rPr>') && strpos($p, '<w:rPr>') < strpos($p, '</w:pPr>')
                    ? preg_replace('/<w:rPr>/', '<w:jc w:val="right"/><w:rPr>', $p, 1)
                    : str_replace('</w:pPr>', '<w:jc w:val="right"/></w:pPr>', $p);
            }

            return preg_replace('/^(<w:p\b[^>]*?>)/', '$1<w:pPr><w:jc w:val="right"/></w:pPr>', $p);
        }, $row);
    }

    /** Row properties in schema order (cantSplit, trHeight, tblHeader). */
    private function rowProps(string $row, bool $cantSplit = false, bool $header = false): string
    {
        return preg_replace_callback('/^<w:tr\b([^>]*)>(?:<w:trPr>(.*?)<\/w:trPr>)?/s', function ($m) use ($cantSplit, $header) {
            $props = preg_replace('/<w:(cantSplit|tblHeader)\b[^>]*\/>/', '', $m[2] ?? '');

            return '<w:tr'.$m[1].'><w:trPr>'.($cantSplit ? '<w:cantSplit/>' : '').$props.($header ? '<w:tblHeader/>' : '').'</w:trPr>';
        }, $row, 1);
    }

    /** Every paragraph of the row keeps with the next one, so this row moves with the row below it. */
    private function keepWithNext(string $row): string
    {
        $keep = '<w:keepNext/><w:keepLines/>';

        return preg_replace_callback('/<w:p\b([^>]*?)(\/>|>(<w:pPr>(?:<w:pStyle\b[^>]*\/>)?)?)/', function ($m) use ($keep) {
            if ($m[2] === '/>') return '<w:p'.$m[1].'><w:pPr>'.$keep.'</w:pPr></w:p>';
            if (! empty($m[3])) return '<w:p'.$m[1].'>'.preg_replace('/<w:(keepNext|keepLines)\b[^>]*\/>/', '', $m[3]).$keep;

            return '<w:p'.$m[1].'><w:pPr>'.$keep.'</w:pPr>';
        }, $row);
    }

    private function storageAppPath(string $relative): string
    {
        $relative = ltrim(str_replace(['..', '\\'], ['', '/'], $relative), '/');
        try {
            if (function_exists('storage_path')) {
                $path = storage_path('app/'.$relative);
                if (is_string($path) && $path !== '') {
                    return $path;
                }
            }
        } catch (\Throwable) {
            // Fall through for unit tests without Laravel path helpers.
        }

        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function accountAsText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return preg_replace('/\D+/', '', (string) $value) ?? '';
        }
        $s = trim((string) $value);

        return preg_replace('/\s+/', '', $s) ?? '';
    }
}

<?php

namespace Tests\Unit;

use App\Services\PostPayrollDownloadService;
use App\Support\PrintPaper;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PHPUnit\Framework\TestCase;

/**
 * Paybill export on the dot matrix fanfold paper (PrintPaper: 34.54 x 30.48 cm). "Print" sheet: uniform columns that fit the
 * 32.54 cm printable width at 100%, every row the same height, no wrap, a page break after every PAYBILL_EMPLOYEES_PER_PAGE
 * blocks so no block is split, no repeated title row. "Paybill" sheet: PAYBILL_SUMMARY_PAGES_WIDE pages across with row 3
 * and Sr / Name repeated. Both sheets carry the custom paper size in the saved file.
 */
final class PaybillPrintLayoutTest extends TestCase
{
    private function rows(int $n): array
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = [
                '_master' => ['name' => "Employee {$i}", 'employee_code' => sprintf('%03d', $i), 'cpf_no' => (string) (400 + $i)],
                '_ym' => 202611, 'pay_level' => 8, 'basic_actual' => 86100, 'basic_paid' => 86100, 'da_paid' => 54243, 'hra_paid' => 25830,
                'total_earnings' => 166173, 'total_deductions' => 40000, 'net_salary' => 126173, 'pt_amount' => 200, 'cpf_amount' => 21005,
            ];
        }

        return $rows;
    }

    public function test_print_sheet_fits_the_fanfold_page_at_100_percent_with_whole_blocks(): void
    {
        $per = PrintPaper::PAYBILL_EMPLOYEES_PER_PAGE;
        $svc = new PostPayrollDownloadService;
        $wb = $svc->buildPaybill($this->rows(10), 202611);
        $ps = $wb->getSheetByName('Print');

        $titles = [];
        foreach ($ps->getRowIterator() as $row) {
            if ($ps->getCell('A'.$row->getRowIndex())->getValue() === 'C.I.R.T., PUNE 411 026') $titles[] = $row->getRowIndex();
        }
        $this->assertCount(10, $titles);
        $block = $titles[1] - $titles[0];
        $this->assertSame(12, $block, 'title, name, 4 label/value pairs, total, blank');

        $breaks = array_map(fn ($k) => (int) preg_replace('/\D/', '', $k), array_keys($ps->getRowBreaks()));
        sort($breaks);
        $expected = [];
        for ($b = $per; $b < 10; $b += $per) $expected[] = $titles[$b] - 1; // right before the next page's first title row
        $this->assertSame($expected, $breaks, "a break after every {$per} blocks");

        $setup = $ps->getPageSetup();
        $this->assertSame(PageSetup::ORIENTATION_PORTRAIT, $setup->getOrientation());
        $this->assertFalse($setup->getFitToPage(), 'no shrink to fit');
        $this->assertSame(100, $setup->getScale());
        $this->assertFalse($setup->isRowsToRepeatAtTopSet(), 'no repeated title row: every block has its own');
        $this->assertEqualsWithDelta(0.3937, $ps->getPageMargins()->getLeft(), 0.001);
        $this->assertEqualsWithDelta(0.315, $ps->getPageMargins()->getTop(), 0.001);
        $this->assertEquals(0, $ps->getPageMargins()->getHeader());
        foreach (range('A', 'O') as $c) $this->assertEquals(PrintPaper::PAYBILL_PRINT_COLUMN_WIDTH, $ps->getColumnDimension($c)->getWidth(), "column {$c}: real amounts fit width 10");

        // An amount of a crore or more widens only its own column, so it never shows ####.
        $big = $this->rows(1);
        $big[0]['total_earnings'] = 123456789.0;
        $bigSheet = (new PostPayrollDownloadService)->buildPaybill($big, 202611)->getSheetByName('Print');
        $this->assertGreaterThanOrEqual(12, $bigSheet->getColumnDimension('O')->getWidth(), 'Tot. Pay 12,34,56,789 fits');
        $this->assertEquals(PrintPaper::PAYBILL_PRINT_COLUMN_WIDTH, $bigSheet->getColumnDimension('A')->getWidth());

        // Fonts, merges, one line per row.
        $name = $titles[0] + 1;
        $label = $titles[0] + 2;
        $this->assertArrayHasKey("A{$name}:G{$name}", $ps->getMergeCells());
        $this->assertArrayHasKey("H{$name}:J{$name}", $ps->getMergeCells());
        $this->assertArrayHasKey("K{$name}:O{$name}", $ps->getMergeCells());
        $this->assertSame('Arial', $ps->getStyle("A{$name}")->getFont()->getName());
        $this->assertEquals(12, $ps->getStyle("A{$name}")->getFont()->getSize());
        $this->assertEquals(10, $ps->getStyle("A{$label}")->getFont()->getSize());
        $this->assertTrue($ps->getStyle("A{$label}")->getFont()->getBold());
        $this->assertFalse($ps->getStyle("N{$label}")->getAlignment()->getWrapText(), 'no wrap');
        $this->assertSame('Custom Earnings', $ps->getCell("N{$label}")->getValue());
        $this->assertEquals(9, $ps->getStyle("N{$label}")->getFont()->getSize(), 'a long label is one point smaller');
        $this->assertTrue($ps->getStyle("N{$label}")->getAlignment()->getShrinkToFit(), '"Custom Earnings" stays inside its own cell');
        $this->assertFalse($ps->getStyle("A{$label}")->getAlignment()->getShrinkToFit(), 'short labels are not shrunk');
        foreach (['A', 'B', 'O'] as $col) {
            $this->assertSame('left', $ps->getStyle("{$col}{$label}")->getAlignment()->getHorizontal(), "label {$col} left");
            $this->assertSame('left', $ps->getStyle($col.($label + 1))->getAlignment()->getHorizontal(), "amount {$col} under its label");
        }
        $this->assertEquals(11, $ps->getStyle('A'.($label + 1))->getFont()->getSize());
        $total = $titles[1] - 2;
        $this->assertStringStartsWith('Total Pay-166173', (string) $ps->getCell("A{$total}")->getValue());
        $this->assertArrayHasKey("A{$total}:O{$total}", $ps->getMergeCells());

        // Page math at 100%: the blocks of one page fit the printable height, the 15 columns the printable width.
        $heightPt = 0.0;
        for ($r = $titles[0]; $r < $titles[0] + $per * $block; $r++) {
            $h = $ps->getRowDimension($r)->getRowHeight();
            $this->assertEquals(PrintPaper::PAYBILL_PRINT_ROW_HEIGHT_PT, $h, "row {$r} has the fixed height");
            $heightPt += $h;
        }
        $mmToPt = 72 / 25.4;
        $this->assertLessThan((PrintPaper::PAYBILL_HEIGHT_MM - 2 * 10 * PrintPaper::PAYBILL_MARGIN_TOP_BOTTOM_CM) * $mmToPt, $heightPt);
        $widthPt = 0.0; // column width -> px (7 px per char + 5) -> pt, from the widths actually set
        foreach (range('A', 'O') as $c) $widthPt += ($ps->getColumnDimension($c)->getWidth() * 7 + 5) * 0.75;
        $this->assertLessThan((PrintPaper::PAYBILL_WIDTH_MM - 2 * 10 * PrintPaper::PAYBILL_MARGIN_SIDE_CM) * $mmToPt, $widthPt);

        $pb = $wb->getSheetByName('Paybill')->getPageSetup();
        $this->assertSame(PrintPaper::PAYBILL_SUMMARY_PAGES_WIDE, $pb->getFitToWidth());
        $this->assertSame(0, $pb->getFitToHeight());
        $this->assertSame([3, 3], $pb->getRowsToRepeatAtTop());
        $this->assertSame(['A', 'B'], $pb->getColumnsToRepeatAtLeft());
        $this->assertSame('Arial', $wb->getSheetByName('Paybill')->getStyle('B4')->getFont()->getName());

        // The saved file carries the custom paper on both sheets (and no standard paperSize).
        $path = $svc->save($wb);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        foreach (['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml'] as $entry) {
            $this->assertMatchesRegularExpression('/<pageSetup paperWidth="345.4mm" paperHeight="304.8mm"(?![^>]*paperSize)[^>]*\/>/', (string) $zip->getFromName($entry), $entry);
        }
        $zip->close();
        @unlink($path);
    }
}

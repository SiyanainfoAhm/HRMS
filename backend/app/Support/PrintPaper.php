<?php

namespace App\Support;

/**
 * Paper of the CIRT dot matrix printer (continuous fanfold) for the Paybill export and the Bank Letter.
 * One place for the sizes, margins and blocks per page; src/lib/printPaper.ts mirrors the Bank Letter values for the
 * Excel / PDF letters built in the browser.
 */
final class PrintPaper
{
    // ---- Paybill: 34.54 cm wide x 30.48 cm long (perforation to perforation); tractor holes take ~1 cm each side,
    // leaving ~32.5 cm printable width.
    public const PAYBILL_WIDTH_MM = 345.4;
    public const PAYBILL_HEIGHT_MM = 304.8;
    public const PAYBILL_MARGIN_SIDE_CM = 1.0;
    public const PAYBILL_MARGIN_TOP_BOTTOM_CM = 0.8;

    /** Employee blocks per printed page of the Paybill "Print" sheet (3 gives more room). */
    public const PAYBILL_EMPLOYEES_PER_PAGE = 4;

    /** Paybill summary sheet (~60 columns): pages across. */
    public const PAYBILL_SUMMARY_PAGES_WIDE = 3;

    /** Width of "Print" columns A..O: 15 x 10 fits the 32.54 cm printable width at 100% (844 of 922 pt). */
    public const PAYBILL_PRINT_COLUMN_WIDTH = 10;

    /** Label font of "Print"; a label wider than its column at this size gets PAYBILL_PRINT_LONG_LABEL_PT instead. */
    public const PAYBILL_PRINT_LABEL_PT = 10;
    public const PAYBILL_PRINT_LONG_LABEL_PT = 9;

    /** Labels longer than this many characters do not fit a width-10 column at 10 pt bold ("Quarter Rent", "Custom ..."). */
    public const PAYBILL_PRINT_LONG_LABEL_CHARS = 10;

    /** Every "Print" row is this tall, so a page of blocks is exactly predictable. */
    public const PAYBILL_PRINT_ROW_HEIGHT_PT = 15;

    // ---- Bank Letter: 10 in wide x 12 in long, portrait.
    public const BANK_LETTER_WIDTH_IN = 10;
    public const BANK_LETTER_HEIGHT_IN = 12;
    public const BANK_LETTER_MARGIN_SIDE_CM = 1.0;
    public const BANK_LETTER_MARGIN_TOP_BOTTOM_CM = 1.2;

    public static function cmToInches(float $cm): float
    {
        return round($cm / 2.54, 4);
    }

    /** Word measures in twentieths of a point (1 in = 1440). */
    public static function cmToTwips(float $cm): int
    {
        return (int) round($cm / 2.54 * 1440);
    }

    public static function inchesToTwips(float $in): int
    {
        return (int) round($in * 1440);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll field settings: "Show in Excel exports" (new, default ticked for every field, so no export changes) and a working
 * "Include in total deductions" for Deductions fields.
 *
 * Until now every numeric Deductions field was deducted whatever its "Include in total deductions" tick said (the totals code and the
 * save both forced it). The tick now works like "Include in total earnings". So that no existing total moves, every numeric field of the
 * Deductions group that is not ticked is ticked here: they were all being counted. Numeric Statutory fields (GPF) stay always deducted.
 *
 * Additive (one boolean column, default true) plus that backfill; no payroll amount is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cirt_payroll_field_definitions')) {
            return;
        }
        if (! Schema::hasColumn('cirt_payroll_field_definitions', 'show_in_excel_exports')) {
            Schema::table('cirt_payroll_field_definitions', function ($table): void {
                $table->boolean('show_in_excel_exports')->default(true);
            });
        }
        DB::table('cirt_payroll_field_definitions')
            ->where('field_group', 'deductions')->where('field_type', 'number')
            ->where(fn ($q) => $q->where('include_in_total_deductions', false)->orWhereNull('include_in_total_deductions'))
            ->update(['include_in_total_deductions' => true]);
    }

    public function down(): void
    {
        if (Schema::hasTable('cirt_payroll_field_definitions') && Schema::hasColumn('cirt_payroll_field_definitions', 'show_in_excel_exports')) {
            Schema::table('cirt_payroll_field_definitions', function ($table): void {
                $table->dropColumn('show_in_excel_exports');
            });
        }
    }
};

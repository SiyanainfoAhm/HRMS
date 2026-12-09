<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run Payroll drafts follow the current Payroll Master (Release 1). Schema ADDITIONS only:
 * no existing column is renamed, retyped, dropped or made NOT NULL, and no existing row is written.
 *
 * - cirt_payroll_draft_employees.master_baseline (jsonb, nullable) + master_baseline_at (timestamp, nullable):
 *   the master values each draft row was last saved against, for the "master changed" banner.
 *   NULL on every existing row (the banner then reads the old row itself).
 * - cirt_payroll_finalised_snapshots (new table): the complete calculated salary per employee, written when a
 *   month is generated after this release (and refreshed when that month is amended). Months generated before
 *   it have no rows here and keep today's behaviour everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cirt_payroll_draft_employees', function (Blueprint $table) {
            if (! Schema::hasColumn('cirt_payroll_draft_employees', 'master_baseline')) {
                $table->jsonb('master_baseline')->nullable();
            }
            if (! Schema::hasColumn('cirt_payroll_draft_employees', 'master_baseline_at')) {
                $table->timestamp('master_baseline_at')->nullable();
            }
        });

        if (! Schema::hasTable('cirt_payroll_finalised_snapshots')) {
            Schema::create('cirt_payroll_finalised_snapshots', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('company_id');
                $table->uuid('payroll_period_id');
                $table->unsignedSmallInteger('payroll_year');
                $table->unsignedSmallInteger('payroll_month');
                $table->uuid('employee_user_id');
                $table->uuid('monthly_payroll_id')->nullable();
                $table->string('employee_code', 64)->nullable();
                $table->string('employee_name', 255)->nullable();
                $table->string('bank_account_number', 64)->nullable();
                $table->decimal('total_earnings', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->decimal('net_pay', 14, 2)->default(0);
                // Every stored earning / deduction / CPF / arrear / total line of the month, as finalised.
                $table->jsonb('salary');
                // One-month overrides of master values used for this employee (null when none).
                $table->jsonb('overrides')->nullable();
                $table->string('captured_action', 32);
                $table->uuid('captured_by')->nullable();
                $table->timestamp('captured_at');
                $table->timestamps();

                $table->unique(['payroll_period_id', 'employee_user_id'], 'cirt_payroll_finalised_snapshots_period_emp_uq');
                $table->index(['company_id', 'payroll_year', 'payroll_month'], 'cirt_payroll_finalised_snapshots_period_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cirt_payroll_finalised_snapshots');
        Schema::table('cirt_payroll_draft_employees', function (Blueprint $table) {
            if (Schema::hasColumn('cirt_payroll_draft_employees', 'master_baseline_at')) {
                $table->dropColumn('master_baseline_at');
            }
            if (Schema::hasColumn('cirt_payroll_draft_employees', 'master_baseline')) {
                $table->dropColumn('master_baseline');
            }
        });
    }
};

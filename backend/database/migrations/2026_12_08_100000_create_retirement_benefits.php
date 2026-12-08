<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retirement gratuity and leave encashment, recorded when an employee is deactivated in Payroll Master with a
 * deactivation (last working) date. Schema ADDITION only: one new table, no existing column or row is touched.
 *
 * One row per employee per deactivation date. The inputs (last Basic, DA %, service) are stored with the result so
 * the Retirement Benefits download shows exactly what was calculated, even if the master changes later.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cirt_retirement_benefits')) {
            return;
        }
        Schema::create('cirt_retirement_benefits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('employee_user_id');
            $table->uuid('payroll_master_id')->nullable();
            $table->string('employee_code', 64)->nullable();
            $table->string('employee_name', 255)->nullable();
            $table->string('designation', 255)->nullable();
            $table->date('date_of_joining')->nullable();
            $table->date('deactivation_date');
            $table->string('reason', 32)->default('retirement');
            // Completed service from joining to the deactivation date (inclusive), and the years counted for gratuity.
            $table->unsignedSmallInteger('service_years')->default(0);
            $table->unsignedSmallInteger('service_months')->default(0);
            $table->unsignedSmallInteger('service_days')->default(0);
            $table->unsignedSmallInteger('gratuity_years')->default(0);
            $table->decimal('last_basic', 14, 2)->default(0);
            $table->decimal('da_percent', 8, 4)->default(0);
            $table->decimal('da_amount', 14, 2)->default(0);
            // Gratuity is whole rupees (capped at Rs 25 lakh); leave encashment keeps paise.
            $table->bigInteger('gratuity_amount')->default(0);
            $table->boolean('gratuity_capped')->default(false);
            $table->decimal('earned_leave_days', 6, 2)->default(0);
            $table->decimal('leave_encashment_amount', 14, 2)->default(0);
            // Values the user typed over the calculation in the deactivate dialog, e.g. ["gratuity_years","last_basic"].
            $table->json('edited_fields')->nullable();
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'employee_user_id', 'deactivation_date'], 'cirt_retirement_benefits_emp_date_uq');
            $table->index(['company_id', 'deactivation_date'], 'cirt_retirement_benefits_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cirt_retirement_benefits');
    }
};

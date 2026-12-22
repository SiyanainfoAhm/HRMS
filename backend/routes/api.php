<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\DesignationController;
use App\Http\Controllers\Api\V1\DivisionController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ElectricityTariffController;
use App\Http\Controllers\Api\V1\NightAllowanceRateController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\PayrollBankLetterController;
use App\Http\Controllers\Api\V1\PayrollDraftController;
use App\Http\Controllers\Api\V1\PayrollFieldController;
use App\Http\Controllers\Api\V1\PayrollMasterController;
use App\Http\Controllers\Api\V1\PayslipController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\QuarterController;
use App\Http\Controllers\Api\V1\QuarterTypeController;
use App\Http\Controllers\Api\V1\SalaryIncrementController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // ── Auth (public) ───────────────────────────────────────────
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])->middleware(['throttle:login', \App\Http\Middleware\RecordActivityLog::class]);
        Route::post('signup', [AuthController::class, 'signup'])->middleware(['throttle:login', \App\Http\Middleware\RecordActivityLog::class]);
        Route::post('google', [AuthController::class, 'google'])->middleware(['throttle:login', \App\Http\Middleware\RecordActivityLog::class]);
    });

    // ── Authenticated routes ────────────────────────────────────
    Route::middleware(['auth:sanctum', 'hrms.session', 'cirt.company', 'schema.current'])->group(function () {

        // Auth
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        // Current user profile
        Route::get('me', [UserController::class, 'me']);
        Route::put('me', [UserController::class, 'updateMe']);
        Route::get('me/payroll-master', [UserController::class, 'myPayrollMaster']);
        Route::get('me/profile-summary', [UserController::class, 'myProfileSummary']);

        // Company (read for all authenticated users)
        Route::get('company/me', [CompanyController::class, 'me']);

        // Payslips (employee self-service)
        Route::get('payslips/me', [PayslipController::class, 'me']);
        Route::get('me/payroll-history', [PayslipController::class, 'myPayrollHistory']);
        Route::get('me/latest-payroll', [PayslipController::class, 'myLatestPayroll']);
        Route::get('me/payslip', [PayslipController::class, 'myPayslipByPeriod']);

        // Employee self lookup (controller enforces company + self/managerial)
        Route::get('employees/{id}', [EmployeeController::class, 'show']);

        // Settings lookups (read-only, company-scoped)
        Route::get('settings/divisions', [DivisionController::class, 'index']);
        Route::get('settings/departments', [DepartmentController::class, 'index']);
        Route::get('settings/designations', [DesignationController::class, 'index']);
        Route::get('settings/roles', [RoleController::class, 'index']);

        // ── Managerial / admin routes ───────────────────────────
        Route::middleware(['managerial', \App\Http\Middleware\RecordActivityLog::class])->group(function () {

            // Users (admin+)
            Route::get('users', [UserController::class, 'index']);
            Route::get('users/{id}', [UserController::class, 'show']);
            Route::put('users/{id}', [UserController::class, 'update']);

            // Employees
            Route::get('employees', [EmployeeController::class, 'index']);
            Route::post('employees', [EmployeeController::class, 'store']);
            Route::put('employees/{id}', [EmployeeController::class, 'update']);

            // Company setup / updates
            Route::post('company/setup', [CompanyController::class, 'setup']);
            Route::put('company/me', [CompanyController::class, 'updateMe']);
            Route::post('company/logo', [CompanyController::class, 'uploadLogo']);

            // Settings: Divisions
            Route::post('settings/divisions', [DivisionController::class, 'store']);
            Route::put('settings/divisions/{id}', [DivisionController::class, 'update']);
            Route::delete('settings/divisions/{id}', [DivisionController::class, 'destroy']);

            // Settings: Departments
            Route::post('settings/departments', [DepartmentController::class, 'store']);
            Route::put('settings/departments/{id}', [DepartmentController::class, 'update']);
            Route::delete('settings/departments/{id}', [DepartmentController::class, 'destroy']);

            // Settings: Designations
            Route::post('settings/designations', [DesignationController::class, 'store']);
            Route::put('settings/designations/{id}', [DesignationController::class, 'update']);
            Route::delete('settings/designations/{id}', [DesignationController::class, 'destroy']);

            // Settings: Roles
            Route::post('settings/roles', [RoleController::class, 'store']);
            Route::put('settings/roles/{id}', [RoleController::class, 'update']);
            Route::delete('settings/roles/{id}', [RoleController::class, 'destroy']);

            // Settings: Salary increment
            Route::get('settings/salary-increment/defaults', [SalaryIncrementController::class, 'defaults']);
            Route::get('settings/salary-increment/eligible', [SalaryIncrementController::class, 'eligible']);
            Route::get('settings/salary-increment/history', [SalaryIncrementController::class, 'history']);
            Route::post('settings/salary-increment/apply', [SalaryIncrementController::class, 'apply']);

            // Settings: Payroll fields & CPF configuration
            Route::get('settings/payroll-config', [PayrollFieldController::class, 'config']);
            Route::get('settings/payroll-fields', [PayrollFieldController::class, 'index']);
            Route::post('settings/payroll-fields', [PayrollFieldController::class, 'store']);
            Route::put('settings/payroll-fields/{id}', [PayrollFieldController::class, 'update']);
            Route::post('settings/payroll-fields/{id}/deactivate', [PayrollFieldController::class, 'deactivate']);
            Route::delete('settings/payroll-fields/{id}', [PayrollFieldController::class, 'destroy']);
            Route::match(['GET', 'PUT'], 'settings/payroll-calculation-settings', [PayrollFieldController::class, 'calculationSettings']);

            // Settings: Night Allowance rates
            Route::get('settings/night-allowance-rates', [NightAllowanceRateController::class, 'index']);
            Route::post('settings/night-allowance-rates', [NightAllowanceRateController::class, 'store']);
            Route::put('settings/night-allowance-rates/{id}', [NightAllowanceRateController::class, 'update']);
            Route::post('settings/night-allowance-rates/{id}/deactivate', [NightAllowanceRateController::class, 'deactivate']);

            Route::get('settings/electricity-tariffs', [ElectricityTariffController::class, 'index']);
            Route::post('settings/electricity-tariffs', [ElectricityTariffController::class, 'store']);
            Route::put('settings/electricity-tariffs/{id}', [ElectricityTariffController::class, 'update']);
            Route::post('settings/electricity-tariffs/{id}/deactivate', [ElectricityTariffController::class, 'deactivate']);
            Route::post('settings/electricity-tariffs/preview', [ElectricityTariffController::class, 'preview']);

            // Settings: Government quarters / accommodation
            Route::get('settings/quarters', [QuarterController::class, 'index']);
            Route::post('settings/quarters', [QuarterController::class, 'store']);
            Route::put('settings/quarters/{id}', [QuarterController::class, 'update']);
            Route::delete('settings/quarters/{id}', [QuarterController::class, 'destroy']);
            Route::post('settings/quarters/{id}/assign', [QuarterController::class, 'assign']);
            Route::post('settings/quarters/{id}/unassign', [QuarterController::class, 'unassign']);
            Route::post('settings/quarters/{id}/deactivate', [QuarterController::class, 'deactivate']);

            Route::get('settings/quarter-types', [QuarterTypeController::class, 'index']);
            Route::post('settings/quarter-types', [QuarterTypeController::class, 'store']);
            Route::put('settings/quarter-types/{id}', [QuarterTypeController::class, 'update']);
            Route::post('settings/quarter-types/{id}/deactivate', [QuarterTypeController::class, 'deactivate']);
            Route::post('settings/quarter-types/{id}/activate', [QuarterTypeController::class, 'activate']);

            // Payroll
            Route::get('activity-logs', [\App\Http\Controllers\Api\V1\ActivityLogController::class, 'index']);
            Route::get('payroll/post-downloads-months', [\App\Http\Controllers\Api\V1\PostPayrollDownloadController::class, 'months']);
            Route::get('payroll/export-periods', [\App\Http\Controllers\Api\V1\PeriodReportController::class, 'periods']);
            Route::get('payroll/period-report/{type}', [\App\Http\Controllers\Api\V1\PeriodReportController::class, 'preview']);
            Route::get('payroll/post-downloads/{type}', [\App\Http\Controllers\Api\V1\PostPayrollDownloadController::class, 'download']);
            Route::get('activity-logs/entries', [\App\Http\Controllers\Api\V1\ActivityLogController::class, 'entries']);
            Route::get('activity-logs/entries/{id}', [\App\Http\Controllers\Api\V1\ActivityLogController::class, 'entryDetails']);
            Route::get('activity-logs/{id}', [\App\Http\Controllers\Api\V1\ActivityLogController::class, 'show']);
            Route::post('payroll/edit-lock/acquire', [\App\Http\Controllers\Api\V1\PayrollEditLockController::class, 'acquire']);
            Route::post('payroll/edit-lock/heartbeat', [\App\Http\Controllers\Api\V1\PayrollEditLockController::class, 'heartbeat']);
            Route::post('payroll/edit-lock/release', [\App\Http\Controllers\Api\V1\PayrollEditLockController::class, 'release']);
            Route::get('payroll/periods', [PayrollController::class, 'periods']);
            Route::post('payroll/periods', [PayrollController::class, 'storePeriod']);
            Route::put('payroll/periods/{id}', [PayrollController::class, 'updatePeriod']);
            Route::get('payroll/master/import-template', [PayrollMasterController::class, 'importTemplate']);
            Route::post('payroll/master/recalculate-all', [PayrollMasterController::class, 'recalculateAll']);
            Route::post('payroll/master/sync-existing-employees', [PayrollMasterController::class, 'syncExisting']);
            Route::post('payroll/master/resolve-employee-code-conflict', [PayrollMasterController::class, 'resolveEmployeeCodeConflict']);
            Route::post('payroll/master/import-preview', [PayrollMasterController::class, 'importPreview']);
            Route::post('payroll/master/import', [PayrollMasterController::class, 'import']);
            Route::get('payroll/master/export-employee-payroll', [PayrollMasterController::class, 'exportEmployeePayroll']);
            Route::get('payroll/master/export', [PayrollMasterController::class, 'export']);
            Route::post('payroll/master/preview', [PayrollMasterController::class, 'preview']);
            Route::post('payroll/master/{id}/recalculate', [PayrollMasterController::class, 'recalculate']);
            Route::post('payroll/master/{id}/deactivate', [PayrollMasterController::class, 'deactivate']);
            Route::get('payroll/master/{id}/retirement-benefits', [PayrollMasterController::class, 'retirementBenefitPreview']);
            Route::get('payroll/master/{id}/retirement-benefits/download', [PayrollMasterController::class, 'retirementBenefitDownload']);
            Route::get('payroll/master/{id}/history', [PayrollMasterController::class, 'history']);
            Route::get('payroll/master/{id}/arrear-history', [PayrollMasterController::class, 'arrearHistory']);
            Route::get('payroll/master/{id}', [PayrollMasterController::class, 'show']);
            Route::put('payroll/master/{id}', [PayrollMasterController::class, 'update']);
            Route::get('payroll/master', [PayrollMasterController::class, 'index']);
            Route::post('payroll/master', [PayrollMasterController::class, 'store']);
            Route::patch('payroll/master', [PayrollController::class, 'upsertMaster']);
            Route::get('payroll/run', [PayrollController::class, 'runPreview']);
            Route::get('payroll/reference-salary', [PayrollController::class, 'referenceSalary']);
            Route::get('payroll/arrears/debug-unpaid', [PayrollController::class, 'debugUnpaidArrears']);
            Route::post('payroll/run', [PayrollController::class, 'run'])->middleware('payroll.edit-lock');
            Route::post('payroll/run/audit', [PayrollController::class, 'auditGenerated'])->middleware('payroll.edit-lock');
            Route::put('payroll/monthly/{id}/audit', [PayrollController::class, 'auditGeneratedOne'])->middleware('payroll.edit-lock:monthly');
            Route::patch('payroll/monthly/{id}/audit', [PayrollController::class, 'auditGeneratedOne'])->middleware('payroll.edit-lock:monthly');
            Route::get('payroll/monthly/{id}/audits', [PayrollController::class, 'auditHistory']);
            Route::get('payroll/periods/{periodId}/revisions', [PayrollController::class, 'runRevisions']);
            Route::get('payroll/revisions/{revisionId}', [PayrollController::class, 'runRevision']);
            Route::post('payroll/payslips', [PayrollController::class, 'storePayslips'])->middleware('payroll.edit-lock:period_id');
            Route::get('payroll/export', [PayrollController::class, 'export']);
            Route::get('payroll/drafts', [PayrollDraftController::class, 'show']);
            Route::get('payroll/drafts/audits', [PayrollDraftController::class, 'auditLogs']);
            Route::post('payroll/drafts', [PayrollDraftController::class, 'store'])->middleware('payroll.edit-lock');
            Route::delete('payroll/drafts', [PayrollDraftController::class, 'destroy'])->middleware('payroll.edit-lock');
            Route::post('payroll/bank-letter', [PayrollBankLetterController::class, 'store']);

            // Payslips (admin view for employee)
            Route::get('payslips/employee', [PayslipController::class, 'forEmployee']);
        });
    });
});

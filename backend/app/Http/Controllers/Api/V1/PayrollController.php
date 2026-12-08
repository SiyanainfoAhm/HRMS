<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\HrmsDepartment;
use App\Models\HrmsDivision;
use App\Models\HrmsEmployee;
use App\Models\HrmsGovernmentMonthlyPayroll;
use App\Models\HrmsPayrollMaster;
use App\Support\ApiPagination;
use App\Models\HrmsPayrollPeriod;
use App\Models\HrmsPayslip;
use App\Models\HrmsUser;
use App\Support\BankDetailsService;
use App\Support\BankDetailsValidator;
use App\Services\ElectricityTariffService;
use App\Services\NightAllowanceRateService;
use App\Services\PayrollArrearService;
use App\Services\PayrollAmendmentService;
use App\Services\PayrollDraftService;
use App\Services\PayrollFieldService;
use App\Services\QuarterService;
use App\Services\PayrollMasterService;
use App\Services\PayrollPreflightValidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class PayrollController extends Controller
{
    public function __construct(
        private readonly PayrollArrearService $arrearService,
        private readonly PayrollMasterService $masterService,
        private readonly PayrollFieldService $fieldService,
        private readonly QuarterService $quarterService,
        private readonly NightAllowanceRateService $nightAllowanceService,
        private readonly PayrollDraftService $draftService,
        private readonly PayrollAmendmentService $amendmentService,
        private readonly ElectricityTariffService $electricityTariffService,
        private readonly PayrollPreflightValidationService $preflightValidationService,
    ) {}

    public function periods(Request $request): JsonResponse
    {
        $periods = HrmsPayrollPeriod::where('company_id', $request->user()->company_id)
            ->orderBy('period_start', 'desc')
            ->get();

        $runPeriodIds = HrmsPayslip::whereIn('payroll_period_id', $periods->pluck('id'))
            ->distinct()
            ->pluck('payroll_period_id')
            ->flip();

        $payload = $periods->map(function (HrmsPayrollPeriod $period) use ($runPeriodIds) {
            $row = $period->toArray();
            $row['payroll_run'] = $runPeriodIds->has($period->id);

            return $row;
        });

        return response()->json(['periods' => $payload]);
    }

    public function storePeriod(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'period_name' => ['required', 'string', 'max:255'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after:period_start'],
        ]);

        $data['company_id'] = $user->company_id;
        $period = HrmsPayrollPeriod::create($data);

        return response()->json(['period' => $period], 201);
    }

    public function updatePeriod(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $period = HrmsPayrollPeriod::where('id', $id)
            ->where('company_id', $user->company_id)
            ->first();

        if (! $period) {
            return response()->json(['error' => 'Not found'], 404);
        }

        $data = $request->validate([
            'period_name' => ['sometimes', 'string', 'max:255'],
            'period_start' => ['sometimes', 'date'],
            'period_end' => ['sometimes', 'date'],
            'is_locked' => ['sometimes', 'boolean'],
            'excel_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $period->update($data);

        return response()->json(['period' => $period->refresh()]);
    }

    public function master(Request $request): JsonResponse
    {
        $user = $request->user();
        $targetUserId = $request->query('user_id') ?? $request->input('user_id');

        // If a specific user is requested, return their masters
        if ($targetUserId) {
            if ($targetUserId !== $user->id && ! $user->role?->isManagerial()) {
                return response()->json(['error' => 'Forbidden'], 403);
            }
            $masters = HrmsPayrollMaster::where('employee_user_id', $targetUserId)
                ->orderBy('effective_start_date', 'desc')
                ->get();
            $current = $masters->first(fn ($m) => $m->effective_end_date === null || $m->effective_end_date >= now()->toDateString());
            return response()->json(['masters' => $masters, 'current' => $current]);
        }

        // For managers/admins: return all company payroll masters (current/active ones)
        if ($user->role?->isManagerial()) {
            $rawMasters = HrmsPayrollMaster::where('company_id', $user->company_id)
                ->whereNull('effective_end_date')
                ->orderBy('created_at', 'desc')
                ->get();

            $masters = $rawMasters->map(function ($m) {
                $empUser = HrmsUser::find($m->employee_user_id);
                return [
                    'employeeUserId' => $m->employee_user_id,
                    'employeeName' => $empUser?->name ?? '—',
                    'employeeEmail' => $empUser?->email ?? '—',
                    'governmentPayLevel' => $empUser?->government_pay_level,
                    'bankName' => $empUser?->bank_name ?? '',
                    'bankAccountHolderName' => $empUser?->bank_account_holder_name ?? '',
                    'bankAccountNumber' => $empUser?->bank_account_number ?? '',
                    'bankIfsc' => $empUser?->bank_ifsc ?? '',
                    'master' => [
                        'id' => $m->id,
                        'payrollMode' => $m->payroll_mode ?? 'government',
                        'grossBasic' => $m->gross_basic,
                        'grossSalary' => $m->gross_salary ?? $m->gross_basic,
                        'basic' => $m->basic,
                        'hra' => $m->hra,
                        'medical' => $m->medical,
                        'trans' => $m->trans,
                        'lta' => $m->lta,
                        'personal' => $m->personal,
                        'ctc' => $m->ctc,
                        'pfEligible' => $m->pf_eligible,
                        'esicEligible' => $m->esic_eligible,
                        'pfEmployee' => $m->pf_employee,
                        'pfEmployer' => $m->pf_employer,
                        'esicEmployee' => $m->esic_employee,
                        'esicEmployer' => $m->esic_employer,
                        'pt' => $m->pt ?? $m->pt_default,
                        'tds' => $m->tds,
                        'takeHome' => $m->take_home,
                        'advanceBonus' => $m->advance_bonus,
                        'effectiveStartDate' => $m->effective_start_date,
                        'effectiveEndDate' => $m->effective_end_date,
                        'daPercent' => $m->da_percent,
                        'hraPercent' => $m->hra_percent,
                        'medicalFixed' => $m->medical_fixed,
                        'transportDaPercent' => $m->da_percent ?? $m->transport_da_percent,
                        'transportSlabGroup' => $m->transport_slab_group,
                        'transportBase' => $m->transport_base,
                        'incomeTaxDefault' => $this->masterNumeric($m, 'income_tax', 'income_tax_default', 'tds'),
                        'ptDefault' => $this->masterNumeric($m, 'professional_tax', 'pt_default', 'pt'),
                        'licDefault' => $this->masterNumeric($m, 'lic', 'lic_default'),
                        'cpfDefault' => $this->masterNumeric($m, 'cpf_default'),
                        'daCpfDefault' => $this->masterNumeric($m, 'da_cpf', 'da_cpf_default'),
                        'vpfDefault' => $this->masterNumeric($m, 'vpf', 'vpf_default'),
                        'pfLoanDefault' => $this->masterNumeric($m, 'pf_loan', 'pf_loan_default'),
                        'postOfficeDefault' => $this->masterNumeric($m, 'post_office', 'post_office_default'),
                        'creditSocietyDefault' => $this->masterNumeric($m, 'credit_society', 'credit_society_default'),
                        'electricityDefault' => $this->masterNumeric($m, 'electricity', 'electricity_default'),
                        'waterDefault' => $this->masterNumeric($m, 'water', 'water_default'),
                        'messDefault' => $this->masterNumeric($m, 'mess', 'mess_default'),
                        'loanRecoveryDefault' => $this->masterNumeric($m, 'loan_recovery', 'loan_recovery_default'),
                        'welfareDefault' => $this->masterNumeric($m, 'welfare', 'welfare_default'),
                        'vehChargeDefault' => $this->masterNumeric($m, 'vehicle_charge', 'veh_charge_default'),
                        'otherDeductionDefault' => $this->masterNumeric($m, 'other_deduction', 'other_deduction_default'),
                        // Also expose primary camelCase keys for clients that read master.water etc.
                        'water' => $this->masterNumeric($m, 'water', 'water_default'),
                        'mess' => $this->masterNumeric($m, 'mess', 'mess_default'),
                        'electricity' => $this->masterNumeric($m, 'electricity', 'electricity_default'),
                        'lic' => $this->masterNumeric($m, 'lic', 'lic_default'),
                        'welfare' => $this->masterNumeric($m, 'welfare', 'welfare_default'),
                        'creditSociety' => $this->masterNumeric($m, 'credit_society', 'credit_society_default'),
                        'vpf' => $this->masterNumeric($m, 'vpf', 'vpf_default'),
                        'postOffice' => $this->masterNumeric($m, 'post_office', 'post_office_default'),
                        'pfLoan' => $this->masterNumeric($m, 'pf_loan', 'pf_loan_default'),
                        'loanRecovery' => $this->masterNumeric($m, 'loan_recovery', 'loan_recovery_default'),
                        'vehicleCharge' => $this->masterNumeric($m, 'vehicle_charge', 'veh_charge_default'),
                        'otherDeduction' => $this->masterNumeric($m, 'other_deduction', 'other_deduction_default'),
                        'incomeTax' => $this->masterNumeric($m, 'income_tax', 'income_tax_default', 'tds'),
                        'professionalTax' => $this->masterNumeric($m, 'professional_tax', 'pt_default', 'pt'),
                        'daCpf' => $this->masterNumeric($m, 'da_cpf', 'da_cpf_default'),
                    ],
                ];
            });

            return response()->json(['masters' => $masters->values()]);
        }

        // For regular employees: return their own
        $masters = HrmsPayrollMaster::where('employee_user_id', $user->id)
            ->orderBy('effective_start_date', 'desc')
            ->get();
        $current = $masters->first(fn ($m) => $m->effective_end_date === null || $m->effective_end_date >= now()->toDateString());
        return response()->json(['masters' => $masters, 'current' => $current]);
    }

    public function storeMaster(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'employee_user_id' => ['required', 'uuid'],
            'effective_start_date' => ['required', 'date'],
            'effective_end_date' => ['nullable', 'date'],
            'gross_salary' => ['nullable', 'numeric'],
            'ctc' => ['nullable', 'numeric'],
            'basic' => ['nullable', 'numeric'],
            'hra' => ['nullable', 'numeric'],
            'medical' => ['nullable', 'numeric'],
            'trans' => ['nullable', 'numeric'],
            'lta' => ['nullable', 'numeric'],
            'personal' => ['nullable', 'numeric'],
            'pf_eligible' => ['nullable', 'boolean'],
            'esic_eligible' => ['nullable', 'boolean'],
            'pf_employee' => ['nullable', 'numeric'],
            'pf_employer' => ['nullable', 'numeric'],
            'esic_employee' => ['nullable', 'numeric'],
            'esic_employer' => ['nullable', 'numeric'],
            'pt' => ['nullable', 'numeric'],
            'take_home' => ['nullable', 'numeric'],
            'tds' => ['nullable', 'numeric'],
            'advance_bonus' => ['nullable', 'numeric'],
            'reason_for_change' => ['nullable', 'string'],
            'payroll_mode' => ['nullable', 'in:private,government'],
        ]);

        $data['company_id'] = $user->company_id;
        $data['created_by'] = $user->id;

        $master = $this->masterService->createOrUpdatePayrollMasterRevision(
            $data,
            (string) $user->company_id,
            (string) $user->id,
        );

        return response()->json(['master' => $master], 201);
    }

    public function upsertMaster(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'employee_user_id' => ['required', 'uuid'],
            'effective_start_date' => ['nullable', 'date'],
            'effective_end_date' => ['nullable', 'date'],
            'gross_salary' => ['nullable', 'numeric'],
            'ctc' => ['nullable', 'numeric'],
            'basic' => ['nullable', 'numeric'],
            'hra' => ['nullable', 'numeric'],
            'medical' => ['nullable', 'numeric'],
            'trans' => ['nullable', 'numeric'],
            'lta' => ['nullable', 'numeric'],
            'personal' => ['nullable', 'numeric'],
            'pf_eligible' => ['nullable', 'boolean'],
            'esic_eligible' => ['nullable', 'boolean'],
            'pf_employee' => ['nullable', 'numeric'],
            'pf_employer' => ['nullable', 'numeric'],
            'esic_employee' => ['nullable', 'numeric'],
            'esic_employer' => ['nullable', 'numeric'],
            'pt' => ['nullable', 'numeric'],
            'take_home' => ['nullable', 'numeric'],
            'tds' => ['nullable', 'numeric'],
            'advance_bonus' => ['nullable', 'numeric'],
            'payroll_mode' => ['nullable', 'in:private,government'],
            'gross_basic' => ['nullable', 'numeric'],
            'da_percent' => ['nullable', 'numeric'],
            'hra_percent' => ['nullable', 'numeric'],
            'medical_fixed' => ['nullable', 'numeric'],
            'transport_da_percent' => ['nullable', 'numeric'],
            'revision' => ['nullable', 'string', 'size:64'],
            'update_bank_only' => ['nullable', 'boolean'],
            'bank_name' => ['nullable', 'string'],
            'bank_account_holder_name' => ['nullable', 'string'],
            'bank_account_number' => ['nullable', 'string'],
            'bank_ifsc' => ['nullable', 'string'],
        ]);

        $employeeUserId = $data['employee_user_id'];

        if (! empty($data['update_bank_only'])) {
            $empUser = HrmsUser::findOrFail($employeeUserId);
            if ($empUser->company_id !== $user->company_id) {
                return response()->json(['error' => 'Forbidden'], 403);
            }
            $merged = [
                'bank_name' => $data['bank_name'] ?? $empUser->bank_name ?? '',
                'bank_account_holder_name' => $data['bank_account_holder_name'] ?? $empUser->bank_account_holder_name ?? '',
                'bank_account_number' => $data['bank_account_number'] ?? $empUser->bank_account_number ?? '',
                'bank_ifsc' => $data['bank_ifsc'] ?? $empUser->bank_ifsc ?? '',
            ];
            $normalized = BankDetailsValidator::normalizeAndValidate(
                $merged,
                $empUser->name,
                true,
            );
            BankDetailsService::applyToUser($empUser, $normalized, $user->id);

            return response()->json(['message' => 'Bank details updated', 'user' => $empUser->refresh()]);
        }

        $existing = HrmsPayrollMaster::where('employee_user_id', $employeeUserId)
            ->where('company_id', $user->company_id)
            ->first();

        unset(
            $data['update_bank_only'],
            $data['bank_name'],
            $data['bank_account_holder_name'],
            $data['bank_account_number'],
            $data['bank_ifsc'],
        );
        $data['company_id'] = $user->company_id;
        $data['created_by'] = $user->id;
        $data['effective_start_date'] = $data['effective_start_date'] ?? now()->toDateString();
        $data['effective_from'] = $data['effective_from'] ?? $data['effective_start_date'];

        $master = $this->masterService->createOrUpdatePayrollMasterRevision(
            $data,
            (string) $user->company_id,
            (string) $user->id,
            $existing,
            false,
            true,
            false,
            isset($data['revision']) ? (string) $data['revision'] : null,
            $existing !== null,
        );

        return response()->json(['master' => $master->refresh()], $existing ? 200 : 201);
    }

    public function runPreview(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $year = (int) $request->query('year', 0);
        $month = (int) $request->query('month', 0);
        $runDay = (int) $request->query('runDay', 0);

        if ($year < 2000 || $month < 1 || $month > 12) {
            return response()->json(['error' => 'year and month query parameters are required'], 422);
        }

        $periodStart = sprintf('%04d-%02d-01', $year, $month);
        $periodEnd = date('Y-m-t', strtotime($periodStart));
        $daysInMonth = (int) date('t', strtotime($periodStart));
        $effectiveRunDay = $runDay < 1 || $runDay > $daysInMonth ? $daysInMonth : $runDay;
        $periodEndThroughRun = sprintf('%04d-%02d-%02d', $year, $month, $effectiveRunDay);

        $returnAll = $request->query('all') === '1' || $request->boolean('all');
        $page = ApiPagination::resolvePage($request->query('page'));
        $perPage = ApiPagination::resolvePerPage($request->query('per_page', $request->query('perPage')));
        $search = trim((string) $request->query('search', ''));
        $filterDepartment = trim((string) $request->query('department', ''));
        $filterDivision = trim((string) $request->query('division', ''));
        $filterDesignation = trim((string) $request->query('designation', ''));

        $existingPeriod = HrmsPayrollPeriod::where('company_id', $user->company_id)
            ->whereDate('period_start', $periodStart)
            ->first();

        $companyId = (string) $user->company_id;
        $generatedMonthlyQuery = $existingPeriod
            ? HrmsGovernmentMonthlyPayroll::query()
                ->where('company_id', $companyId)
                ->where('payroll_period_id', $existingPeriod->id)
            : null;
        $hasGeneratedMonthly = $generatedMonthlyQuery?->exists() ?? false;

        // A generated month is a historical snapshot.  In particular, do not
        // start with Payroll Master here: its current population may differ
        // from the population that was actually generated for the period.
        if ($existingPeriod && $hasGeneratedMonthly) {
            return $this->generatedMonthlyPreviewResponse(
                $user,
                $existingPeriod,
                $year,
                $month,
                $effectiveRunDay,
                $periodStart,
                $periodEndThroughRun,
                $daysInMonth,
                $returnAll,
                $page,
                $perPage,
                $search,
                $filterDepartment,
                $filterDivision,
                $filterDesignation,
            );
        }

        // A completed period is an immutable audit view, so retain people who
        // have since been deactivated there. New/upcoming runs only include
        // active payroll-master records.
        $isGeneratedPayrollPeriod = $existingPeriod && (
            HrmsPayslip::query()->where('payroll_period_id', $existingPeriod->id)->exists()
            || HrmsGovernmentMonthlyPayroll::query()->where('payroll_period_id', $existingPeriod->id)->exists()
        );
        $employeeUserIds = $this->collectPayrollEmployeeUserIds($companyId, ! $isGeneratedPayrollPeriod, $periodStart);

        $usersById = HrmsUser::whereIn('id', $employeeUserIds)->get()->keyBy('id');
        $employeesByUserId = HrmsEmployee::whereIn('user_id', $employeeUserIds)
            ->with(['division', 'department'])
            ->get()
            ->keyBy('user_id');

        $companyDivisions = HrmsDivision::where('company_id', $companyId)
            ->where('is_active', true)
            ->get();
        $companyDepartments = HrmsDepartment::where('company_id', $companyId)
            ->where('is_active', true)
            ->get();
        $divisionsById = $companyDivisions->keyBy('id');
        $departmentsById = $companyDepartments->keyBy('id');
        $divisionsByNameLower = $companyDivisions->keyBy(
            fn (HrmsDivision $d) => strtolower(trim((string) $d->name)),
        );
        $departmentsByNameLower = $companyDepartments->keyBy(
            fn (HrmsDepartment $d) => strtolower(trim((string) $d->name)),
        );

        $ndaRatesPreloaded = $this->nightAllowanceService->listForCompany($companyId, true);
        $payrollConfig = $this->fieldService->getPayrollConfig($companyId);
        $customFieldsByMasterId = $this->fieldService->getCustomFieldValuesForMasters(
            $companyId,
            HrmsPayrollMaster::query()
                ->where('company_id', $companyId)
                ->whereNull('effective_to')
                ->pluck('id')
            ->all(), $periodEnd,
        );

        $employees = [];
        foreach ($employeeUserIds as $employeeUserId) {
            $m = $this->resolveMasterForPayrollDate($companyId, $employeeUserId, $periodEnd)
                ?? $this->currentMasterForEmployee($companyId, $employeeUserId);
            if (! $m) {
                continue;
            }

            $empUser = $usersById->get($employeeUserId);
            if (! $empUser) {
                continue;
            }

            $empRecord = $employeesByUserId->get($employeeUserId);
            $dateOfJoining = $empUser->date_of_joining?->format('Y-m-d')
                ?? $empRecord?->date_of_joining?->format('Y-m-d')
                ?? $m->date_of_joining?->format('Y-m-d');
            $dateOfLeaving = $empUser->date_of_leaving?->format('Y-m-d')
                ?? $empRecord?->date_of_leaving?->format('Y-m-d');

            $payCalc = $this->computePayDaysForPeriod(
                $dateOfJoining,
                $dateOfLeaving,
                $year,
                $month,
                $runDay,
                $daysInMonth,
            );
            if ($payCalc['exclude']) {
                continue;
            }

            if ($search !== '') {
                // Extra spaces in the typed text or in the stored name do not matter (SearchText).
                if (! \App\Support\SearchText::matches(
                    $search,
                    (string) ($m->employee_code ?? ''),
                    (string) ($m->name ?? ''),
                    (string) ($m->email ?? ''),
                    (string) ($empUser->name ?? ''),
                )) {
                    continue;
                }
            }

            if ($filterDepartment !== '' && strcasecmp((string) ($m->department ?? ''), $filterDepartment) !== 0) {
                continue;
            }
            if ($filterDivision !== '' && strcasecmp((string) ($m->division ?? ''), $filterDivision) !== 0) {
                continue;
            }
            if ($filterDesignation !== '' && strcasecmp((string) ($m->designation ?? ''), $filterDesignation) !== 0) {
                continue;
            }

            $payrollMode = $m->payroll_mode ?? 'government';
            $grossBasic = (float) ($m->gross_basic_pay ?? $m->gross_basic ?? 0);
            $daPercent = (float) ($m->da_percent ?? 53);
            $hraPercent = (float) ($m->hra_percent ?? 30);
            $medicalFixed = $this->masterNumeric($m, 'medical_fixed', 'medical');
            if (! $this->masterHasNumeric($m, 'medical_fixed', 'medical')) {
                $medicalFixed = 3000.0;
            }
            $tds = $this->masterNumeric($m, 'income_tax', 'income_tax_default', 'tds');
            $ptDefault = $this->masterNumeric($m, 'professional_tax', 'pt_default', 'pt');
            if ($ptDefault <= 0 && ! $this->masterHasNumeric($m, 'professional_tax', 'pt_default', 'pt')) {
                $ptDefault = 200.0;
            }
            $advanceBonus = $this->masterNumeric($m, 'advance', 'advance_bonus');
            $payLevel = (int) ($m->pay_level ?? $empUser->government_pay_level ?? 5);
            $org = $this->resolveEmployeeOrgFromSettings(
                $empUser,
                $empRecord,
                $m,
                $divisionsById,
                $departmentsById,
                $divisionsByNameLower,
                $departmentsByNameLower,
            );

            $row = [
                'employeeUserId' => $employeeUserId,
                'employeeName' => $empUser->name,
                'employeeEmail' => $empUser->email,
                'employeeCode' => $m->employee_code,
                'payrollMasterId' => $m->id,
                'department' => $org['department'],
                'division' => $org['division'],
                'departmentId' => $org['departmentId'],
                'divisionId' => $org['divisionId'],
                'designation' => $m->designation ?? $empUser->designation ?? null,
                'payrollMode' => $payrollMode,
                'governmentPayLevel' => $payLevel,
                'dateOfJoining' => $dateOfJoining,
                'dateOfLeaving' => $dateOfLeaving,
                'payDays' => $payCalc['payDays'],
                'rawPayDays' => $payCalc['rawPayDays'],
                'unpaidLeaveDays' => $payCalc['unpaidLeaveDays'],
                'grossBasic' => $grossBasic,
                'grossSalary' => (float) ($m->gross_salary ?? $grossBasic),
                'daPercent' => $daPercent,
                'hraPercent' => $hraPercent,
                'medicalFixed' => $medicalFixed,
                'tds' => $tds,
                'ptDefault' => $ptDefault,
                'advanceBonus' => $advanceBonus,
                'pfEligible' => (bool) $m->pf_eligible,
                'esicEligible' => (bool) $m->esic_eligible,
            ];

            $bank = $this->bankDetailsForPayslip($m, $empUser);
            $row['bankName'] = $bank['bank_name'];
            $row['bankAccountNumber'] = $bank['bank_account_number'];
            $row['bankIfsc'] = $bank['bank_ifsc'];
            $row['bankAccountHolderName'] = $empUser->bank_account_holder_name ?? $m->name ?? $empUser->name;

            if ($payrollMode === 'government') {
                $quarterMeta = $isGeneratedPayrollPeriod
                    ? ['hasQuarter' => false, 'quarterAssigned' => false, 'quarterId' => null, 'quarterName' => null,
                        'quarterType' => null, 'quarterTypeId' => null, 'quarterRent' => 0.0, 'hraEligible' => true]
                    : $this->quarterService->quarterMetaForDraft(
                        (string) $user->company_id,
                        $employeeUserId,
                        $year,
                        $month,
                    );
                $row = array_merge($row, $quarterMeta);
                $row['govRecalc'] = [
                    'grossBasic' => $grossBasic,
                    'daPercent' => $daPercent,
                    'hraPercent' => $hraPercent,
                    // Keep the effective payable amount alongside the retained
                    // master entitlement so preflight validates the same rule as
                    // the payroll calculator.
                    'hraActual' => $quarterMeta['hasQuarter'] ? 0.0 : \App\Support\Money::percentOf($grossBasic, $hraPercent),
                    'hraPaid' => $quarterMeta['hasQuarter'] ? 0.0 : \App\Support\Money::percentOf($grossBasic, $hraPercent),
                    'medicalFixed' => $medicalFixed,
                    'payLevel' => $payLevel,
                    'hplDays' => 0,
                    'eolDays' => 0,
                    'leaveRemarks' => null,
                    'eolReferenceMonth' => $month,
                    'eolReferenceYear' => $year,
                    'hplReferenceMonth' => $month,
                    'hplReferenceYear' => $year,
                    'electricityUnitsConsumed' => 0,
                    'electricityApplicable' => (bool) ($m->electricity_applicable ?? true),
                    'electricityMode' => (string) ($m->electricity_mode ?? 'manual_fixed'),
                    'hasQuarter' => $quarterMeta['hasQuarter'],
                    'quarterRent' => $quarterMeta['quarterRent'],
                    'quarterId' => $quarterMeta['quarterId'],
                    'quarterName' => $quarterMeta['quarterName'],
                    'quarterType' => $quarterMeta['quarterType'],
                    'deductionDefaults' => [
                        'incomeTax' => $tds,
                        'pt' => $ptDefault,
                        'lic' => $this->masterNumeric($m, 'lic', 'lic_default'),
                        'cpf' => $this->masterNumeric($m, 'cpf_default'),
                        'daCpf' => $this->masterNumeric($m, 'da_cpf', 'da_cpf_default'),
                        'vpf' => $this->masterNumeric($m, 'vpf', 'vpf_default'),
                        'pfLoan' => $this->masterNumeric($m, 'pf_loan', 'pf_loan_default'),
                        'postOffice' => $this->masterNumeric($m, 'post_office', 'post_office_default'),
                        'creditSociety' => $this->masterNumeric($m, 'credit_society', 'credit_society_default'),
                        'electricity' => $this->masterNumeric($m, 'electricity', 'electricity_default'),
                        'water' => $this->masterNumeric($m, 'water', 'water_default'),
                        'mess' => $this->masterNumeric($m, 'mess', 'mess_default'),
                        'loanRecovery' => $this->masterNumeric($m, 'loan_recovery', 'loan_recovery_default'),
                        'welfare' => $this->masterNumeric($m, 'welfare', 'welfare_default'),
                        'hpl' => 0,
                        'eol' => 0,
                        'vehCharge' => $this->masterNumeric($m, 'vehicle_charge', 'veh_charge_default'),
                        'other' => $this->masterNumeric($m, 'other_deduction', 'other_deduction_default'),
                        'quarterRent' => (float) ($quarterMeta['quarterRent'] ?? 0),
                    ],
                ];
                // Seed Run Payroll transport paid from master effective transport (incl. explicit 0).
                // transport_actual remains slab-derived in the frontend calculator.
                $masterTransport = $m->transport_total ?? $m->trans ?? null;
                if ($masterTransport !== null && $masterTransport !== '') {
                    $row['govRecalc']['earningPaidOverrides'] = [
                        'transportPaid' => max(0, (float) $masterTransport),
                    ];
                }
                $customValues = $customFieldsByMasterId[$m->id] ?? [];
                $row['govRecalc']['customEarnings'] = $this->fieldService->customEarningsFromValues((string) $user->company_id, $customValues);
                $row['govRecalc']['customDeductions'] = $this->fieldService->customDeductionsFromValues((string) $user->company_id, $customValues);
                // These dedicated earnings are stored as per-master values but
                // must feed their canonical payroll lines, not a generic custom
                // bucket (which would duplicate them in gross/export output).
                $componentOverrides = [
                    'educationAllowancePaid' => $customValues['education_allowance'] ?? null,
                    'encashmentPaid' => $customValues['encashment'] ?? null,
                ];
                foreach ($componentOverrides as $key => $value) {
                    if ($value !== null && $value !== '' && is_numeric($value)) {
                        $row['govRecalc']['earningPaidOverrides'][$key] = (float) $value;
                    }
                }
                $cpfResolved = $this->fieldService->resolveCpfConfigForMaster((string) $user->company_id, $m);
                $row['govRecalc']['cpfConfig'] = [
                    'cpfPercentage' => $cpfResolved['cpf_percentage'],
                    'cpfBasisFieldKeys' => $cpfResolved['cpf_basis_field_keys'],
                    'cpfCalculationMode' => $cpfResolved['cpf_calculation_mode'] ?? 'percentage',
                    'cpfFixedAmount' => $cpfResolved['cpf_fixed_amount'] ?? 0,
                    'source' => $cpfResolved['source'],
                ];
                $nightResolved = $this->nightAllowanceService->resolveFromPreloadedRates(
                    $ndaRatesPreloaded,
                    $payLevel,
                    $periodEndThroughRun,
                );
                $row['govRecalc']['nightHours'] = 0;
                $row['govRecalc']['nightAllowanceRate'] = $nightResolved['rate'];
                $row['govRecalc']['nightAllowanceRateBasis'] = $nightResolved['basis'];
                $row['govRecalc']['nightAllowanceSlabNo'] = $nightResolved['slabNo'];
                $row['govRecalc']['nightAllowanceWarning'] = $nightResolved['warning'];
                $row['customFieldValues'] = $customValues;
                $row['grossPay'] = 0;
                $row['netPay'] = 0;
                $row['pfEmployee'] = 0;
                $row['pfEmployer'] = 0;
                $row['esicEmployee'] = 0;
                $row['esicEmployer'] = 0;
                $row['profTax'] = $ptDefault;
                $row['deductions'] = 0;
                $row['takeHome'] = 0;
                $row['ctc'] = 0;
            } else {
                $gross = (float) ($m->gross_salary ?? 0);
                $row['grossPay'] = $gross;
                $row['netPay'] = $gross - $tds - $ptDefault;
                $row['pfEmployee'] = 0;
                $row['pfEmployer'] = 0;
                $row['esicEmployee'] = 0;
                $row['esicEmployer'] = 0;
                $row['profTax'] = $ptDefault;
                $row['deductions'] = $tds + $ptDefault;
                $row['takeHome'] = $gross - $tds - $ptDefault;
                $row['ctc'] = $gross;
                $row['basic'] = (float) ($m->basic ?? 0);
                $row['hra'] = (float) ($m->hra ?? 0);
                $row['medical'] = (float) ($m->medical ?? 0);
                $row['trans'] = (float) ($m->trans ?? 0);
                $row['lta'] = (float) ($m->lta ?? 0);
                $row['personal'] = (float) ($m->personal ?? 0);
            }

            $employees[] = $row;
        }

        $preflightValidation = $this->preflightValidationService->validate(
            $employees, $payrollConfig, $this->electricityTariffForDate($companyId, $periodEndThroughRun), $periodEndThroughRun,
        );
        $totalEmployees = count($employees);
        if ($returnAll) {
            $employeesPage = $employees;
            $paginationMeta = ApiPagination::meta($totalEmployees, 1, max(1, $totalEmployees));
        } else {
            $employeesPage = array_slice($employees, ($page - 1) * $perPage, $perPage);
            $paginationMeta = ApiPagination::meta($totalEmployees, $page, $perPage);
        }

        $periodNameDefault = date('F Y', strtotime($periodStart)).' (through day '.$effectiveRunDay.')';

        $previewBase = [
            'year' => $year,
            'month' => $month,
            'runDay' => $effectiveRunDay,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEndThroughRun,
            'periodName' => $periodNameDefault,
            'daysInMonth' => $daysInMonth,
            'workingDaysInFullMonth' => $daysInMonth,
            'workingDaysThroughRunDay' => $effectiveRunDay,
            'effectiveRunDay' => $effectiveRunDay,
        ];

        if (! $existingPeriod || ! HrmsPayslip::where('payroll_period_id', $existingPeriod->id)->exists()) {
            $arrearEnriched = $this->enrichPreviewWithArrears(
                $employeesPage,
                (string) $user->company_id,
                $year,
                $month,
                $existingPeriod?->id,
                false,
            );

            return response()->json([
                'preview' => array_merge($previewBase, [
                    'alreadyRun' => false,
                    'existingPeriodId' => $existingPeriod?->id,
                    'revision' => $existingPeriod ? app(\App\Services\PayrollRunRevisionService::class)->currentRevision((string) $user->company_id, (string) $existingPeriod->id) : 0,
                    'isLocked' => (bool) ($existingPeriod?->is_locked ?? false),
                    'payrollComplete' => true,
                    'missingPayslipCount' => 0,
                    'rows' => $arrearEnriched['rows'],
                    'meta' => $paginationMeta,
                    'arrearWarnings' => $arrearEnriched['warnings'],
                    'arrearPeriods' => $arrearEnriched['arrearPeriods'] ?? [],
                    'prePayrollValidation' => $preflightValidation,
                ]),
                'payrollConfig' => array_merge($payrollConfig, [
                    'nightAllowanceRates' => $ndaRatesPreloaded,
                    'electricityTariff' => $this->electricityTariffForDate(
                        (string) $user->company_id,
                        $periodEndThroughRun,
                    ),
                ]),
            ]);
        }

        $payslips = HrmsPayslip::where('payroll_period_id', $existingPeriod->id)
            ->where('company_id', $user->company_id)
            ->get()
            ->keyBy('employee_user_id');

        $govRows = HrmsGovernmentMonthlyPayroll::where('payroll_period_id', $existingPeriod->id)
            ->where('company_id', $user->company_id)
            ->get()
            ->keyBy('employee_user_id');

        $slipUserIds = $payslips->keys()
            ->merge(collect($employees)->pluck('employeeUserId'))
            ->unique()
            ->filter();
        $usersById = HrmsUser::whereIn('id', $slipUserIds)->get()->keyBy('id');

        $merged = [];

        foreach ($employees as $fr) {
            $uid = $fr['employeeUserId'];
            $slip = $payslips->get($uid);
            if ($slip) {
                $mapped = $this->mapSavedPayslipToPreviewRow(
                    $slip,
                    $usersById->get($uid),
                    $govRows->get($uid),
                );
                $mergedRow = array_merge($fr, $mapped, [
                    'department' => $fr['department'] ?? null,
                    'division' => $fr['division'] ?? null,
                    'departmentId' => $fr['departmentId'] ?? null,
                    'divisionId' => $fr['divisionId'] ?? null,
                    'monthlyPayrollId' => $govRows->get($uid)?->id,
                    'payslipId' => $slip->id,
                ]);
                $gov = $govRows->get($uid);
                if ($gov && is_array($mergedRow['govRecalc'] ?? null)) {
                    $mergedRow['govRecalc'] = array_merge($mergedRow['govRecalc'], [
                        'hplDays' => (int) ($gov->hpl_days ?? 0),
                        'eolDays' => (int) ($gov->eol_days ?? 0),
                        'leaveRemarks' => $this->normalizeLeaveRemarksSafe($gov->leave_remarks ?? null),
                        'eolReferenceMonth' => $gov->eol_reference_month ? (int) $gov->eol_reference_month : ($mergedRow['govRecalc']['eolReferenceMonth'] ?? $month),
                        'eolReferenceYear' => $gov->eol_reference_year ? (int) $gov->eol_reference_year : ($mergedRow['govRecalc']['eolReferenceYear'] ?? $year),
                        'hplReferenceMonth' => $gov->hpl_reference_month ? (int) $gov->hpl_reference_month : ($mergedRow['govRecalc']['hplReferenceMonth'] ?? $month),
                        'hplReferenceYear' => $gov->hpl_reference_year ? (int) $gov->hpl_reference_year : ($mergedRow['govRecalc']['hplReferenceYear'] ?? $year),
                        'electricityUnitsConsumed' => (float) ($gov->electricity_units_consumed ?? 0),
                        'nightHours' => (float) ($gov->night_hours ?? 0),
                        'nightAllowanceRate' => (float) ($gov->night_allowance_rate ?? $mergedRow['govRecalc']['nightAllowanceRate'] ?? 0),
                        'nightAllowanceRateBasis' => (string) ($gov->night_allowance_rate_basis ?? 'duty'),
                        'quarterRent' => (float) ($gov->quarter_rent_amount ?? $mergedRow['govRecalc']['quarterRent'] ?? 0),
                    ]);
                }
                $merged[] = $mergedRow;
            } else {
                $merged[] = array_merge($fr, ['payslipPending' => true]);
            }
        }

        $missingPayslipCount = collect($merged)->where('payslipPending', true)->count();

        $mergedTotal = count($merged);
        if ($returnAll) {
            $mergedPage = $merged;
            $mergedMeta = ApiPagination::meta($mergedTotal, 1, max(1, $mergedTotal));
        } else {
            $mergedPage = array_slice($merged, ($page - 1) * $perPage, $perPage);
            $mergedMeta = ApiPagination::meta($mergedTotal, $page, $perPage);
        }

        $arrearEnriched = $this->enrichPreviewWithArrears(
            $mergedPage,
            (string) $user->company_id,
            $year,
            $month,
            $existingPeriod->id,
            true,
        );

        return response()->json([
            'preview' => array_merge($previewBase, [
                'periodName' => $existingPeriod->period_name ?? $periodNameDefault,
                'alreadyRun' => true,
                'existingPeriodId' => $existingPeriod->id,
                'revision' => app(\App\Services\PayrollRunRevisionService::class)->currentRevision((string) $user->company_id, (string) $existingPeriod->id),
                'isLocked' => (bool) ($existingPeriod->is_locked ?? false),
                'payrollComplete' => $missingPayslipCount === 0,
                'missingPayslipCount' => $missingPayslipCount,
                'rows' => $arrearEnriched['rows'],
                'meta' => $mergedMeta,
                'arrearWarnings' => $arrearEnriched['warnings'],
                'arrearPeriods' => $arrearEnriched['arrearPeriods'] ?? [],
                'prePayrollValidation' => $preflightValidation,
            ]),
            'payrollConfig' => array_merge($payrollConfig, [
                'nightAllowanceRates' => $ndaRatesPreloaded,
                'electricityTariff' => $this->electricityTariffForDate(
                    (string) $user->company_id,
                    $periodEndThroughRun,
                ),
            ]),
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $body = $request->all();
        $year = (int) ($body['year'] ?? 0);
        $month = (int) ($body['month'] ?? 0);
        $runDay = (int) ($body['run_day'] ?? $body['runDay'] ?? 0);
        $rows = $body['rows'] ?? null;
        $completeMissing = filter_var(
            $body['complete_missing_payslips'] ?? $body['completeMissingPayslips'] ?? false,
            FILTER_VALIDATE_BOOLEAN,
        );

        if ($year < 2000 || $month < 1 || $month > 12 || $runDay < 1) {
            return response()->json(['error' => 'year, month, and runDay are required'], 422);
        }

        // The route write-lease middleware keeps a transaction open. Serialize
        // same-period operations across distinct admin accounts as a final
        // guard against concurrent generate attempts.
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [sprintf('%s|payroll-run|%04d-%02d', (string) $user->company_id, $year, $month)]);

        if ($completeMissing) {
            if (! is_array($rows) || $rows === []) {
                return response()->json(['error' => 'rows are required (pending employee payroll data)'], 422);
            }

            $periodStart = sprintf('%04d-%02d-01', $year, $month);
            $existingPeriod = HrmsPayrollPeriod::where('company_id', $user->company_id)
                ->whereDate('period_start', $periodStart)
                ->first();

            if (! $existingPeriod) {
                return response()->json([
                    'error' => 'No payroll period found for this month. Run full payroll first.',
                ], 400);
            }

            app(\App\Services\PayrollRunRevisionService::class)->assertExpectedRevision(
                (string) $user->company_id,
                (string) $existingPeriod->id,
                isset($body['revision']) ? (int) $body['revision'] : null,
            );

            if (! HrmsGovernmentMonthlyPayroll::query()
                ->where('company_id', $user->company_id)
                ->where('payroll_period_id', $existingPeriod->id)
                ->exists()) {
                return response()->json([
                    'error' => 'No generated monthly payroll exists for this period. Run full payroll first.',
                ], 400);
            }

            return $this->executePayrollRun(
                $user,
                $existingPeriod,
                $rows,
                $year,
                $month,
                $runDay,
                true,
            );
        }

        if (! is_array($rows) || $rows === []) {
            return response()->json(['error' => 'rows are required (payroll preview data)'], 422);
        }
        $calculationIssues = $this->preflightValidationService->validateCalculatedRows($rows);
        if ($calculationIssues !== []) {
            return response()->json(['error' => 'Payroll validation failed.', 'code' => 'PAYROLL_VALIDATION_FAILED', 'blockingErrors' => $calculationIssues], 422);
        }

        $periodStart = sprintf('%04d-%02d-01', $year, $month);
        $daysInMonth = (int) date('t', strtotime($periodStart));
        $effectiveRunDay = min(max(1, $runDay), $daysInMonth);
        $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, $effectiveRunDay);
        $periodName = date('F Y', strtotime($periodStart)).' (through day '.$effectiveRunDay.')';

        $existingPeriod = HrmsPayrollPeriod::where('company_id', $user->company_id)
            ->whereDate('period_start', $periodStart)
            ->first();

        if ($existingPeriod) {
            app(\App\Services\PayrollRunRevisionService::class)->assertExpectedRevision(
                (string) $user->company_id,
                (string) $existingPeriod->id,
                isset($body['revision']) ? (int) $body['revision'] : null,
            );
            $hasSlips = HrmsPayslip::where('payroll_period_id', $existingPeriod->id)->exists();
            $hasMonthly = HrmsGovernmentMonthlyPayroll::where('payroll_period_id', $existingPeriod->id)
                ->where('company_id', $user->company_id)
                ->exists();
            if ($hasSlips || $hasMonthly) {
                return response()->json([
                    'error' => 'Payroll has already been generated for this calendar month. Use Audit Generated Payroll to amend existing records.',
                    'code' => 'PAYROLL_ALREADY_GENERATED',
                    'existingPeriodId' => $existingPeriod->id,
                ], 409);
            }
            $period = $existingPeriod;
            $period->update([
                'period_name' => $periodName,
                'period_end' => $periodEnd,
            ]);
        } else {
            $period = HrmsPayrollPeriod::create([
                'company_id' => $user->company_id,
                'period_name' => $periodName,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'is_locked' => false,
            ]);
        }

        return $this->executePayrollRun(
            $user,
            $period,
            $rows,
            $year,
            $month,
            $runDay,
            false,
        );
    }

    /**
     * Admin amendment of already-generated monthly payroll (batch).
     * Updates existing cirt_monthly_payroll IDs; never inserts duplicates.
     */
    public function auditGenerated(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollAdmin($user)) {
            return $denied;
        }

        $reason = $request->input('reason') ?? $request->input('change_reason') ?? $request->input('changeReason');
        $rows = $request->input('rows') ?? $request->input('payroll') ?? [];
        if (! is_array($rows)) {
            return response()->json(['error' => 'rows must be an array of generated payroll records.'], 422);
        }

        $periodIds = collect($rows)->map(function ($row) use ($user) {
            $id = is_array($row) ? (string) ($row['monthlyPayrollId'] ?? $row['monthly_payroll_id'] ?? '') : '';
            return $id === '' ? null : HrmsGovernmentMonthlyPayroll::query()->where('company_id', $user->company_id)->whereKey($id)->value('payroll_period_id');
        })->filter()->unique()->values();
        if ($periodIds->count() !== 1) return response()->json(['error' => 'All amended rows must belong to one payroll period.'], 422);
        app(\App\Services\PayrollRunRevisionService::class)->assertExpectedRevision(
            (string) $user->company_id,
            (string) $periodIds->first(),
            $request->has('revision') ? (int) $request->input('revision') : null,
        );

        try {
            $result = $this->amendmentService->amendGeneratedRows($user, $reason, array_values($rows));
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            $locked = str_contains(strtolower($e->getMessage()), 'locked');

            return response()->json(['error' => $e->getMessage(), 'code' => $locked ? 'PAYROLL_PERIOD_LOCKED' : 'AMENDMENT_FAILED'], $locked ? 409 : 400);
        }

        $firstMonthlyId = (string) ($rows[0]['monthlyPayrollId'] ?? $rows[0]['monthly_payroll_id'] ?? '');
        $period = HrmsGovernmentMonthlyPayroll::query()->where('id', $firstMonthlyId)
            ->where('company_id', $user->company_id)->first()?->payrollPeriod;
        if ($period) {
            app(\App\Services\PayrollRunRevisionService::class)->capture($period, (string) $user->id, 'amended', (string) $reason);
            // A month generated with a finalise snapshot keeps it equal to the amended (approved) figures.
            app(\App\Services\PayrollFinalisedSnapshotService::class)->refreshIfPresent($period, (string) $user->id, 'amended');
        }

        return response()->json([
            'ok' => true,
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'audits' => $result['audits'],
        ]);
    }

    /**
     * Admin amendment of a single generated monthly payroll row by ID.
     */
    public function auditGeneratedOne(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollAdmin($user)) {
            return $denied;
        }

        $reason = $request->input('reason') ?? $request->input('change_reason') ?? $request->input('changeReason');
        $payroll = $request->input('payroll');
        $row = is_array($payroll) ? $payroll : $request->except(['reason', 'change_reason', 'changeReason']);
        if (! is_array($row)) {
            return response()->json(['error' => 'payroll payload is required.'], 422);
        }
        $row['monthly_payroll_id'] = $id;
        $row['monthlyPayrollId'] = $id;

        $monthlyForRevision = HrmsGovernmentMonthlyPayroll::query()->where('company_id', $user->company_id)->whereKey($id)->first();
        if (! $monthlyForRevision || ! $monthlyForRevision->payroll_period_id) return response()->json(['error' => 'Generated payroll row not found.'], 404);
        app(\App\Services\PayrollRunRevisionService::class)->assertExpectedRevision(
            (string) $user->company_id,
            (string) $monthlyForRevision->payroll_period_id,
            $request->has('revision') ? (int) $request->input('revision') : null,
        );

        try {
            $result = $this->amendmentService->amendGeneratedRows($user, $reason, [$row]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            $locked = str_contains(strtolower($e->getMessage()), 'locked');

            return response()->json(['error' => $e->getMessage(), 'code' => $locked ? 'PAYROLL_PERIOD_LOCKED' : 'AMENDMENT_FAILED'], $locked ? 409 : 400);
        }

        $period = HrmsGovernmentMonthlyPayroll::query()->where('id', $id)
            ->where('company_id', $user->company_id)->first()?->payrollPeriod;
        if ($period) {
            app(\App\Services\PayrollRunRevisionService::class)->capture($period, (string) $user->id, 'amended', (string) $reason);
            // A month generated with a finalise snapshot keeps it equal to the amended (approved) figures.
            app(\App\Services\PayrollFinalisedSnapshotService::class)->refreshIfPresent($period, (string) $user->id, 'amended');
        }

        return response()->json([
            'ok' => true,
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'audits' => $result['audits'],
        ]);
    }

    public function auditHistory(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollAdmin($user)) {
            return $denied;
        }

        $monthly = HrmsGovernmentMonthlyPayroll::query()
            ->where('id', $id)
            ->where('company_id', $user->company_id)
            ->first();
        if (! $monthly) {
            return response()->json(['error' => 'Generated payroll row not found.'], 404);
        }

        return response()->json([
            'audits' => $this->amendmentService->historyForMonthly((string) $user->company_id, $id),
        ]);
    }

    public function runRevisions(Request $request, string $periodId): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollAdmin($user)) return $denied;
        $period = HrmsPayrollPeriod::query()->where('id', $periodId)->where('company_id', $user->company_id)->first();
        if (! $period) return response()->json(['error' => 'Payroll period not found.'], 404);

        return response()->json(['revisions' => app(\App\Services\PayrollRunRevisionService::class)->list((string) $user->company_id, (string) $period->id)]);
    }

    public function runRevision(Request $request, string $revisionId): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollAdmin($user)) return $denied;
        $revision = app(\App\Services\PayrollRunRevisionService::class)->get((string) $user->company_id, $revisionId);
        if (! $revision) return response()->json(['error' => 'Payroll revision not found.'], 404);

        return response()->json(['revision' => $revision]);
    }

    private function assertPayrollAdmin(HrmsUser $user): ?JsonResponse
    {
        $role = $user->role;
        $roleKey = $role instanceof UserRole ? $role->value : (is_string($role) ? $role : '');
        if ($roleKey !== UserRole::Admin->value) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function electricityTariffForDate(string $companyId, string $asOfDate): ?array
    {
        $tariff = $this->electricityTariffService->resolveForDate($companyId, $asOfDate);

        return $tariff ? $this->electricityTariffService->formatTariff($tariff) : null;
    }

    /**
     * Recalculate amounts whose rules must not be trusted to a submitted preview.
     * This is deliberately used only for a new payroll run; historical generated
     * rows retain their saved monthly snapshot.
     *
     * @param array<string, mixed> $monthly
     * @return array<string, mixed>
     */
    private function applyAuthoritativeGovernmentPayrollAmounts(
        array $monthly,
        HrmsPayrollMaster $master,
        string $companyId,
        string $periodEnd,
        bool $manualElectricityOverride = false,
    ): array {
        $num = static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;
        $deductions = is_array($monthly['deductions'] ?? null) ? $monthly['deductions'] : [];
        $units = max(0, $num($monthly['electricityUnitsConsumed'] ?? $monthly['electricity_units_consumed'] ?? 0));
        $requestedMode = (string) ($monthly['electricityMode'] ?? $monthly['electricity_mode'] ?? '');
        // calculateBill() derives the effective mode: Master's manual_fixed is a
        // flat charge only while no units are recorded; positive units are billed
        // from the tariff.
        $mode = $requestedMode === 'unit_based'
            ? 'unit_based'
            : (string) ($master->electricity_mode ?? 'manual_fixed');
        // An amount the operator typed into the sheet is stored exactly as entered.
        $manualOverride = $manualElectricityOverride
            || (bool) ($monthly['electricityManualOverride'] ?? $monthly['electricity_manual_override'] ?? false)
            || (bool) ($monthly['electricityBill']['manualOverride'] ?? false);
        $applicable = (bool) ($master->electricity_applicable ?? true);
        $tariff = $this->electricityTariffForDate($companyId, $periodEnd);
        $fixedAmount = $this->masterNumeric($master, 'electricity', 'electricity_default');
        $bill = $this->electricityTariffService->calculateBill(
            $units,
            $tariff,
            $applicable,
            $mode,
            // Do not accept a per-unit rate from the browser. Tariff data (or
            // the configured fixed master amount) is the only authority here.
            0,
            $fixedAmount,
            $manualOverride,
            $manualOverride ? $num($deductions['electricity'] ?? 0) : null,
        );

        $previousElectricity = $num($deductions['electricity'] ?? 0);
        $deductions['electricity'] = $bill['total'];
        $previousDeductions = $num($monthly['totalDeductions'] ?? $monthly['total_deductions'] ?? 0);
        // Every line is a whole rupee (App\Support\Money), so totals are exact sums and net = gross - deductions.
        $totalDeductions = \App\Support\Money::roundMoney(max(0, $previousDeductions - $previousElectricity + $bill['total']));

        $monthly = array_merge($monthly, [
            'deductions' => $deductions,
            'electricityUnitsConsumed' => $units,
            'electricityTariffId' => $bill['tariffId'],
            'electricitySthirAakar' => $bill['sthirAakar'],
            'electricityConsumptionCharge' => $bill['consumptionCharge'],
            'electricityVahanAakar' => $bill['vahanAakar'],
            'electricityFuelCharge' => $bill['fuelCharge'],
            'electricityDuty' => $bill['dutyAmount'],
            'electricityTotal' => $bill['total'],
            'electricityApplicable' => $applicable,
            // Store the mode actually used: positive units are tariff-billed even when the Master says manual_fixed.
            'electricityMode' => (string) ($bill['mode'] ?? $mode),
            'electricityManualOverride' => $manualOverride,
            'totalDeductions' => $totalDeductions,
        ]);

        // Payroll Master HRA is an entitlement. A quarter only suppresses the
        // payable HRA for this period; do not mutate the underlying entitlement.
        if ((bool) ($master->has_quarter ?? false) || $master->quarter_id) {
            $previousHra = $num($monthly['hraPaid'] ?? $monthly['hra_paid'] ?? 0);
            $totalEarnings = \App\Support\Money::roundMoney(max(0, $num($monthly['totalEarnings'] ?? $monthly['total_earnings'] ?? 0) - $previousHra));
            $monthly['hraActual'] = 0.0;
            $monthly['hraPaid'] = 0.0;
            $monthly['totalEarnings'] = $totalEarnings;
        }

        $totalEarnings = $num($monthly['totalEarnings'] ?? $monthly['total_earnings'] ?? 0);
        $monthly['netSalary'] = \App\Support\Money::roundMoney($totalEarnings - $totalDeductions);
        $monthly['totalEarnings'] = $totalEarnings;
        $monthly['totalDeductions'] = $totalDeductions;

        return $monthly;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function executePayrollRun(
        HrmsUser $user,
        HrmsPayrollPeriod $period,
        array $rows,
        int $year,
        int $month,
        int $runDay,
        bool $completeMissing,
    ): JsonResponse {
        return DB::transaction(function () use ($user, $period, $rows, $year, $month, $runDay, $completeMissing): JsonResponse {
            $lockedPeriod = HrmsPayrollPeriod::query()
                ->where('company_id', $user->company_id)
                ->whereKey($period->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedPeriod) return response()->json(['error' => 'Payroll period no longer exists.'], 404);

            if (! $completeMissing && (
                HrmsPayslip::query()->where('payroll_period_id', $lockedPeriod->id)->exists()
                || HrmsGovernmentMonthlyPayroll::query()->where('company_id', $user->company_id)->where('payroll_period_id', $lockedPeriod->id)->exists()
            )) {
                return response()->json([
                    'error' => 'Payroll has already been generated for this calendar month. Use Audit Generated Payroll to amend existing records.',
                    'code' => 'PAYROLL_ALREADY_GENERATED',
                    'existingPeriodId' => $lockedPeriod->id,
                ], 409);
            }

            return $this->executePayrollRunInTransaction($user, $lockedPeriod, $rows, $year, $month, $runDay, $completeMissing);
        });
    }

    /**
     * Fail before any write when a submitted row cannot become a payslip. Each
     * problem names the employee and the reason so the operator can fix it.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, int|string> $masterEmployeeIds
     */
    private function assertRunRowsProcessable(
        array $rows,
        array $masterEmployeeIds,
        \Illuminate\Support\Collection $usersById,
        \Illuminate\Support\Collection $mastersByUserId,
        array $existingPayslipUserIds,
        array $existingMonthlyUserIds,
        int $daysInMonth,
    ): void {
        $problems = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            $id = $row['employee_user_id'] ?? $row['employeeUserId'] ?? null;
            $label = (string) ($row['employeeName'] ?? $row['name'] ?? $row['employeeCode'] ?? $row['employee_code'] ?? ('row '.($index + 1)));
            if (! is_string($id) || $id === '') {
                $problems[] = ['employee' => $label, 'field' => 'employeeUserId', 'message' => 'Row has no employee id.'];
                continue;
            }
            $empUser = $usersById->get($id);
            if ($empUser && trim((string) ($empUser->name ?? '')) !== '') $label = (string) $empUser->name;
            if (isset($seen[$id])) {
                $problems[] = ['employee' => $label, 'field' => 'employeeUserId', 'message' => 'Employee appears more than once in this run.'];
                continue;
            }
            $seen[$id] = true;
            if (! $empUser) {
                $problems[] = ['employee' => $label, 'field' => 'employee', 'message' => 'Employee record was not found for this company.'];
                continue;
            }
            if (! isset($masterEmployeeIds[$id])) {
                $problems[] = ['employee' => $label, 'field' => 'payrollMaster', 'message' => 'No active Payroll Master (open-ended, status active) exists for this employee.'];
            } elseif (! $mastersByUserId->has($id)) {
                $problems[] = ['employee' => $label, 'field' => 'payrollMaster', 'message' => 'Payroll Master could not be loaded for this employee.'];
            }
            if (isset($existingPayslipUserIds[$id]) || isset($existingMonthlyUserIds[$id])) {
                $problems[] = ['employee' => $label, 'field' => 'payslip', 'message' => 'A payslip already exists for this employee in this period.'];
            }
            $payDays = $row['pay_days'] ?? $row['payDays'] ?? null;
            if (! is_numeric($payDays) || (float) $payDays < 0 || (float) $payDays > $daysInMonth) {
                $problems[] = ['employee' => $label, 'field' => 'payDays', 'message' => "Pay days must be a number between 0 and {$daysInMonth}."];
            }
            // A Master saved as "salary pending" is accepted by Master validation but cannot be paid.
            $recalc = $row['govRecalc'] ?? $row['gov_recalc'] ?? null;
            if (is_array($recalc) && array_key_exists('grossBasic', $recalc) && (! is_numeric($recalc['grossBasic']) || (float) $recalc['grossBasic'] <= 0)) {
                $problems[] = ['employee' => $label, 'field' => 'grossBasicPay', 'message' => 'Payroll Master has no gross basic pay (salary pending). Complete the Master before running payroll.'];
            }
            $gm = $row['government_monthly'] ?? $row['governmentMonthly'] ?? null;
            if (is_array($gm)) {
                foreach (\App\Support\PayrollTotals::reconcile($gm) as $field => $message) {
                    $problems[] = ['employee' => $label, 'field' => $field, 'message' => $message];
                }
            }
        }
        if ($problems !== []) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'error' => 'Payroll cannot be run: '.count($problems).' problem(s) found. Nothing was saved.',
                'code' => 'PAYROLL_ROWS_NOT_PROCESSABLE',
                'blockingErrors' => $problems,
            ], 422));
        }
    }

    /** All payslips, monthly snapshots, arrear settlement, and draft finalization run under the caller transaction. */
    private function executePayrollRunInTransaction(
        HrmsUser $user,
        HrmsPayrollPeriod $period,
        array $rows,
        int $year,
        int $month,
        int $runDay,
        bool $completeMissing,
    ): JsonResponse {
        $periodStart = $period->period_start?->format('Y-m-d') ?? sprintf('%04d-%02d-01', $year, $month);
        $daysInMonth = (int) date('t', strtotime($periodStart));
        $effectiveRunDay = min(max(1, $runDay), $daysInMonth);
        $periodEnd = sprintf('%04d-%02d-%02d', $year, $month, $effectiveRunDay);

        $generated = 0;
        $createdByEmployeeId = $this->employeeRecordIdForUser($user->id, $user->company_id);
        $masterEmployeeIds = array_flip($this->collectPayrollEmployeeUserIds((string) $user->company_id, true, $periodStart));
        $monthlyPayrollIdsByEmployee = [];
        $arrearLineIdsByEmployee = [];
        $payrollConfig = $this->fieldService->getPayrollConfig((string) $user->company_id);
        $companyId = (string) $user->company_id;

        $normalizedRows = array_values(array_filter($rows, static fn ($row) => is_array($row)));
        usort($normalizedRows, static function (array $a, array $b): int {
            $aId = (string) ($a['employee_user_id'] ?? $a['employeeUserId'] ?? '');
            $bId = (string) ($b['employee_user_id'] ?? $b['employeeUserId'] ?? '');

            return strcmp($aId, $bId);
        });

        $employeeUserIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row) => is_string($row['employee_user_id'] ?? $row['employeeUserId'] ?? null)
                ? ($row['employee_user_id'] ?? $row['employeeUserId'])
                : null,
            $normalizedRows,
        ))));

        $existingPayslipUserIds = HrmsPayslip::query()
            ->where('payroll_period_id', $period->id)
            ->whereIn('employee_user_id', $employeeUserIds)
            ->pluck('employee_user_id')
            ->flip()
            ->all();

        $existingMonthlyByUserId = HrmsGovernmentMonthlyPayroll::query()
            ->where('payroll_period_id', $period->id)
            ->where('company_id', $user->company_id)
            ->whereIn('employee_user_id', $employeeUserIds)
            ->get()
            ->keyBy('employee_user_id');
        $existingMonthlyUserIds = $existingMonthlyByUserId->keys()->flip()->all();

        $usersById = HrmsUser::query()
            ->where('company_id', $user->company_id)
            ->whereIn('id', $employeeUserIds)
            ->get()
            ->keyBy('id');

        // collectPayrollEmployeeUserIds() accepts masters identified by user_id
        // when employee_user_id is null; key them the same way here so such an
        // employee still gets the authoritative recalculation and master data.
        $mastersByUserId = HrmsPayrollMaster::query()
            ->where('company_id', $user->company_id)
            ->where(function ($q) use ($employeeUserIds) {
                $q->whereIn('employee_user_id', $employeeUserIds)->orWhereIn('user_id', $employeeUserIds);
            })
            ->whereNull('effective_to')
            ->orderByDesc('effective_start_date')
            ->get()
            ->unique(fn (HrmsPayrollMaster $m) => (string) ($m->employee_user_id ?? $m->user_id))
            ->keyBy(fn (HrmsPayrollMaster $m) => (string) ($m->employee_user_id ?? $m->user_id));

        if (! $completeMissing) {
            // Never drop a submitted employee silently: a partial run would mark the
            // whole month generated and the remaining employees could not be run.
            $this->assertRunRowsProcessable(
                $normalizedRows,
                $masterEmployeeIds,
                $usersById,
                $mastersByUserId,
                $existingPayslipUserIds,
                $existingMonthlyUserIds,
                $daysInMonth,
            );
        }

        $processRow = function (array $row) use (
            $user,
            $period,
            $year,
            $month,
            $daysInMonth,
            $periodEnd,
            $createdByEmployeeId,
            $masterEmployeeIds,
            $payrollConfig,
            $companyId,
            $completeMissing,
            $existingPayslipUserIds,
            $existingMonthlyUserIds,
            $existingMonthlyByUserId,
            $usersById,
            $mastersByUserId,
            &$generated,
            &$monthlyPayrollIdsByEmployee,
            &$arrearLineIdsByEmployee,
        ): void {
            $employeeUserId = $row['employee_user_id'] ?? $row['employeeUserId'] ?? null;
            if (! is_string($employeeUserId) || $employeeUserId === '') {
                return;
            }

            $lineIds = $row['arrear_line_ids'] ?? $row['arrearLineIds'] ?? null;
            if (! is_array($lineIds) && is_array($row['arrear_lines'] ?? $row['arrearLines'] ?? null)) {
                $lineIds = array_values(array_filter(array_map(
                    static fn ($line) => is_array($line) ? ($line['id'] ?? null) : null,
                    $row['arrear_lines'] ?? $row['arrearLines'],
                )));
            }
            if (is_array($lineIds) && $lineIds !== []) {
                $arrearLineIdsByEmployee[$employeeUserId] = array_values(array_unique(array_filter(
                    array_map(static fn ($id) => is_string($id) ? $id : null, $lineIds),
                )));
            }

            // Completing missing payslips is restricted to the persisted
            // monthly-payroll population, never today's Payroll Master list.
            if ($completeMissing && ! $existingMonthlyByUserId->has($employeeUserId)) {
                return;
            }
            if (! $completeMissing && ! isset($masterEmployeeIds[$employeeUserId])) {
                return;
            }

            $empUser = $usersById->get($employeeUserId);
            if (! $empUser) {
                return;
            }

            if (isset($existingPayslipUserIds[$employeeUserId])
                || (! $completeMissing && isset($existingMonthlyUserIds[$employeeUserId]))) {
                return;
            }

            $payDays = (float) ($row['pay_days'] ?? $row['payDays'] ?? 0);
            $payrollMode = $row['payroll_mode'] ?? $row['payrollMode'] ?? 'private';
            $gm = $row['government_monthly'] ?? $row['governmentMonthly'] ?? null;
            $generatedMonthly = $existingMonthlyByUserId->get($employeeUserId);
            if ($completeMissing && $generatedMonthly) {
                // Ignore client recalculation for historical rows.  The saved
                // monthly record is the sole source for a replacement payslip.
                $payDays = (float) ($generatedMonthly->paid_days ?? 0);
                $payrollMode = 'government';
                $gm = $this->governmentMonthlyPreviewFromDb($generatedMonthly);
            }
            if (is_array($gm)) {
                try {
                    $gm['leaveRemarks'] = $this->normalizeLeaveRemarks(
                        $row['leaveRemarks'] ?? $row['leave_remarks'] ?? $gm['leaveRemarks'] ?? $gm['leave_remarks'] ?? null,
                    );
                } catch (\InvalidArgumentException $e) {
                    abort(422, $e->getMessage());
                }
            }
            $subjectEmployeeId = $this->employeeRecordIdForUser($employeeUserId, $user->company_id);
            $master = $mastersByUserId->get($employeeUserId);
            $bank = $this->bankDetailsForPayslip($master, $empUser);

            if ($payrollMode === 'government' && is_array($gm)) {
                // The browser may recalculate a preview, but tariff charges are always
                // recalculated from the effective server-side tariff immediately before
                // a new payroll is persisted.  Generated historical rows are excluded:
                // they remain an immutable snapshot when completing a missing payslip.
                if (! $completeMissing && $master) {
                    $govRecalc = is_array($row['govRecalc'] ?? $row['gov_recalc'] ?? null)
                        ? ($row['govRecalc'] ?? $row['gov_recalc']) : [];
                    $gm = $this->applyAuthoritativeGovernmentPayrollAmounts(
                        $gm,
                        $master,
                        $companyId,
                        $periodEnd,
                        (bool) ($govRecalc['electricityManualOverride'] ?? $govRecalc['electricity_manual_override'] ?? false),
                    );
                    $row['grossPay'] = (float) ($gm['totalEarnings'] ?? 0);
                    $row['deductions'] = (float) ($gm['totalDeductions'] ?? 0);
                    $row['netPay'] = (float) ($gm['netSalary'] ?? 0);
                    $row['takeHome'] = (float) ($gm['netSalary'] ?? 0);
                }
                $ded = is_array($gm['deductions'] ?? null) ? $gm['deductions'] : [];
                $pfEmpGov = (float) ($row['pf_employee'] ?? $row['pfEmployee'] ?? 0);
                if ($completeMissing || $pfEmpGov <= 0) {
                    $pfEmpGov = (float) (($ded['cpf'] ?? 0) + ($ded['daCpf'] ?? $ded['da_cpf'] ?? 0)
                        + ($ded['vpf'] ?? 0) + ($ded['pfLoan'] ?? $ded['pf_loan'] ?? 0));
                }

                $payslip = HrmsPayslip::create([
                    'company_id' => $user->company_id,
                    'employee_id' => $subjectEmployeeId,
                    'employee_user_id' => $employeeUserId,
                    'payroll_period_id' => $period->id,
                    'payroll_mode' => 'government',
                    'basic' => (float) ($gm['basicPaid'] ?? $gm['basic_paid'] ?? 0),
                    'hra' => (float) ($gm['hraPaid'] ?? $gm['hra_paid'] ?? 0),
                    'medical' => (float) ($gm['medicalPaid'] ?? $gm['medical_paid'] ?? 0),
                    'trans' => (float) ($gm['transportPaid'] ?? $gm['transport_paid'] ?? 0),
                    'lta' => 0,
                    'personal' => 0,
                    'allowances' => 0,
                    'deductions' => (float) ($gm['totalDeductions'] ?? $gm['total_deductions'] ?? $row['deductions'] ?? 0),
                    'gross_pay' => (float) ($gm['totalEarnings'] ?? $gm['total_earnings'] ?? $row['grossPay'] ?? $row['gross_pay'] ?? 0),
                    'net_pay' => (float) ($gm['netSalary'] ?? $gm['net_salary'] ?? $row['takeHome'] ?? $row['take_home'] ?? $row['netPay'] ?? 0),
                    'pay_days' => $payDays,
                    'ctc' => (float) ($row['ctc'] ?? 0),
                    'pf_employee' => $pfEmpGov,
                    'pf_employer' => 0,
                    'esic_employee' => 0,
                    'esic_employer' => 0,
                    'professional_tax' => (float) ($ded['pt'] ?? $row['profTax'] ?? $row['prof_tax'] ?? 0),
                    'incentive' => (float) ($row['incentive'] ?? 0),
                    'pr_bonus' => (float) ($row['pr_bonus'] ?? $row['prBonus'] ?? 0),
                    'reimbursement' => (float) ($row['reimbursement'] ?? 0),
                    'tds' => (float) ($ded['incomeTax'] ?? $ded['income_tax'] ?? $row['tds'] ?? 0),
                    'bank_name' => $bank['bank_name'],
                    'bank_account_number' => $bank['bank_account_number'],
                    'bank_ifsc' => $bank['bank_ifsc'],
                    'generated_at' => now(),
                    'created_by' => $createdByEmployeeId,
                ]);

                $govMonthlyId = $completeMissing && $generatedMonthly
                    ? tap($generatedMonthly, fn (HrmsGovernmentMonthlyPayroll $monthly) => $monthly->update(['payslip_id' => $payslip->id]))->id
                    : $this->insertGovernmentMonthlyFromPreview(
                        $companyId,
                        $period->id,
                        $employeeUserId,
                        $payslip->id,
                        $master?->id,
                        $year,
                        $month,
                        $daysInMonth,
                        (int) round($payDays),
                        $gm,
                        (int) ($master?->pay_level ?? $empUser->government_pay_level ?? 0),
                        (float) ($master?->da_percent ?? 53),
                        $periodEnd,
                        $payrollConfig,
                    );
                if ($govMonthlyId) {
                    $monthlyPayrollIdsByEmployee[$employeeUserId] = $govMonthlyId;
                }
            } else {
                HrmsPayslip::create([
                    'company_id' => $user->company_id,
                    'employee_id' => $subjectEmployeeId,
                    'employee_user_id' => $employeeUserId,
                    'payroll_period_id' => $period->id,
                    'payroll_mode' => $payrollMode,
                    'basic' => (float) ($row['basic'] ?? 0),
                    'hra' => (float) ($row['hra'] ?? 0),
                    'medical' => (float) ($row['medical'] ?? 0),
                    'trans' => (float) ($row['trans'] ?? 0),
                    'lta' => (float) ($row['lta'] ?? 0),
                    'personal' => (float) ($row['personal'] ?? 0),
                    'allowances' => (float) ($row['allowances'] ?? 0),
                    'deductions' => (float) ($row['deductions'] ?? 0),
                    'gross_pay' => (float) ($row['gross_pay'] ?? $row['grossPay'] ?? 0),
                    'net_pay' => (float) ($row['take_home'] ?? $row['takeHome'] ?? $row['net_pay'] ?? $row['netPay'] ?? 0),
                    'pay_days' => $payDays,
                    'ctc' => (float) ($row['ctc'] ?? 0),
                    'pf_employee' => (float) ($row['pf_employee'] ?? $row['pfEmployee'] ?? 0),
                    'pf_employer' => (float) ($row['pf_employer'] ?? $row['pfEmployer'] ?? 0),
                    'esic_employee' => (float) ($row['esic_employee'] ?? $row['esicEmployee'] ?? 0),
                    'esic_employer' => (float) ($row['esic_employer'] ?? $row['esicEmployer'] ?? 0),
                    'professional_tax' => (float) ($row['prof_tax'] ?? $row['profTax'] ?? 0),
                    'incentive' => (float) ($row['incentive'] ?? 0),
                    'pr_bonus' => (float) ($row['pr_bonus'] ?? $row['prBonus'] ?? 0),
                    'reimbursement' => (float) ($row['reimbursement'] ?? 0),
                    'tds' => (float) ($row['tds'] ?? 0),
                    'bank_name' => $bank['bank_name'],
                    'bank_account_number' => $bank['bank_account_number'],
                    'bank_ifsc' => $bank['bank_ifsc'],
                    'generated_at' => now(),
                    'created_by' => $createdByEmployeeId,
                ]);
            }

            $generated++;
        };

        foreach (array_chunk($normalizedRows, 25) as $chunk) {
            DB::transaction(function () use ($chunk, $processRow): void {
                foreach ($chunk as $row) {
                    $processRow($row);
                }
            });
        }

        DB::transaction(function () use ($user, $period, $year, $month, &$monthlyPayrollIdsByEmployee, &$arrearLineIdsByEmployee): void {
            $this->arrearService->persistArrearLinesForPayrollConfirm(
                (string) $user->company_id,
                $year,
                $month,
                (string) $period->id,
            );

            $this->arrearService->markArrearLinesAsPaidForPayrollRun(
                $period,
                (string) $user->id,
                $monthlyPayrollIdsByEmployee,
                $arrearLineIdsByEmployee,
            );
        });

        if (! $completeMissing && $generated !== count($normalizedRows)) {
            // Defensive: assertRunRowsProcessable() should make this unreachable.
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'error' => "Payroll run incomplete: {$generated} of ".count($normalizedRows).' employees were generated. Nothing was saved.',
                'code' => 'PAYROLL_RUN_INCOMPLETE',
            ], 422));
        }

        if ($generated === 0) {
            return response()->json([
                'error' => $completeMissing
                    ? 'No missing payslips were created. All listed employees may already have payslips for this period.'
                    : 'No payslips were created. Check pay days, payroll master, and that payroll was not already run.',
            ], 400);
        }

        $this->draftService->markFinalized(
            (string) $user->company_id,
            $year,
            $month,
            (string) $period->id,
            (string) $user->id,
        );

        app(\App\Services\PayrollRunRevisionService::class)->capture(
            $period,
            (string) $user->id,
            $completeMissing ? 'complete_missing' : 'generated',
            $completeMissing ? 'Completed missing payslips from saved payroll snapshots.' : 'Payroll generated.',
        );
        // Finalise snapshot: every employee's complete salary + the one-month overrides used. Only months generated
        // from now on get one; completing missing payslips of such a month refreshes it.
        $snapshots = app(\App\Services\PayrollFinalisedSnapshotService::class);
        $overridesUsed = \App\Services\PayrollFinalisedSnapshotService::overridesFromRunRows($normalizedRows);
        if ($completeMissing) {
            $snapshots->refreshIfPresent($period, (string) $user->id, 'complete_missing', $overridesUsed);
        } else {
            $snapshots->capture($period, (string) $user->id, 'generated', $overridesUsed);
        }

        return response()->json([
            'ok' => true,
            'periodId' => $period->id,
            'periodName' => $period->period_name,
            'periodStart' => $period->period_start?->format('Y-m-d'),
            'periodEnd' => $period->period_end?->format('Y-m-d'),
            'payslipsGenerated' => $generated,
            'completeMissing' => $completeMissing,
        ]);
    }

    public function storePayslips(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'payslips' => ['required', 'array'],
            'payslips.*.employee_user_id' => ['required', 'uuid'],
            'payslips.*.payroll_period_id' => ['required', 'uuid'],
            'payslips.*.basic' => ['nullable', 'numeric'],
            'payslips.*.hra' => ['nullable', 'numeric'],
            'payslips.*.allowances' => ['nullable', 'numeric'],
            'payslips.*.deductions' => ['nullable', 'numeric'],
            'payslips.*.gross_pay' => ['nullable', 'numeric'],
            'payslips.*.net_pay' => ['nullable', 'numeric'],
        ]);

        $createdByEmployeeId = $this->employeeRecordIdForUser($user->id, $user->company_id);
        $created = [];
        foreach ($data['payslips'] as $slip) {
            $slip['company_id'] = $user->company_id;
            $slip['generated_at'] = now();
            $slip['created_by'] = $createdByEmployeeId;

            $empUser = HrmsUser::find($slip['employee_user_id']);
            if ($empUser) {
                $master = $this->currentMasterForEmployee((string) $user->company_id, $slip['employee_user_id']);
                $bank = $this->bankDetailsForPayslip($master, $empUser);
                $slip['bank_name'] = $bank['bank_name'];
                $slip['bank_account_number'] = $bank['bank_account_number'];
                $slip['bank_ifsc'] = $bank['bank_ifsc'];
                $slip['employee_id'] = $this->employeeRecordIdForUser(
                    $slip['employee_user_id'],
                    $user->company_id,
                );
            }

            $created[] = HrmsPayslip::create($slip);
        }

        return response()->json(['payslips' => $created], 201);
    }

    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $periodId = $request->input('period_id') ?? $request->input('periodId');
        if (! $periodId) {
            return response()->json(['error' => 'period_id required'], 422);
        }

        $period = HrmsPayrollPeriod::where('id', $periodId)
            ->where('company_id', $user->company_id)
            ->first();

        if (! $period) {
            return response()->json(['error' => 'Period not found'], 404);
        }

        $payslips = HrmsPayslip::where('payroll_period_id', $periodId)
            ->where('company_id', $user->company_id)
            ->get();

        if ($payslips->isEmpty()) {
            return response()->json(['error' => 'No payslips found for this period'], 404);
        }

        $employeeUserIdsRaw = $request->input('employee_user_ids') ?? $request->input('employeeUserIds');
        $divisionIdFilter = trim((string) ($request->input('division_id') ?? $request->input('divisionId') ?? ''));
        $departmentIdFilter = trim((string) ($request->input('department_id') ?? $request->input('departmentId') ?? ''));
        $divisionFilter = trim((string) ($request->input('division') ?? ''));
        $departmentFilter = trim((string) ($request->input('department') ?? ''));

        if (is_string($employeeUserIdsRaw) && trim($employeeUserIdsRaw) !== '') {
            $allowedIds = collect(explode(',', $employeeUserIdsRaw))
                ->map(fn (string $id) => trim($id))
                ->filter()
                ->values();
            $payslips = $payslips->whereIn('employee_user_id', $allowedIds)->values();
        } elseif ($divisionIdFilter !== '' || $departmentIdFilter !== '' || $divisionFilter !== '' || $departmentFilter !== '') {
            $slipUserIds = $payslips->pluck('employee_user_id')->filter()->unique();
            $employeesByUserId = HrmsEmployee::whereIn('user_id', $slipUserIds)
                ->with(['division', 'department'])
                ->get()
                ->keyBy('user_id');
            $usersById = HrmsUser::whereIn('id', $slipUserIds)
                ->get(['id', 'division_id', 'department_id'])
                ->keyBy('id');

            $payslips = $payslips->filter(function (HrmsPayslip $slip) use (
                $employeesByUserId,
                $usersById,
                $divisionIdFilter,
                $departmentIdFilter,
                $divisionFilter,
                $departmentFilter,
            ) {
                $uid = (string) $slip->employee_user_id;
                $emp = $employeesByUserId->get($uid);
                $usr = $usersById->get($uid);
                $divId = $emp?->division_id ?? $usr?->division_id;
                $depId = $emp?->department_id ?? $usr?->department_id;

                if ($divisionIdFilter !== '' && (string) $divId !== $divisionIdFilter) {
                    return false;
                }
                if ($departmentIdFilter !== '' && (string) $depId !== $departmentIdFilter) {
                    return false;
                }
                if ($divisionFilter !== '' && $divisionIdFilter === '') {
                    $divName = $emp?->division?->name ?? '';
                    if (strcasecmp(trim((string) $divName), $divisionFilter) !== 0) {
                        return false;
                    }
                }
                if ($departmentFilter !== '' && $departmentIdFilter === '') {
                    $depName = $emp?->department?->name ?? '';
                    if (strcasecmp(trim((string) $depName), $departmentFilter) !== 0) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        if ($payslips->isEmpty()) {
            return response()->json(['error' => 'No payslips match the selected filters'], 404);
        }

        $userIds = $payslips->pluck('employee_user_id')->filter()->unique()->values();
        $employeesByUserId = HrmsEmployee::whereIn('user_id', $userIds)
            ->with(['division', 'department', 'designation'])
            ->get()
            ->keyBy('user_id');
        $users = HrmsUser::whereIn('id', $userIds)
            ->get(['id', 'name', 'email', 'division_id', 'department_id', 'designation'])
            ->map(function (HrmsUser $employeeUser) use ($employeesByUserId) {
                $employee = $employeesByUserId->get($employeeUser->id);

                return [
                    'id' => $employeeUser->id,
                    'name' => $employeeUser->name,
                    'email' => $employeeUser->email,
                    'division' => $employee?->division?->name,
                    'department' => $employee?->department?->name,
                    'designation' => $employee?->designation?->title ?? $employeeUser->designation,
                ];
            })
            ->values();

        $governmentMonthly = HrmsGovernmentMonthlyPayroll::where('payroll_period_id', $periodId)
            ->where('company_id', $user->company_id)
            ->whereIn('employee_user_id', $userIds)
            ->get();

        return response()->json([
            'period' => [
                'id' => $period->id,
                'periodStart' => $period->period_start?->format('Y-m-d'),
                'periodName' => $period->period_name,
                // The export banner must use persisted payroll state, not the
                // mere presence of saved snapshot rows.
                'isLocked' => (bool) $period->is_locked,
            ],
            'payslips' => $payslips,
            'users' => $users,
            'governmentMonthly' => $governmentMonthly,
            'payrollConfig' => array_merge(
                $this->fieldService->getPayrollConfig((string) $user->company_id),
                [
                    'nightAllowanceRates' => $this->nightAllowanceService->listForCompany((string) $user->company_id, true),
                ],
            ),
        ]);
    }

    /**
     * Build a historical preview exclusively from cirt_monthly_payroll rows.
     * Current employee records are consulted for display/filter metadata only;
     * no Payroll Master values are used to calculate or extend the snapshot.
     */
    private function generatedMonthlyPreviewResponse(
        HrmsUser $requestUser,
        HrmsPayrollPeriod $period,
        int $year,
        int $month,
        int $runDay,
        string $periodStart,
        string $periodEndThroughRun,
        int $daysInMonth,
        bool $returnAll,
        int $page,
        int $perPage,
        string $search,
        string $filterDepartment,
        string $filterDivision,
        string $filterDesignation,
    ): JsonResponse {
        $companyId = (string) $requestUser->company_id;
        $govRows = HrmsGovernmentMonthlyPayroll::query()
            ->where('company_id', $companyId)
            ->where('payroll_period_id', $period->id)
            ->get()
            ->keyBy('employee_user_id');
        $employeeUserIds = $govRows->keys()->filter()->values()->all();
        $payslips = HrmsPayslip::query()
            ->where('company_id', $companyId)
            ->where('payroll_period_id', $period->id)
            ->whereIn('employee_user_id', $employeeUserIds)
            ->get()
            ->keyBy('employee_user_id');
        $usersById = HrmsUser::query()->whereIn('id', $employeeUserIds)->get()->keyBy('id');
        $employeesByUserId = HrmsEmployee::query()
            ->whereIn('user_id', $employeeUserIds)
            ->with(['division', 'department'])
            ->get()
            ->keyBy('user_id');

        $rows = [];
        foreach ($govRows as $employeeUserId => $gov) {
            $employee = $employeesByUserId->get($employeeUserId);
            $employeeUser = $usersById->get($employeeUserId);
            $department = $employee?->department?->name;
            $division = $employee?->division?->name;
            $designation = $employeeUser?->designation;
            $employeeCode = $employee?->employee_code ?? $employeeUser?->employee_code;

            if ($search !== '') {
                if (! \App\Support\SearchText::matches(
                    $search,
                    (string) $employeeCode,
                    (string) ($employeeUser?->name ?? ''),
                    (string) ($employeeUser?->email ?? ''),
                )) {
                    continue;
                }
            }
            if ($filterDepartment !== '' && strcasecmp((string) $department, $filterDepartment) !== 0) {
                continue;
            }
            if ($filterDivision !== '' && strcasecmp((string) $division, $filterDivision) !== 0) {
                continue;
            }
            if ($filterDesignation !== '' && strcasecmp((string) $designation, $filterDesignation) !== 0) {
                continue;
            }

            $slip = $payslips->get($employeeUserId);
            $rows[] = $this->mapGeneratedMonthlyToPreviewRow(
                $gov,
                $employeeUser,
                $employee,
                $slip,
            );
        }

        $total = count($rows);
        $pageRows = $returnAll
            ? $rows
            : array_slice($rows, ($page - 1) * $perPage, $perPage);
        $meta = $returnAll
            ? ApiPagination::meta($total, 1, max(1, $total))
            : ApiPagination::meta($total, $page, $perPage);
        $missingPayslipCount = $govRows->keys()->diff($payslips->keys())->count();
        $arrearEnriched = $this->enrichPreviewWithArrears(
            $pageRows,
            $companyId,
            $year,
            $month,
            $period->id,
            true,
        );

        $previewBase = [
            'year' => $year,
            'month' => $month,
            'runDay' => $runDay,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEndThroughRun,
            'periodName' => $period->period_name ?? date('F Y', strtotime($periodStart)).' (through day '.$runDay.')',
            'daysInMonth' => $daysInMonth,
            'workingDaysInFullMonth' => $daysInMonth,
            'workingDaysThroughRunDay' => $runDay,
            'effectiveRunDay' => $runDay,
        ];

        return response()->json([
            'preview' => array_merge($previewBase, [
                'alreadyRun' => true,
                'existingPeriodId' => $period->id,
                'revision' => app(\App\Services\PayrollRunRevisionService::class)->currentRevision($companyId, (string) $period->id),
                'isLocked' => (bool) $period->is_locked,
                // The set being checked is precisely the generated monthly set.
                'payrollComplete' => $missingPayslipCount === 0,
                'missingPayslipCount' => $missingPayslipCount,
                'rows' => $arrearEnriched['rows'],
                'meta' => $meta,
                'arrearWarnings' => $arrearEnriched['warnings'],
                'arrearPeriods' => $arrearEnriched['arrearPeriods'] ?? [],
            ]),
            'payrollConfig' => array_merge($this->fieldService->getPayrollConfig($companyId), [
                'nightAllowanceRates' => $this->nightAllowanceService->listForCompany($companyId, true),
                'electricityTariff' => $this->electricityTariffForDate($companyId, $periodEndThroughRun),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function mapGeneratedMonthlyToPreviewRow(
        HrmsGovernmentMonthlyPayroll $gov,
        ?HrmsUser $user,
        ?HrmsEmployee $employee,
        ?HrmsPayslip $payslip,
    ): array {
        $governmentMonthly = $this->governmentMonthlyPreviewFromDb($gov);
        $deductions = (float) ($gov->total_deductions ?? 0);
        $gross = (float) ($gov->total_earnings ?? 0);
        $net = (float) ($gov->net_salary ?? 0);
        // Generated rows can be opened without a current Payroll Master. Keep a
        // complete recalculation context so a Run Payroll edit never attempts to
        // calculate with the partial leave-only payload that older responses sent.
        $grossBasic = (float) ($gov->basic_actual ?? 0);
        $daPercent = $grossBasic > 0
            ? round(((float) ($gov->da_actual ?? 0) / $grossBasic) * 100, 2)
            : 53.0;
        $hraPercent = $grossBasic > 0
            ? round(((float) ($gov->hra_actual ?? 0) / $grossBasic) * 100, 2)
            : 30.0;
        $payLevel = max(1, (int) ($gov->pay_level ?? $user?->government_pay_level ?? 1));
        // Bank details, same order as the payslip view: the account saved on the payslip at Generate, else the current
        // Payroll Master, else the employee's own saved details. Without these a generated month's Bank Letter found no
        // account for anyone and every format refused to download.
        // When the current Master has no account (or none is open), the Master this month was generated from is used.
        $currentMaster = $this->currentMasterForEmployee((string) $gov->company_id, (string) $gov->employee_user_id);
        $runMaster = $gov->payroll_master_id && (string) $gov->payroll_master_id !== (string) $currentMaster?->id
            ? HrmsPayrollMaster::query()->find($gov->payroll_master_id)
            : null;
        $bankCurrent = $user ? $this->bankDetailsForPayslip($currentMaster, $user) : ['bank_name' => null, 'bank_account_number' => null, 'bank_ifsc' => null];
        $bank = [
            'bank_name' => $this->firstNonEmptyString($currentMaster?->bank_name, $runMaster?->bank_name, $bankCurrent['bank_name']),
            'bank_account_number' => $this->firstNonEmptyString($currentMaster?->bank_account_number, $runMaster?->bank_account_number, $bankCurrent['bank_account_number']),
            'bank_ifsc' => $this->firstNonEmptyString($currentMaster?->bank_ifsc, $runMaster?->bank_ifsc, $bankCurrent['bank_ifsc']),
        ];

        return [
            'employeeUserId' => $gov->employee_user_id,
            'employeeName' => $user?->name,
            'employeeEmail' => $user?->email ?? '',
            'employeeCode' => $employee?->employee_code ?? $user?->employee_code,
            'bankName' => $this->firstNonEmptyString($payslip?->bank_name, $bank['bank_name']),
            'bankAccountNumber' => $this->firstNonEmptyString($payslip?->bank_account_number, $bank['bank_account_number']),
            'bankIfsc' => $this->firstNonEmptyString($payslip?->bank_ifsc, $bank['bank_ifsc']),
            'department' => $employee?->department?->name,
            'division' => $employee?->division?->name,
            'departmentId' => $employee?->department_id,
            'divisionId' => $employee?->division_id,
            'designation' => $user?->designation,
            'payrollMode' => 'government',
            'payDays' => (int) round((float) ($gov->paid_days ?? 0)),
            'unpaidLeaveDays' => (int) ($gov->unpaid_days ?? 0),
            'grossPay' => \App\Support\Money::roundMoney($gross),
            'deductions' => \App\Support\Money::roundMoney($deductions),
            'netPay' => \App\Support\Money::roundMoney($net),
            'takeHome' => \App\Support\Money::roundMoney($net),
            'pfEmployee' => \App\Support\Money::sum($gov->cpf_amount ?? 0, $gov->da_cpf_amount ?? 0, $gov->vpf_amount ?? 0, $gov->pf_loan_amount ?? 0),
            'pfEmployer' => 0,
            'esicEmployee' => 0,
            'esicEmployer' => 0,
            'profTax' => \App\Support\Money::roundMoney((float) ($gov->pt_amount ?? 0)),
            'tds' => (float) ($gov->income_tax_amount ?? 0),
            'governmentMonthly' => $governmentMonthly,
            // Generated payroll is a historical snapshot: use the quarter
            // metadata persisted with this generated monthly row, never today's
            // quarter assignment or the current Payroll Master mirror.
            'hasQuarter' => (bool) ($gov->has_quarter ?? false),
            'quarterAssigned' => (bool) ($gov->has_quarter ?? false),
            'quarterId' => $gov->quarter_id ?? null,
            'quarterName' => $gov->quarter_name ?? null,
            'quarterType' => $gov->quarter_type ?? null,
            'quarterRent' => (float) ($gov->quarter_rent_amount ?? 0),
            'govRecalc' => [
                'grossBasic' => $grossBasic,
                'daPercent' => $daPercent,
                'hraPercent' => $hraPercent,
                'medicalFixed' => (float) ($gov->medical_actual ?? 0),
                'payLevel' => $payLevel,
                'hplDays' => (int) ($gov->hpl_days ?? 0),
                'eolDays' => (int) ($gov->eol_days ?? 0),
                // The lines this row was saved with, so an audit-mode edit recalculates leave from them rather than
                // from the single-month hplDays / eolDays (which cannot hold lines in more than one month).
                ...(($savedLeaveLines = $this->savedLeaveLines($gov)) !== null ? ['leaveLines' => $savedLeaveLines] : []),
                'leaveRemarks' => $this->normalizeLeaveRemarksSafe($gov->leave_remarks ?? null),
                'electricityUnitsConsumed' => (float) ($gov->electricity_units_consumed ?? 0),
                'nightHours' => (float) ($gov->night_hours ?? 0),
                'nightAllowanceRate' => (float) ($gov->night_allowance_rate ?? 0),
                'nightAllowanceRateBasis' => (string) ($gov->night_allowance_rate_basis ?? 'duty'),
                'nightAllowanceSlabNo' => $gov->night_allowance_slab_no,
                'hasQuarter' => (bool) ($gov->has_quarter ?? false),
                'quarterRent' => (float) ($gov->quarter_rent_amount ?? 0),
                'quarterId' => $gov->quarter_id ?? null,
                'quarterName' => $gov->quarter_name ?? null,
                'quarterType' => $gov->quarter_type ?? null,
                'deductionDefaults' => [
                    'incomeTax' => (float) ($gov->income_tax_amount ?? 0),
                    'pt' => (float) ($gov->pt_amount ?? 0),
                    'lic' => (float) ($gov->lic_amount ?? 0),
                    'cpf' => (float) ($gov->cpf_amount ?? 0),
                    'daCpf' => (float) ($gov->da_cpf_amount ?? 0),
                    'vpf' => (float) ($gov->vpf_amount ?? 0),
                    'pfLoan' => (float) ($gov->pf_loan_amount ?? 0),
                    'postOffice' => (float) ($gov->post_office_amount ?? 0),
                    'creditSociety' => (float) ($gov->credit_society_amount ?? 0),
                    'electricity' => (float) ($gov->electricity_amount ?? 0),
                    'water' => (float) ($gov->water_amount ?? 0),
                    'mess' => (float) ($gov->mess_amount ?? 0),
                    'loanRecovery' => (float) ($gov->loan_recovery_amount ?? 0),
                    'welfare' => (float) ($gov->welfare_amount ?? 0),
                    'hpl' => (float) ($gov->hpl_amount ?? 0),
                    'eol' => (float) ($gov->eol_amount ?? 0),
                    'vehCharge' => (float) ($gov->veh_charge_amount ?? 0),
                    'other' => (float) ($gov->other_deduction_amount ?? 0),
                    'quarterRent' => (float) ($gov->quarter_rent_amount ?? 0),
                ],
            ],
            'monthlyPayrollId' => $gov->id,
            'payslipId' => $payslip?->id,
            'payslipPending' => $payslip === null,
        ];
    }

    private function mapSavedPayslipToPreviewRow(
        HrmsPayslip $payslip,
        ?HrmsUser $user,
        ?HrmsGovernmentMonthlyPayroll $gov,
    ): array {
        $net = (float) ($payslip->net_pay ?? 0);
        $tds = (float) ($payslip->tds ?? 0);
        $inc = (float) ($payslip->incentive ?? 0);
        $bonus = (float) ($payslip->pr_bonus ?? 0);
        $reimb = (float) ($payslip->reimbursement ?? 0);
        $takeHome = $net - $tds + $inc + $bonus + $reimb;
        $isGov = ($payslip->payroll_mode ?? '') === 'government' || $gov !== null;

        $master = $user
            ? $this->currentMasterForEmployee((string) ($user->company_id ?? ''), (string) $payslip->employee_user_id)
            : null;
        $bank = $user
            ? $this->bankDetailsForPayslip($master, $user)
            : [
                'bank_name' => $payslip->bank_name,
                'bank_account_number' => $payslip->bank_account_number,
                'bank_ifsc' => $payslip->bank_ifsc,
            ];

        return [
            'employeeUserId' => $payslip->employee_user_id,
            'employeeName' => $user?->name,
            'employeeEmail' => $user?->email ?? '',
            'employeeCode' => $master?->employee_code,
            'bankName' => $this->firstNonEmptyString($payslip->bank_name, $bank['bank_name']),
            'bankAccountNumber' => $this->firstNonEmptyString(
                $payslip->bank_account_number,
                $bank['bank_account_number'],
            ),
            'bankIfsc' => $this->firstNonEmptyString($payslip->bank_ifsc, $bank['bank_ifsc']),
            'payDays' => $gov
                ? (int) round((float) ($gov->paid_days ?? $payslip->pay_days ?? 0))
                : (int) ($payslip->pay_days ?? 0),
            'unpaidLeaveDays' => $gov ? (int) ($gov->unpaid_days ?? 0) : 0,
            'grossPay' => \App\Support\Money::roundMoney((float) ($gov->total_earnings ?? $payslip->gross_pay ?? 0)),
            'pfEmployee' => \App\Support\Money::roundMoney((float) ($payslip->pf_employee ?? 0)),
            'pfEmployer' => \App\Support\Money::roundMoney((float) ($payslip->pf_employer ?? 0)),
            'esicEmployee' => \App\Support\Money::roundMoney((float) ($payslip->esic_employee ?? 0)),
            'esicEmployer' => \App\Support\Money::roundMoney((float) ($payslip->esic_employer ?? 0)),
            'profTax' => \App\Support\Money::roundMoney((float) ($payslip->professional_tax ?? 0)),
            'deductions' => \App\Support\Money::roundMoney((float) ($gov->total_deductions ?? $payslip->deductions ?? 0)),
            'netPay' => \App\Support\Money::roundMoney((float) ($gov->net_salary ?? $net)),
            'incentive' => $inc,
            'prBonus' => $bonus,
            'reimbursement' => $reimb,
            'tds' => $tds,
            'takeHome' => \App\Support\Money::roundMoney($takeHome),
            'ctc' => \App\Support\Money::roundMoney((float) ($payslip->ctc ?? 0)),
            'payrollMode' => $isGov ? 'government' : 'private',
            'governmentMonthly' => $this->governmentMonthlyPreviewFromDb($gov),
            'monthlyPayrollId' => $gov?->id,
            'payslipId' => $payslip->id,
            'payslipPending' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function governmentMonthlyPreviewFromDb(?HrmsGovernmentMonthlyPayroll $gov): ?array
    {
        if (! $gov) {
            return null;
        }

        $num = static fn ($v): float => is_numeric($v) ? (float) $v : 0.0;

        return [
            'id' => $gov->id,
            'basicActual' => $num($gov->basic_actual),
            'basicPaid' => $num($gov->basic_paid),
            'daActual' => $num($gov->da_actual),
            'daPaid' => $num($gov->da_paid),
            'transportActual' => $num($gov->transport_actual),
            'transportPaid' => $num($gov->transport_paid),
            'hraActual' => $num($gov->hra_actual),
            'hraPaid' => $num($gov->hra_paid),
            'medicalActual' => $num($gov->medical_actual),
            'medicalPaid' => $num($gov->medical_paid),
            'extraWorkAllowanceActual' => $num($gov->extra_work_allowance_actual),
            'extraWorkAllowancePaid' => $num($gov->extra_work_allowance_paid),
            'nightAllowanceActual' => $num($gov->night_allowance_actual),
            'nightAllowancePaid' => $num($gov->night_allowance_paid),
            'uniformAllowanceActual' => $num($gov->uniform_allowance_actual),
            'uniformAllowancePaid' => $num($gov->uniform_allowance_paid),
            'educationAllowanceActual' => $num($gov->education_allowance_actual),
            'educationAllowancePaid' => $num($gov->education_allowance_paid),
            'daArrearsActual' => $num($gov->da_arrears_paid),
            'daArrearsPaid' => $num($gov->da_arrears_paid),
            'transportArrearsActual' => $num($gov->transport_arrears_paid),
            'transportArrearsPaid' => $num($gov->transport_arrears_paid),
            'grossArrear' => $num($gov->gross_arrear ?? 0),
            'cpfArrear' => $num($gov->cpf_arrear ?? 0),
            'netArrear' => $num($gov->net_arrear ?? 0),
            'encashmentActual' => $num($gov->encashment_actual),
            'encashmentPaid' => $num($gov->encashment_paid),
            'encashmentDaActual' => $num($gov->encashment_da_actual),
            'encashmentDaPaid' => $num($gov->encashment_da_paid),
            'customEarnings' => $this->customFieldMapFromGov($gov, 'custom_earnings'),
            'customDeductions' => $this->customFieldMapFromGov($gov, 'custom_deductions'),
            'totalEarnings' => $num($gov->total_earnings),
            'totalDeductions' => $num($gov->total_deductions),
            'netSalary' => $num($gov->net_salary),
            'quarterRent' => $num($gov->quarter_rent_amount ?? 0),
            'quarter_rent' => $num($gov->quarter_rent_amount ?? 0),
            'hasQuarter' => (bool) ($gov->has_quarter ?? false),
            'quarterId' => $gov->quarter_id ?? null,
            'quarterName' => $gov->quarter_name ?? null,
            'quarterType' => $gov->quarter_type ?? null,
            'hplDays' => (int) ($gov->hpl_days ?? 0),
            'eolDays' => (int) ($gov->eol_days ?? 0),
            'hpl_days' => (int) ($gov->hpl_days ?? 0),
            'eol_days' => (int) ($gov->eol_days ?? 0),
            'leaveRemarks' => $this->normalizeLeaveRemarksSafe($gov->leave_remarks ?? null),
            'leave_remarks' => $this->normalizeLeaveRemarksSafe($gov->leave_remarks ?? null),
            'eolReferenceMonth' => $gov->eol_reference_month ? (int) $gov->eol_reference_month : null,
            'eolReferenceYear' => $gov->eol_reference_year ? (int) $gov->eol_reference_year : null,
            'hplReferenceMonth' => $gov->hpl_reference_month ? (int) $gov->hpl_reference_month : null,
            'hplReferenceYear' => $gov->hpl_reference_year ? (int) $gov->hpl_reference_year : null,
            'eolBasisAmount' => $num($gov->eol_basis_amount ?? 0),
            'hplBasisAmount' => $num($gov->hpl_basis_amount ?? 0),
            'eolAdjustment' => isset($gov->eol_adjustment) ? $num($gov->eol_adjustment) : null,
            'hplAdjustment' => isset($gov->hpl_adjustment) ? $num($gov->hpl_adjustment) : null,
            'leaveLines' => $this->savedLeaveLines($gov),
            'electricityUnitsConsumed' => $num($gov->electricity_units_consumed ?? 0),
            'electricityUnitRate' => $num($gov->electricity_unit_rate ?? 0),
            'electricityTariffId' => $gov->electricity_tariff_id ?? null,
            'electricitySthirAakar' => $num($gov->electricity_sthir_aakar ?? 0),
            'electricityConsumptionCharge' => $num($gov->electricity_consumption_charge ?? 0),
            'electricityVahanAakar' => $num($gov->electricity_vahan_aakar ?? 0),
            'electricityFuelCharge' => $num($gov->electricity_fuel_charge ?? 0),
            'electricityDuty' => $num($gov->electricity_duty ?? 0),
            'electricityTotal' => $num($gov->electricity_total ?? $gov->electricity_amount ?? 0),
            'electricityApplicable' => (bool) ($gov->electricity_applicable ?? true),
            'electricityMode' => (string) ($gov->electricity_mode ?? 'unit_based'),
            'nightHours' => $num($gov->night_hours ?? 0),
            'nightAllowanceRate' => $num($gov->night_allowance_rate ?? 0),
            'nightAllowanceRateBasis' => (string) ($gov->night_allowance_rate_basis ?? 'duty'),
            'nightAllowanceAmount' => $num($gov->night_allowance_amount ?? 0),
            'nightAllowanceSlabNo' => $gov->night_allowance_slab_no ? (int) $gov->night_allowance_slab_no : null,
            'nightAllowanceManualOverride' => (bool) ($gov->night_allowance_manual_override ?? false),
            'nightAllowanceBasicCeiling' => $num($gov->night_allowance_basic_ceiling ?? 0),
            'nightAllowanceEligible' => (bool) ($gov->night_allowance_eligible ?? true),
            'deductions' => [
                'incomeTax' => $num($gov->income_tax_amount),
                'pt' => $num($gov->pt_amount),
                'lic' => $num($gov->lic_amount),
                'cpf' => $num($gov->cpf_amount),
                'daCpf' => $num($gov->da_cpf_amount),
                'vpf' => $num($gov->vpf_amount),
                'pfLoan' => $num($gov->pf_loan_amount),
                'postOffice' => $num($gov->post_office_amount),
                'creditSociety' => $num($gov->credit_society_amount),
                'electricity' => $num($gov->electricity_amount),
                'water' => $num($gov->water_amount),
                'mess' => $num($gov->mess_amount),
                'loanRecovery' => $num($gov->loan_recovery_amount),
                'welfare' => $num($gov->welfare_amount),
                'hpl' => $num($gov->hpl_amount ?? 0),
                'eol' => $num($gov->eol_amount ?? 0),
                'vehCharge' => $num($gov->veh_charge_amount),
                'other' => $num($gov->other_deduction_amount),
                'quarterRent' => $num($gov->quarter_rent_amount ?? 0),
            ],
        ];
    }

    /**
     * Normalize optional leave remarks for monthly payroll (not used in calculations).
     *
     * @throws \InvalidArgumentException
     */
    private function normalizeLeaveRemarks(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) && ! is_numeric($value)) {
            throw new \InvalidArgumentException('Remarks must be a string.');
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 2000) {
            throw new \InvalidArgumentException('Remarks must not exceed 2000 characters.');
        }

        return $text;
    }

    /** Read-path normalize: never throw on existing DB values. */
    /**
     * The leave lines stored on a generated row, or null when there are none to trust: the column is empty, or it holds
     * an empty list while the row has HPL / EOL days. The second case is a row amended before amendments saved leave
     * lines (it kept the original run's empty list); null lets the screen build the line from hplDays / eolDays instead
     * of showing "No leave this month" for leave that was deducted.
     *
     * @return list<array<string, mixed>>|null
     */
    private function savedLeaveLines(HrmsGovernmentMonthlyPayroll $gov): ?array
    {
        $raw = $gov->leave_lines ?? null;
        $lines = is_array($raw) ? $raw : (is_string($raw) ? json_decode($raw, true) : null);
        if (! is_array($lines)) {
            return null;
        }
        if ($lines === [] && ((int) ($gov->hpl_days ?? 0) > 0 || (int) ($gov->eol_days ?? 0) > 0)) {
            return null;
        }

        return array_values($lines);
    }

    private function normalizeLeaveRemarksSafe(mixed $value): ?string
    {
        try {
            return $this->normalizeLeaveRemarks($value);
        } catch (\InvalidArgumentException) {
            if (! is_string($value) && ! is_numeric($value)) {
                return null;
            }
            $text = trim((string) $value);

            return $text === '' ? null : mb_substr($text, 0, 2000);
        }
    }

    /** @return array<string, float> */
    private function customFieldMapFromGov(HrmsGovernmentMonthlyPayroll $gov, string $column): array
    {
        $raw = $gov->{$column} ?? null;
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key) && ! is_int($key)) {
                continue;
            }
            $out[(string) $key] = is_numeric($value) ? (float) $value : 0.0;
        }

        return $out;
    }

    /** cirt_payslips.created_by references cirt_employees.id, not cirt_users.id. */
    private function employeeRecordIdForUser(string $userId, string $companyId): ?string
    {
        return HrmsEmployee::where('user_id', $userId)
            ->where('company_id', $companyId)
            ->value('id');
    }

    /**
     * @param  array<string, mixed>  $gm  governmentMonthly preview (camelCase from frontend)
     */
    private function insertGovernmentMonthlyFromPreview(
        string $companyId,
        string $periodId,
        string $employeeUserId,
        string $payslipId,
        ?string $masterId,
        int $year,
        int $month,
        int $daysInMonth,
        int $payDays,
        array $gm,
        int $payLevel,
        float $daPercent,
        string $periodEnd,
        ?array $payrollConfig = null,
    ): ?string {
        if (! $masterId) {
            return null;
        }

        $ded = is_array($gm['deductions'] ?? null) ? $gm['deductions'] : [];
        $slab = is_array($gm['transportSlab'] ?? $gm['transport_slab'] ?? null)
            ? ($gm['transportSlab'] ?? $gm['transport_slab'])
            : [];
        $unpaidDays = max(0, $daysInMonth - $payDays);

        $num = static fn ($v): float => is_numeric($v) ? (float) $v : 0.0;

        $payrollConfig ??= $this->fieldService->getPayrollConfig($companyId);
        $nightCeiling = (float) (
            $payrollConfig['calculationSettings']['nightAllowanceBasicCeiling']
            ?? NightAllowanceRateService::DEFAULT_BASIC_CEILING
        );
        $this->nightAllowanceService->enforceCeilingOnGovernmentMonthly($gm, $nightCeiling);

        // CIRT-02: the draft payload carries has_quarter but not the quarter itself, so every quarter-holder was
        // saved with no quarter id/name/type. Take them from the Master's quarter (new runs only).
        $quarterId = $gm['quarterId'] ?? $gm['quarter_id'] ?? null;
        if (! $quarterId && (bool) ($gm['hasQuarter'] ?? $gm['has_quarter'] ?? false)) {
            // The Master's quarter_id is only a mirror (often unset); the assignment is authoritative.
            $quarterId = $this->quarterService->quarterMetaForDraft($companyId, $employeeUserId, $year, $month)['quarterId'] ?? null;
        }
        if ($quarterId && (empty($gm['quarterName'] ?? $gm['quarter_name'] ?? null) || empty($gm['quarterType'] ?? $gm['quarter_type'] ?? null))) {
            $quarter = \Illuminate\Support\Facades\DB::table('cirt_quarters')->where('id', $quarterId)->first(['quarter_name', 'quarter_type']);
            $gm['quarterId'] = $quarterId;
            $gm['quarterName'] = $quarter->quarter_name ?? null;
            $gm['quarterType'] = $quarter->quarter_type ?? null;
        }

        $record = HrmsGovernmentMonthlyPayroll::create([
            'company_id' => $companyId,
            'payroll_period_id' => $periodId,
            'payroll_master_id' => $masterId,
            'employee_user_id' => $employeeUserId,
            'payslip_id' => $payslipId,
            'month_year' => sprintf('%04d-%02d-01', $year, $month),
            'salary_date' => $periodEnd,
            'days_in_month' => $daysInMonth,
            'paid_days' => $payDays,
            'unpaid_days' => $unpaidDays,
            'pay_level' => $payLevel,
            'transport_slab_group' => $slab['transportSlabGroup'] ?? $slab['transport_slab_group'] ?? null,
            'transport_base' => $num($slab['transportBase'] ?? $slab['transport_base'] ?? 0),
            'transport_da_percent' => $daPercent,
            'basic_actual' => $num($gm['basicActual'] ?? $gm['basic_actual'] ?? 0),
            'basic_paid' => $num($gm['basicPaid'] ?? $gm['basic_paid'] ?? 0),
            'da_actual' => $num($gm['daActual'] ?? $gm['da_actual'] ?? 0),
            'da_paid' => $num($gm['daPaid'] ?? $gm['da_paid'] ?? 0),
            'transport_actual' => $num($gm['transportActual'] ?? $gm['transport_actual'] ?? 0),
            'transport_paid' => $num($gm['transportPaid'] ?? $gm['transport_paid'] ?? 0),
            'hra_actual' => $num($gm['hraActual'] ?? $gm['hra_actual'] ?? 0),
            'hra_paid' => $num($gm['hraPaid'] ?? $gm['hra_paid'] ?? 0),
            'medical_actual' => $num($gm['medicalActual'] ?? $gm['medical_actual'] ?? 0),
            'medical_paid' => $num($gm['medicalPaid'] ?? $gm['medical_paid'] ?? 0),
            'extra_work_allowance_actual' => $num($gm['extraWorkAllowanceActual'] ?? $gm['extra_work_allowance_actual'] ?? 0),
            'extra_work_allowance_paid' => $num($gm['extraWorkAllowancePaid'] ?? $gm['extra_work_allowance_paid'] ?? 0),
            'night_allowance_actual' => $num($gm['nightAllowanceActual'] ?? $gm['night_allowance_actual'] ?? 0),
            'night_allowance_paid' => $num($gm['nightAllowancePaid'] ?? $gm['night_allowance_paid'] ?? 0),
            'uniform_allowance_actual' => $num($gm['uniformAllowanceActual'] ?? $gm['uniform_allowance_actual'] ?? 0),
            'uniform_allowance_paid' => $num($gm['uniformAllowancePaid'] ?? $gm['uniform_allowance_paid'] ?? 0),
            'education_allowance_actual' => $num($gm['educationAllowanceActual'] ?? $gm['education_allowance_actual'] ?? 0),
            'education_allowance_paid' => $num($gm['educationAllowancePaid'] ?? $gm['education_allowance_paid'] ?? 0),
            'da_arrears_actual' => $num($gm['daArrearsActual'] ?? $gm['da_arrears_actual'] ?? 0),
            'da_arrears_paid' => $num($gm['daArrearsPaid'] ?? $gm['da_arrears_paid'] ?? 0),
            'transport_arrears_actual' => $num($gm['transportArrearsActual'] ?? $gm['transport_arrears_actual'] ?? 0),
            'transport_arrears_paid' => $num($gm['transportArrearsPaid'] ?? $gm['transport_arrears_paid'] ?? 0),
            'encashment_actual' => $num($gm['encashmentActual'] ?? $gm['encashment_actual'] ?? 0),
            'encashment_paid' => $num($gm['encashmentPaid'] ?? $gm['encashment_paid'] ?? 0),
            'encashment_da_actual' => $num($gm['encashmentDaActual'] ?? $gm['encashment_da_actual'] ?? 0),
            'encashment_da_paid' => $num($gm['encashmentDaPaid'] ?? $gm['encashment_da_paid'] ?? 0),
            'income_tax_amount' => $num($ded['incomeTax'] ?? $ded['income_tax'] ?? 0),
            'pt_amount' => $num($ded['pt'] ?? 0),
            'lic_amount' => $num($ded['lic'] ?? 0),
            'cpf_amount' => $num($ded['cpf'] ?? 0),
            'da_cpf_amount' => $num($ded['daCpf'] ?? $ded['da_cpf'] ?? 0),
            'vpf_amount' => $num($ded['vpf'] ?? 0),
            'pf_loan_amount' => $num($ded['pfLoan'] ?? $ded['pf_loan'] ?? 0),
            'post_office_amount' => $num($ded['postOffice'] ?? $ded['post_office'] ?? 0),
            'credit_society_amount' => $num($ded['creditSociety'] ?? $ded['credit_society'] ?? 0),
            'electricity_amount' => $num($ded['electricity'] ?? 0),
            'water_amount' => $num($ded['water'] ?? 0),
            'mess_amount' => $num($ded['mess'] ?? 0),
            'loan_recovery_amount' => $num($ded['loanRecovery'] ?? $ded['loan_recovery'] ?? $ded['horticulture'] ?? 0),
            'welfare_amount' => $num($ded['welfare'] ?? 0),
            'hpl_amount' => $num($ded['hpl'] ?? 0),
            'hpl_days' => max(0, (int) ($gm['hplDays'] ?? $gm['hpl_days'] ?? 0)),
            'eol_amount' => $num($ded['eol'] ?? 0),
            'eol_days' => max(0, (int) ($gm['eolDays'] ?? $gm['eol_days'] ?? 0)),
            'leave_remarks' => $this->normalizeLeaveRemarksSafe(
                $gm['leaveRemarks'] ?? $gm['leave_remarks'] ?? null,
            ),
            'eol_reference_month' => isset($gm['eolReferenceMonth']) ? (int) $gm['eolReferenceMonth'] : null,
            'eol_reference_year' => isset($gm['eolReferenceYear']) ? (int) $gm['eolReferenceYear'] : null,
            'hpl_reference_month' => isset($gm['hplReferenceMonth']) ? (int) $gm['hplReferenceMonth'] : null,
            'hpl_reference_year' => isset($gm['hplReferenceYear']) ? (int) $gm['hplReferenceYear'] : null,
            'eol_basis_amount' => $num($gm['eolBasisAmount'] ?? $gm['eol_basis_amount'] ?? 0),
            'hpl_basis_amount' => $num($gm['hplBasisAmount'] ?? $gm['hpl_basis_amount'] ?? 0),
            'electricity_units_consumed' => $num($gm['electricityUnitsConsumed'] ?? $gm['electricity_units_consumed'] ?? 0),
            'electricity_unit_rate' => $num($gm['electricityUnitRate'] ?? $gm['electricity_unit_rate'] ?? 0),
            'electricity_manual_override' => (bool) ($gm['electricityManualOverride'] ?? $gm['electricity_manual_override'] ?? false),
            'electricity_tariff_id' => $gm['electricityTariffId'] ?? $gm['electricity_tariff_id'] ?? null,
            'electricity_sthir_aakar' => $num($gm['electricitySthirAakar'] ?? $gm['electricity_sthir_aakar'] ?? 0),
            'electricity_consumption_charge' => $num($gm['electricityConsumptionCharge'] ?? $gm['electricity_consumption_charge'] ?? 0),
            'electricity_vahan_aakar' => $num($gm['electricityVahanAakar'] ?? $gm['electricity_vahan_aakar'] ?? 0),
            'electricity_fuel_charge' => $num($gm['electricityFuelCharge'] ?? $gm['electricity_fuel_charge'] ?? 0),
            'electricity_duty' => $num($gm['electricityDuty'] ?? $gm['electricity_duty'] ?? 0),
            'electricity_total' => $num($gm['electricityTotal'] ?? $gm['electricity_total'] ?? $ded['electricity'] ?? 0),
            'electricity_applicable' => (bool) ($gm['electricityApplicable'] ?? $gm['electricity_applicable'] ?? true),
            'electricity_mode' => (string) ($gm['electricityMode'] ?? $gm['electricity_mode'] ?? 'unit_based'),
            'night_hours' => $num($gm['nightHours'] ?? $gm['night_hours'] ?? 0),
            'night_allowance_rate' => $num($gm['nightAllowanceRate'] ?? $gm['night_allowance_rate'] ?? 0),
            'night_allowance_rate_basis' => ($gm['nightAllowanceRateBasis'] ?? $gm['night_allowance_rate_basis'] ?? null) === 'duty' ? 'duty' : 'hour',
            'night_allowance_amount' => $num($gm['nightAllowanceAmount'] ?? $gm['night_allowance_amount'] ?? $gm['nightAllowancePaid'] ?? $gm['night_allowance_paid'] ?? 0),
            'night_allowance_slab_no' => isset($gm['nightAllowanceSlabNo']) || isset($gm['night_allowance_slab_no'])
                ? (int) ($gm['nightAllowanceSlabNo'] ?? $gm['night_allowance_slab_no'] ?? 0) ?: null
                : null,
            'night_allowance_manual_override' => (bool) ($gm['nightAllowanceManualOverride'] ?? $gm['night_allowance_manual_override'] ?? false),
            'night_allowance_basic_ceiling' => $num($gm['nightAllowanceBasicCeiling'] ?? $gm['night_allowance_basic_ceiling'] ?? $nightCeiling),
            'night_allowance_eligible' => (bool) ($gm['nightAllowanceEligible'] ?? $gm['night_allowance_eligible'] ?? true),
            'quarter_rent_manual_override' => (bool) ($gm['quarterRentManualOverride'] ?? $gm['quarter_rent_manual_override'] ?? false),
            'cpf_calculation_mode' => $gm['cpfCalculationMode'] ?? $gm['cpf_calculation_mode'] ?? null,
            'cpf_fixed_amount' => isset($gm['cpfFixedAmount']) || isset($gm['cpf_fixed_amount'])
                ? $num($gm['cpfFixedAmount'] ?? $gm['cpf_fixed_amount'] ?? 0)
                : null,
            'veh_charge_amount' => $num($ded['vehCharge'] ?? $ded['veh_charge'] ?? 0),
            'other_deduction_amount' => $num($ded['other'] ?? 0),
            'total_earnings' => $num($gm['totalEarnings'] ?? $gm['total_earnings'] ?? 0),
            'total_deductions' => $num($gm['totalDeductions'] ?? $gm['total_deductions'] ?? 0),
            'net_salary' => $num($gm['netSalary'] ?? $gm['net_salary'] ?? 0),
            'gross_arrear' => \App\Support\PayrollTotals::arrearsTotal($gm),
            'cpf_arrear' => $num($gm['cpfArrear'] ?? $gm['cpf_arrear'] ?? ($gm['arrearDeductions']['cpfArrear'] ?? 0)),
            // Net Arrears is derived (Gross Arrears - CPF Arr), never a stored-as-typed value (CIRT-07).
            'net_arrear' => \App\Support\PayrollTotals::netArrear($gm),
            'arrear_batch_id' => $gm['arrearBatchId'] ?? $gm['arrear_batch_id'] ?? null,
            'custom_earnings' => $gm['customEarnings'] ?? $gm['custom_earnings'] ?? null,
            'custom_deductions' => $gm['customDeductions'] ?? $gm['custom_deductions'] ?? null,
            'quarter_rent_amount' => $num($ded['quarterRent'] ?? $ded['quarter_rent'] ?? 0),
            'has_quarter' => (bool) ($gm['hasQuarter'] ?? $gm['has_quarter'] ?? false),
            'quarter_id' => $gm['quarterId'] ?? $gm['quarter_id'] ?? null,
            'quarter_name' => $gm['quarterName'] ?? $gm['quarter_name'] ?? null,
            'quarter_type' => $gm['quarterType'] ?? $gm['quarter_type'] ?? null,
            // Division / designation as they are for this month (reports must not follow a later Settings rename).
            ...\App\Support\OrgNameSnapshot::forMaster((string) $masterId),
            ...$this->leaveLineColumns($gm),
        ]);

        return (string) $record->id;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, warnings: list<string>}
     */
    private function enrichPreviewWithArrears(
        array $rows,
        string $companyId,
        int $year,
        int $month,
        ?string $periodId,
        bool $alreadyRun,
    ): array {
        if ($alreadyRun) {
            return [
                'rows' => $this->mergeSavedArrearsIntoRows($rows, $periodId),
                'warnings' => [],
                'arrearPeriods' => [],
            ];
        }

        $result = $this->arrearService->previewArrearsForRun(
            $companyId,
            $year,
            $month,
        );

        $arrearPeriods = array_map(function (array $batch) {
            $from = $batch['arrear_from'] ?? null;
            $to = $batch['arrear_to'] ?? null;

            return [
                'revisionEventId' => $batch['revisionEventId'] ?? $batch['da_revision_event_id'] ?? null,
                'from' => $from instanceof \Carbon\Carbon ? $from->format('Y-m-d') : null,
                'to' => $to instanceof \Carbon\Carbon ? $to->format('Y-m-d') : null,
                'status' => $batch['status'] ?? 'preview',
                'monthCount' => ($from && $to)
                    ? $this->arrearService->countEligibleArrearMonths($from, $to)
                    : 0,
                'periodLabel' => ($from && $to)
                    ? $from->format('M Y').' to '.$to->format('M Y')
                    : null,
            ];
        }, $result['batches']);

        return [
            'rows' => $this->mergeArrearTotalsIntoRows($rows, $result['employeeTotals']),
            'warnings' => $result['warnings'],
            'arrearPeriods' => $arrearPeriods,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array<string, mixed>>  $employeeTotals
     * @return list<array<string, mixed>>
     */
    private function mergeArrearTotalsIntoRows(array $rows, array $employeeTotals): array
    {
        return array_map(function (array $row) use ($employeeTotals) {
            $uid = (string) ($row['employeeUserId'] ?? '');
            $totals = $employeeTotals[$uid] ?? null;
            if (! $totals || ($row['payrollMode'] ?? '') !== 'government') {
                return $row;
            }

            return array_merge($row, [
                'daArrear' => \App\Support\Money::roundMoney($totals['daArrear']),
                'transportArrear' => \App\Support\Money::roundMoney($totals['transportArrear']),
                'grossArrear' => \App\Support\Money::roundMoney($totals['grossArrear']),
                'cpfArrear' => \App\Support\Money::roundMoney($totals['cpfArrear']),
                'netArrear' => \App\Support\Money::roundMoney($totals['netArrear']),
                'arrearLines' => array_map(static fn (array $line): array => [
                    'id' => $line['id'] ?? null,
                    'arrearYear' => (int) ($line['arrear_year'] ?? 0),
                    'arrearMonth' => (int) ($line['arrear_month'] ?? 0),
                    'oldDaPercent' => (float) ($line['old_da_percent'] ?? 0),
                    'newDaPercent' => (float) ($line['new_da_percent'] ?? 0),
                    'grossArrear' => (float) ($line['gross_arrear'] ?? 0),
                    'revisionEventId' => $line['da_revision_event_id'] ?? null,
                ], is_array($totals['lines'] ?? null) ? $totals['lines'] : []),
                'arrearLineIds' => array_values(array_unique($totals['arrearLineIds'] ?? [])),
            ]);
        }, $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function mergeSavedArrearsIntoRows(array $rows, ?string $periodId): array
    {
        if (! $periodId) {
            return $rows;
        }

        $govByUser = HrmsGovernmentMonthlyPayroll::query()
            ->where('payroll_period_id', $periodId)
            ->get()
            ->keyBy('employee_user_id');

        return array_map(function (array $row) use ($govByUser) {
            $gov = $govByUser->get($row['employeeUserId'] ?? '');
            if (! $gov) {
                return $row;
            }

            return array_merge($row, [
                'daArrear' => (float) ($gov->da_arrears_paid ?? 0),
                'transportArrear' => (float) ($gov->transport_arrears_paid ?? 0),
                'grossArrear' => (float) ($gov->gross_arrear ?? 0),
                'cpfArrear' => (float) ($gov->cpf_arrear ?? 0),
                'netArrear' => (float) ($gov->net_arrear ?? 0),
            ]);
        }, $rows);
    }

    /**
     * Employees on the current payroll master list (same scope as Payroll Master screen).
     *
     * @return list<string>
     */
    private function collectPayrollEmployeeUserIds(string $companyId, bool $activeOnly = true, ?string $periodStart = null): array
    {
        $query = HrmsPayrollMaster::query()
            ->where('company_id', $companyId)
            ->whereNull('effective_to');

        if ($activeOnly) {
            // An employee deactivated (or retired / resigned / deceased) with a deactivation (leaving) date stays in the payroll of every month up to and
            // including that date's month; computePayDaysForPeriod() pays them only up to that day.
            $query->where(function ($q) use ($periodStart) {
                $q->where('status', 'active');
                if ($periodStart !== null) {
                    $q->orWhere(function ($leaving) use ($periodStart) {
                        // Any non-active status (inactive, retired, deceased, resigned) with a leaving date.
                        $leaving->where('status', '<>', 'active')->whereExists(function ($u) use ($periodStart) {
                            $u->select(DB::raw(1))->from('cirt_users')
                                ->whereColumn('cirt_users.id', DB::raw('COALESCE(cirt_payroll_master.employee_user_id, cirt_payroll_master.user_id)'))
                                ->whereNotNull('cirt_users.date_of_leaving')
                                ->whereDate('cirt_users.date_of_leaving', '>=', $periodStart);
                        });
                    });
                }
            });
        }

        return $query
            ->get()
            ->map(fn (HrmsPayrollMaster $m) => $m->employee_user_id ?? $m->user_id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Payroll master version that was effective on a calendar date (supports effective_from/to fallbacks).
     */
    private function resolveMasterForPayrollDate(string $companyId, string $employeeUserId, string $asOfDate): ?HrmsPayrollMaster
    {
        return $this->masterService->getPayrollMasterForDate($companyId, $employeeUserId, $asOfDate);
    }

    /** Current (open) payroll master row for an employee. */
    private function currentMasterForEmployee(string $companyId, string $employeeUserId): ?HrmsPayrollMaster
    {
        return HrmsPayrollMaster::query()
            ->where('company_id', $companyId)
            ->where(function ($q) use ($employeeUserId) {
                $q->where('employee_user_id', $employeeUserId)
                    ->orWhere('user_id', $employeeUserId);
            })
            ->whereNull('effective_to')
            ->orderByDesc('effective_start_date')
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * @return array{bank_name: ?string, bank_account_number: ?string, bank_ifsc: ?string}
     */
    private function bankDetailsForPayslip(?HrmsPayrollMaster $master, HrmsUser $empUser): array
    {
        return [
            'bank_name' => $this->firstNonEmptyString($master?->bank_name, $empUser->bank_name),
            'bank_account_number' => $this->firstNonEmptyString(
                $master?->bank_account_number,
                $empUser->bank_account_number,
            ),
            'bank_ifsc' => $this->firstNonEmptyString($master?->bank_ifsc, $empUser->bank_ifsc),
        ];
    }

    private function firstNonEmptyString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * First defined numeric attribute on a payroll master (explicit 0 wins).
     * Prefer primary columns (water) over legacy aliases (water_default).
     */
    private function masterNumeric(object $m, string ...$attrs): float
    {
        $rawAttrs = method_exists($m, 'getAttributes') ? $m->getAttributes() : [];
        foreach ($attrs as $attr) {
            if (is_array($rawAttrs) && array_key_exists($attr, $rawAttrs)) {
                $value = $rawAttrs[$attr];
            } elseif (isset($m->{$attr})) {
                $value = $m->{$attr};
            } else {
                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return 0.0;
    }

    private function masterHasNumeric(object $m, string ...$attrs): bool
    {
        $rawAttrs = method_exists($m, 'getAttributes') ? $m->getAttributes() : [];
        foreach ($attrs as $attr) {
            if (is_array($rawAttrs) && array_key_exists($attr, $rawAttrs)) {
                $value = $rawAttrs[$attr];
            } elseif (isset($m->{$attr})) {
                $value = $m->{$attr};
            } else {
                continue;
            }
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Paid days = calendar days from join date (in-period) through run date (inclusive).
     * Example: joined on 26th, run date 27th → 2 paid days.
     *
     * @return array{payDays: int, rawPayDays: int, unpaidLeaveDays: int, effectiveRunDay: int, exclude: bool}
     */
    private function computePayDaysForPeriod(
        ?string $dateOfJoining,
        ?string $dateOfLeaving,
        int $year,
        int $month,
        int $runDay,
        int $daysInMonth,
    ): array {
        $effectiveRunDay = min(max(1, $runDay), $daysInMonth);
        $startDay = 1;
        $endDay = $effectiveRunDay;

        if ($dateOfJoining) {
            $joinTs = strtotime($dateOfJoining);
            $joinY = (int) date('Y', $joinTs);
            $joinM = (int) date('n', $joinTs);
            $joinD = (int) date('j', $joinTs);
            if ($joinY > $year || ($joinY === $year && $joinM > $month)) {
                return [
                    'payDays' => 0,
                    'rawPayDays' => 0,
                    'unpaidLeaveDays' => $daysInMonth,
                    'effectiveRunDay' => $effectiveRunDay,
                    'exclude' => true,
                ];
            }
            if ($joinY === $year && $joinM === $month) {
                $startDay = max(1, $joinD);
            }
        }

        if ($dateOfLeaving) {
            $leaveTs = strtotime($dateOfLeaving);
            $leaveY = (int) date('Y', $leaveTs);
            $leaveM = (int) date('n', $leaveTs);
            $leaveD = (int) date('j', $leaveTs);
            if ($leaveY < $year || ($leaveY === $year && $leaveM < $month)) {
                return [
                    'payDays' => 0,
                    'rawPayDays' => 0,
                    'unpaidLeaveDays' => $daysInMonth,
                    'effectiveRunDay' => $effectiveRunDay,
                    'exclude' => true,
                ];
            }
            if ($leaveY === $year && $leaveM === $month) {
                $endDay = min($endDay, $leaveD);
            }
        }

        $payDays = $startDay > $endDay ? 0 : ($endDay - $startDay + 1);

        return [
            'payDays' => $payDays,
            'rawPayDays' => $payDays,
            'unpaidLeaveDays' => max(0, $daysInMonth - $payDays),
            'effectiveRunDay' => $effectiveRunDay,
            'exclude' => false,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<string, HrmsDivision>  $divisionsById
     * @param  \Illuminate\Support\Collection<string, HrmsDepartment>  $departmentsById
     * @param  \Illuminate\Support\Collection<string, HrmsDivision>  $divisionsByNameLower
     * @param  \Illuminate\Support\Collection<string, HrmsDepartment>  $departmentsByNameLower
     * @return array{divisionId: ?string, departmentId: ?string, division: ?string, department: ?string}
     */
    private function resolveEmployeeOrgFromSettings(
        ?HrmsUser $empUser,
        ?HrmsEmployee $empRecord,
        HrmsPayrollMaster $m,
        $divisionsById,
        $departmentsById,
        $divisionsByNameLower,
        $departmentsByNameLower,
    ): array {
        $divisionId = $empRecord?->division_id ?? $empUser?->division_id;
        $departmentId = $empRecord?->department_id ?? $empUser?->department_id;

        $divisionName = $empRecord?->relationLoaded('division') && $empRecord->division
            ? $empRecord->division->name
            : ($divisionId ? $divisionsById->get((string) $divisionId)?->name : null);
        $departmentName = $empRecord?->relationLoaded('department') && $empRecord->department
            ? $empRecord->department->name
            : ($departmentId ? $departmentsById->get((string) $departmentId)?->name : null);

        if (! $divisionId && $m->division) {
            $matched = $divisionsByNameLower->get(strtolower(trim((string) $m->division)));
            if ($matched) {
                $divisionId = (string) $matched->id;
                $divisionName = $matched->name;
            } elseif (! $divisionName) {
                $divisionName = trim((string) $m->division);
            }
        }

        if (! $departmentId && $m->department) {
            $matched = $departmentsByNameLower->get(strtolower(trim((string) $m->department)));
            if ($matched) {
                $departmentId = (string) $matched->id;
                $departmentName = $matched->name;
                if (! $divisionId && $matched->division_id) {
                    $divisionId = (string) $matched->division_id;
                    $divisionName = $divisionsById->get($divisionId)?->name ?? $divisionName;
                }
            } elseif (! $departmentName) {
                $departmentName = trim((string) $m->department);
            }
        }

        return [
            'divisionId' => $divisionId ? (string) $divisionId : null,
            'departmentId' => $departmentId ? (string) $departmentId : null,
            'division' => $divisionName ?: null,
            'department' => $departmentName ?: null,
        ];
    }

    /** Dev-only: list pending unpaid arrear lines for diagnostics. */
    public function debugUnpaidArrears(Request $request): JsonResponse
    {
        if (! config('app.debug')) {
            abort(404);
        }

        $companyId = $request->user()->company_id;
        $runYear = $request->query('year') !== null ? (int) $request->query('year') : null;
        $runMonth = $request->query('month') !== null ? (int) $request->query('month') : null;

        return response()->json([
            'companyId' => $companyId,
            'runYear' => $runYear,
            'runMonth' => $runMonth,
            'unpaid' => $this->arrearService->getUnpaidArrearsForPayroll($companyId, $runYear, $runMonth),
        ]);
    }

    public function referenceSalary(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'employee_user_id' => ['required', 'uuid'],
            'year' => ['required', 'integer', 'min:2000'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $companyId = (string) $user->company_id;
        $employeeUserId = $validated['employee_user_id'];
        $year = (int) $validated['year'];
        $month = (int) $validated['month'];
        $daysInMonth = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
        $monthYear = sprintf('%04d-%02d-01', $year, $month);

        $monthly = HrmsGovernmentMonthlyPayroll::query()
            ->where('company_id', $companyId)
            ->where('employee_user_id', $employeeUserId)
            ->where('month_year', $monthYear)
            ->first();

        // DA rate in force for the leave month AFTER revisions (cirt_da_revision_events). A month that was
        // paid before a revision (e.g. September 2026 paid at 60% before the 60% -> 63% revision effective
        // 01.07.2026) still carries the old rate in its stored payroll, so the stored da_actual is not used for the rate.
        $revisionDaPercent = $this->daPercentInForceForMonth($companyId, $year, $month);

        if ($monthly) {
            // Gross Basic of the leave month: the Payroll Master effective in that month. A saved month's
            // basic_actual is not used when the employee had leave in it (the old calculation stored the
            // reduced Basic there), so it is only the fallback when no master version covers the month.
            $asOfMonth = sprintf('%04d-%02d-%02d', $year, $month, min(28, $daysInMonth));
            $monthMaster = $this->resolveMasterForPayrollDate($companyId, $employeeUserId, $asOfMonth);
            $masterBasic = $monthMaster ? (float) ($monthMaster->gross_basic_pay ?? $monthMaster->gross_salary ?? 0) : 0.0;
            $basic = $masterBasic > 0 ? $masterBasic : (float) $monthly->basic_actual;
            $storedBasic = (float) $monthly->basic_actual;
            $storedPercent = $storedBasic > 0 ? round(((float) $monthly->da_actual / $storedBasic) * 100, 2) : null;
            $daPercent = $revisionDaPercent ?? $storedPercent ?? 0.0;

            return response()->json([
                'basic' => $basic,
                'grossBasic' => $basic,
                'da' => $revisionDaPercent !== null ? \App\Support\Money::percentOf($basic, $daPercent) : (float) $monthly->da_actual,
                'daPercent' => $daPercent,
                'daPercentSource' => $revisionDaPercent !== null ? 'da_revision' : 'monthly_payroll',
                'daPercentPaid' => $storedPercent,
                'basicSource' => $masterBasic > 0 ? 'payroll_master' : 'monthly_payroll',
                'hra' => (float) $monthly->hra_actual,
                'medical' => (float) $monthly->medical_actual,
                'daysInMonth' => (int) ($monthly->days_in_month ?? $daysInMonth),
                'source' => 'monthly_payroll',
            ]);
        }

        $asOf = sprintf('%04d-%02d-%02d', $year, $month, min(28, $daysInMonth));
        $master = $this->resolveMasterForPayrollDate($companyId, $employeeUserId, $asOf)
            ?? $this->currentMasterForEmployee($companyId, $employeeUserId);

        if (! $master) {
            return response()->json(['error' => 'No payroll master for employee'], 404);
        }

        $gb = (float) ($master->gross_basic_pay ?? $master->gross_salary ?? 0);
        $daPct = (float) ($master->da_percent ?? 0);
        $hraPct = (float) ($master->hra_percent ?? 0);
        $med = (float) ($master->medical ?? 0);
        $hasQuarter = (bool) ($master->has_quarter ?? false);
        $daPct = $revisionDaPercent ?? $daPct;
        $hra = $hasQuarter ? 0.0 : \App\Support\Money::percentOf($gb, $hraPct);
        $da = \App\Support\Money::percentOf($gb, $daPct);

        return response()->json([
            'basic' => $gb,
            'grossBasic' => $gb,
            'daPercent' => $daPct,
            'daPercentSource' => $revisionDaPercent !== null ? 'da_revision' : 'payroll_master',
            'da' => $da,
            'hra' => $hra,
            'medical' => $med,
            'daysInMonth' => $daysInMonth,
            'source' => 'payroll_master',
            'warning' => 'Reference payroll not found. Current payroll master values are being used.',
        ]);
    }

    /**
     * The DA percentage in force on the first day of the given month: the new rate of the latest revision
     * event effective on or before it (ties: the most recently created). Null when there is no revision event.
     */
    private function daPercentInForceForMonth(string $companyId, int $year, int $month): ?float
    {
        $event = \App\Models\HrmsDaRevisionEvent::query()
            ->where('company_id', $companyId)
            ->whereDate('effective_from', '<=', sprintf('%04d-%02d-01', $year, $month))
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->first();

        return $event ? (float) $event->new_da_percent : null;
    }

    /**
     * The leave lines a payroll row was calculated from and the resulting HPL / EOL adjustments (CIRT leave
     * calculation). Only written once migration 2026_11_05_100000 has added the columns, so finalising keeps working
     * on a database that has not been migrated yet.
     *
     * @param  array<string, mixed>  $gm
     * @return array<string, mixed>
     */
    private function leaveLineColumns(array $gm): array
    {
        $table = 'cirt_monthly_payroll';
        $out = [];
        if (\Illuminate\Support\Facades\Schema::hasColumn($table, 'leave_lines')) {
            $lines = $gm['leaveLines'] ?? $gm['leave_lines'] ?? null;
            $out['leave_lines'] = is_array($lines) ? json_encode(array_values($lines)) : null;
        }
        foreach (['hpl_adjustment' => 'hplAdjustment', 'eol_adjustment' => 'eolAdjustment'] as $column => $key) {
            if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                $value = $gm[$key] ?? $gm[$column] ?? null;
                $out[$column] = is_numeric($value) ? \App\Support\Money::roundMoney($value) : null;
            }
        }

        return $out;
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Enums\UserRole;
use App\Models\HrmsPayrollMaster;
use App\Models\HrmsUser;
use App\Services\PayrollCalculationService;
use App\Services\PayrollArrearService;
use App\Services\PayrollMasterService;
use App\Services\EmployeePayrollExportService;
use App\Services\RetirementBenefitService;
use App\Models\HrmsEmployee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Support\SpreadsheetImportSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollMasterController extends Controller
{
    public function __construct(
        private readonly PayrollMasterService $service,
        private readonly PayrollCalculationService $calculator,
        private readonly PayrollArrearService $arrearService,
        private readonly EmployeePayrollExportService $employeePayrollExport,
        private readonly RetirementBenefitService $retirementBenefits,
    ) {}

    private function assertPayrollMasterAdmin(HrmsUser $user): ?JsonResponse
    {
        $role = $user->role;
        $roleKey = $role instanceof UserRole ? $role->value : (is_string($role) ? $role : '');
        if (! in_array($roleKey, [UserRole::Admin->value], true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return null;
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->assertPayrollMasterAdmin($request->user())) {
            return $denied;
        }

        $user = $request->user();
        $companyId = $user->company_id;

        if (! $companyId && config('app.debug')) {
            Log::warning('payroll_master.index missing company_id', ['user_id' => $user->id]);
        }

        $useAll = $request->boolean('all');
        if ($useAll) {
            $rows = $this->service->listForCompany($companyId);
            $total = count($rows);
            $meta = \App\Support\ApiPagination::meta($total, 1, max(1, $total));

            return response()->json([
                'data' => $rows,
                'meta' => $meta,
                'masters' => $rows,
                'employees' => $rows,
            ]);
        }

        $paginated = $this->service->paginatedListForCompany($companyId, $request->query());

        if (config('app.debug')) {
            Log::debug('payroll_master.index', [
                'user_id' => $user->id,
                'company_id' => $companyId,
                'response_count' => count($paginated['data']),
                'meta' => $paginated['meta'],
            ]);
        }

        return response()->json([
            'data' => $paginated['data'],
            'meta' => $paginated['meta'],
            'masters' => $paginated['data'],
            'employees' => $paginated['data'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = $this->service->create(
            $request->all(),
            (string) $user->company_id,
            $user->id,
            $request->boolean('autosave') || $request->boolean('autoSave'),
            ! ($request->boolean('autosave') || $request->boolean('autoSave')),
        );

        return response()->json(['master' => $this->service->formatRow($master)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json(['master' => $this->service->formatRow($master)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if (config('app.debug')) {
            Log::debug('payroll_master.http_update', [
                'master_id' => $id,
                'payload_da' => $request->input('da_percent') ?? $request->input('daPercent'),
            ]);
        }
        $master = $this->service->update(
            $master,
            $request->all(),
            (string) $user->company_id,
            $request->boolean('autosave') || $request->boolean('autoSave'),
        );

        return response()->json(['master' => $this->service->formatRow($master)]);
    }

    public function history(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $history = $this->service->historyForMaster($master, $user->company_id);

        return response()->json(['history' => $history]);
    }

    public function arrearHistory(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $employeeUserId = (string) ($master->employee_user_id ?? $master->user_id ?? '');
        if ($employeeUserId === '') {
            return response()->json(['arrearHistory' => []]);
        }

        return response()->json([
            'arrearHistory' => $this->arrearService->arrearHistoryForEmployee($employeeUserId),
        ]);
    }

    public function recalculate(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $master = $this->service->recalculate($master);

        return response()->json(['master' => $this->service->formatRow($master)]);
    }

    public function recalculateAll(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $count = $this->service->recalculateAll($user->company_id);

        return response()->json(['recalculated' => $count]);
    }

    public function syncExisting(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $result = $this->service->syncExistingEmployees($user->company_id, $user->id);

        return response()->json($result);
    }

    private function validateImportFile(Request $request): ?JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,xlsx,xls', 'max:10240']]);
        $file = $request->file('file');
        if (! $file) {
            return response()->json(['error' => 'File is required'], 422);
        }

        $message = SpreadsheetImportSecurity::validateUploadedFile($file);
        if ($message !== null) {
            return response()->json(['error' => $message], 422);
        }

        return null;
    }

    public function import(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        if ($fileError = $this->validateImportFile($request)) {
            return $fileError;
        }

        $result = $this->service->importFile($request->file('file'), $user->company_id, $user->id);
        $blocked = str_contains((string) ($result['message'] ?? ''), 'Import blocked');

        return response()->json($result, $blocked || ($result['summary']['failed_rows'] ?? 0) > 0 ? 422 : 200);
    }

    public function resolveEmployeeCodeConflict(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $data = $request->validate([
            'current' => ['required', 'array'],
            // apiProxy converts camelCase → snake_case; accept both for safety.
            'current.employee_code' => ['required_without:current.employeeCode', 'nullable', 'string', 'max:64'],
            'current.employeeCode' => ['required_without:current.employee_code', 'nullable', 'string', 'max:64'],
            'current.master_id' => ['nullable', 'uuid'],
            'current.masterId' => ['nullable', 'uuid'],
            'current.user_id' => ['nullable', 'uuid'],
            'current.userId' => ['nullable', 'uuid'],
            'other' => ['required', 'array'],
            'other.employee_code' => ['required_without:other.employeeCode', 'nullable', 'string', 'max:64'],
            'other.employeeCode' => ['required_without:other.employee_code', 'nullable', 'string', 'max:64'],
            'other.master_id' => ['nullable', 'uuid'],
            'other.masterId' => ['nullable', 'uuid'],
            'other.user_id' => ['nullable', 'uuid'],
            'other.userId' => ['nullable', 'uuid'],
        ]);

        $current = $data['current'];
        $other = $data['other'];
        $currentCode = trim((string) ($current['employee_code'] ?? $current['employeeCode'] ?? ''));
        $otherCode = trim((string) ($other['employee_code'] ?? $other['employeeCode'] ?? ''));
        if ($currentCode === '' || $otherCode === '') {
            $errors = [];
            if ($currentCode === '') {
                $errors['current.employee_code'] = ['The current employee code is required.'];
            }
            if ($otherCode === '') {
                $errors['other.employee_code'] = ['The other employee code is required.'];
            }

            return response()->json([
                'error' => 'Both employee codes are required.',
                'message' => 'Both employee codes are required.',
                'errors' => $errors,
            ], 422);
        }

        try {
            $resolved = $this->service->resolveEmployeeCodeConflict(
                (string) $user->company_id,
                $current,
                $other,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'error' => $e->getMessage(),
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Employee codes updated.',
            'resolved' => $resolved,
        ]);
    }

    public function importPreview(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        if ($fileError = $this->validateImportFile($request)) {
            return $fileError;
        }

        $result = $this->service->previewImportFile($request->file('file'), $user->company_id);

        return response()->json($result);
    }

    public function importTemplate(Request $request): StreamedResponse
    {
        if ($denied = $this->assertPayrollMasterAdmin($request->user())) {
            abort(403);
        }
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';

        return $this->service->templateDownload($format, $request->user()->company_id);
    }

    public function exportEmployeePayroll(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $periodIds = $request->input('period_ids', $request->input('periodIds', []));
        if ($request->filled('months')) {
            $reports = app(\App\Services\PeriodReportService::class);
            $periodIds = $reports->periodIdsFor((string) $user->company_id, $reports->parseMonths($request->input('months')));
        }
        $employeeUserIds = $request->input('employee_user_ids', $request->input('employeeUserIds', []));
        if (! is_array($periodIds)) {
            $periodIds = array_filter(array_map('trim', explode(',', (string) $periodIds)));
        }
        if (! is_array($employeeUserIds)) {
            $employeeUserIds = array_filter(array_map('trim', explode(',', (string) $employeeUserIds)));
        }

        return $this->employeePayrollExport->export(
            (string) $user->company_id,
            array_values($periodIds),
            array_values(array_map('strval', $employeeUserIds)),
        );
    }

    public function export(Request $request): StreamedResponse
    {
        if ($denied = $this->assertPayrollMasterAdmin($request->user())) {
            abort(403);
        }
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $masterIds = $request->query('master_ids', $request->query('masterIds', []));
        if (! is_array($masterIds)) {
            $masterIds = array_filter(array_map('trim', explode(',', (string) $masterIds)));
        }

        return $this->service->exportSpreadsheet($request->user()->company_id, $format, array_values($masterIds));
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }

        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        // Without a deactivation date (e.g. discarding an unsaved new master) this stays the plain status change.
        $date = $request->input('deactivation_date', $request->input('deactivationDate'));
        if ($date === null || $date === '') {
            $master = $this->service->deactivate($master, (string) $request->input('status', 'inactive'));

            return response()->json(['master' => $this->service->formatRow($master)]);
        }

        $input = $this->retirementInput($request);
        try {
            $calc = $this->retirementBenefits->calculate($master, $input['date'], $input['earnedLeaveDays'], $input['overrides']);
        } catch (ValidationException $e) {
            return response()->json(['error' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }

        DB::transaction(function () use ($master, $calc, $input, $user) {
            $this->service->deactivate($master, $input['status']);
            // The leaving date drives Run Payroll: the employee is paid up to this day in that month and drops out after.
            $employeeUserId = $calc['employeeUserId'];
            if ($employeeUserId !== '') {
                HrmsUser::where('id', $employeeUserId)->update(['date_of_leaving' => $input['date']]);
                HrmsEmployee::where('user_id', $employeeUserId)->update(['date_of_leaving' => $input['date']]);
            }
            $this->retirementBenefits->record((string) $user->company_id, $calc, $input['reason'], (string) $user->id);
        });

        return response()->json([
            'master' => $this->service->formatRow($master->refresh()),
            'retirementBenefit' => $calc,
        ]);
    }

    /**
     * The Gratuity + Leave Encashment Excel of one deactivated employee (their latest recorded deactivation). It is
     * downloaded straight after the Deactivate dialog and does not need a Run Payroll month.
     */
    public function retirementBenefitDownload(Request $request, string $id)
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }
        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $row = $this->retirementBenefits->latestForMaster((string) $user->company_id, $master);
        if ($row === null) {
            return response()->json(['error' => 'No gratuity / leave encashment has been recorded for this employee.'], 404);
        }
        $date = substr((string) $row->deactivation_date, 0, 10);
        $code = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $row->employee_code) ?: 'Employee';
        $name = sprintf('Gratuity_Leave_Encashment_%s_%s.xlsx', $code, str_replace('-', '', $date));
        $book = $this->retirementBenefits->buildWorkbook([$row], (int) substr($date, 0, 4), (int) substr($date, 5, 2));
        $path = app(\App\Services\PostPayrollDownloadService::class)->save($book);

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** Gratuity and leave encashment for a deactivation date, without saving anything (the deactivate dialog). */
    public function retirementBenefitPreview(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertPayrollMasterAdmin($user)) {
            return $denied;
        }
        $master = HrmsPayrollMaster::findOrFail($id);
        if ($master->company_id !== $user->company_id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $input = $this->retirementInput($request);
        try {
            return response()->json(['retirementBenefit' => $this->retirementBenefits->calculate($master, $input['date'], $input['earnedLeaveDays'], $input['overrides'])]);
        } catch (ValidationException $e) {
            return response()->json(['error' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }
    }

    /** @return array{date: string, earnedLeaveDays: float, reason: string, status: string, overrides: array<string, mixed>} */
    private function retirementInput(Request $request): array
    {
        $d = $request->validate([
            'deactivation_date' => ['required_without:deactivationDate', 'nullable', 'date_format:Y-m-d'],
            'deactivationDate' => ['required_without:deactivation_date', 'nullable', 'date_format:Y-m-d'],
            'earned_leave_days' => ['nullable', 'numeric', 'min:0', 'max:'.RetirementBenefitService::MAX_EARNED_LEAVE_DAYS],
            'earnedLeaveDays' => ['nullable', 'numeric', 'min:0', 'max:'.RetirementBenefitService::MAX_EARNED_LEAVE_DAYS],
            'reason' => ['nullable', 'string', 'in:'.implode(',', RetirementBenefitService::REASONS)],
            // The Payroll Master status to set (the Edit form's Status choice); Deactivate button = inactive.
            'status' => ['nullable', 'string', 'in:inactive,retired,deceased,resigned'],
            // Values typed over the calculation (all optional).
            'service_years' => ['nullable', 'integer', 'min:0', 'max:80'],
            'service_months' => ['nullable', 'integer', 'min:0', 'max:11'],
            'service_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'gratuity_years' => ['nullable', 'integer', 'min:0', 'max:80'],
            'last_basic' => ['nullable', 'numeric', 'min:0'],
            'da_amount' => ['nullable', 'numeric', 'min:0'],
            'gratuity_amount' => ['nullable', 'numeric', 'min:0'],
            'leave_encashment_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        $status = (string) ($d['status'] ?? 'inactive');

        return [
            'date' => (string) ($d['deactivation_date'] ?? $d['deactivationDate']),
            'earnedLeaveDays' => (float) ($d['earned_leave_days'] ?? $d['earnedLeaveDays'] ?? 0),
            'reason' => (string) ($d['reason'] ?? RetirementBenefitService::reasonForStatus($status)),
            'status' => $status,
            'overrides' => array_intersect_key($d, RetirementBenefitService::EDITABLE),
        ];
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = $this->assertPayrollMasterAdmin($request->user())) {
            abort(403);
        }

        $companyId = (string) ($request->user()->company_id ?? '');
        $transportConfig = null;
        if ($companyId !== '') {
            $company = \App\Models\HrmsCompany::find($companyId);
            if ($company) {
                $transportConfig = PayrollCalculationService::normalizeTransportConfig([
                    'transport_allowance_level_9_plus' => $company->transport_allowance_level_9_plus,
                    'transport_allowance_level_3_8' => $company->transport_allowance_level_3_8,
                    'transport_allowance_level_1_2' => $company->transport_allowance_level_1_2,
                    'transport_allowance_level_1_2_enhanced' => $company->transport_allowance_level_1_2_enhanced,
                    'transport_allowance_basic_threshold' => $company->transport_allowance_basic_threshold,
                    'transport_allowance_high_min_level' => $company->transport_allowance_high_min_level,
                    'transport_allowance_mid_min_level' => $company->transport_allowance_mid_min_level,
                ]);
            }
        }

        $calc = $this->calculator->calculateMaster(
            $request->all(),
            null,
            null,
            null,
            null,
            null,
            $transportConfig,
        );

        return response()->json(['preview' => $calc]);
    }
}

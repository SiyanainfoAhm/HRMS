<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HrmsCompany;
use App\Services\DefaultCompanyService;
use App\Services\PayrollArrearService;
use App\Services\PayrollMasterService;
use App\Support\CompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CompanyController extends Controller
{
    public function __construct(
        private readonly PayrollMasterService $payrollMasterService,
        private readonly PayrollArrearService $payrollArrearService,
        private readonly DefaultCompanyService $defaultCompanyService,
    ) {}

    public function me(Request $request): JsonResponse
    {
        $this->defaultCompanyService->ensureUserOnDefaultCompany($request->user());
        $company = $this->defaultCompanyService->getDefaultCompany();

        return response()->json(['company' => $this->fixedOrganizationProfile($company)]);
    }

    /**
     * Legacy setup route — attaches admin to fixed CIRT company and optionally updates institute details.
     * Does not create a new organization record.
     */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $this->defaultCompanyService->getDefaultCompany();
        $this->defaultCompanyService->ensureUserOnDefaultCompany($user);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'industry' => ['nullable', 'string', 'max:255'],
            'address_line1' => ['nullable', 'string'],
            'address_line2' => ['nullable', 'string'],
            'city' => ['nullable', 'string'],
            'state' => ['nullable', 'string'],
            'country' => ['nullable', 'string'],
            'postal_code' => ['nullable', 'string'],
            'phone' => ['nullable', 'string'],
            'professional_tax_annual' => ['nullable', 'numeric'],
            'professional_tax_monthly' => ['nullable', 'numeric'],
            'default_da_percent' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'default_hra_percent' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'transport_allowance_level_9_plus' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_level_3_8' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_level_1_2' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_level_1_2_enhanced' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_basic_threshold' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance_high_min_level' => ['nullable', 'integer', 'min:2', 'max:99'],
            'transport_allowance_mid_min_level' => ['nullable', 'integer', 'min:1', 'max:98'],
        ]);

        unset($data['name'], $data['code']);
        if ($data !== []) {
            $this->assertTransportLevelBands($data, $company);
            $company->update($data);
        }

        return response()->json(['company' => $this->fixedOrganizationProfile($company->refresh())]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $companyId = CompanyContext::id($request);
        $company = HrmsCompany::findOrFail($companyId);

        $payload = CompanyContext::withoutUntrustedCompanyId($request->only([
            'name', 'code', 'industry',
            'address_line1', 'address_line2', 'city', 'state', 'country', 'postal_code',
            'phone', 'professional_tax_annual', 'professional_tax_monthly', 'default_da_percent', 'default_hra_percent',
            'transport_allowance_level_9_plus',
            'transport_allowance_level_3_8',
            'transport_allowance_level_1_2',
            'transport_allowance_level_1_2_enhanced',
            'transport_allowance_basic_threshold',
            'transport_allowance_high_min_level',
            'transport_allowance_mid_min_level',
        ]));
        unset($payload['name'], $payload['code']);

        // Recover mangled keys from naive camelCase→snake (e.g. Level38 → level38).
        $transportKeyAliases = [
            'transport_allowance_level_9_plus' => ['transport_allowance_level9_plus'],
            'transport_allowance_level_3_8' => ['transport_allowance_level38', 'transport_allowance_level_38'],
            'transport_allowance_level_1_2' => ['transport_allowance_level12', 'transport_allowance_level_12'],
            'transport_allowance_level_1_2_enhanced' => [
                'transport_allowance_level12_enhanced',
                'transport_allowance_level_12_enhanced',
            ],
        ];
        foreach ($transportKeyAliases as $canonical => $aliases) {
            if (array_key_exists($canonical, $payload) && $payload[$canonical] !== null && $payload[$canonical] !== '') {
                continue;
            }
            foreach ($aliases as $alias) {
                if ($request->exists($alias) && $request->input($alias) !== null && $request->input($alias) !== '') {
                    $payload[$canonical] = $request->input($alias);
                    break;
                }
            }
        }

        $request->validate([
            'default_da_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:200'],
            'default_hra_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:200'],
            'transport_allowance_level_9_plus' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_allowance_level_3_8' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_allowance_level_1_2' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_allowance_level_1_2_enhanced' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_allowance_basic_threshold' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'transport_allowance_high_min_level' => ['sometimes', 'nullable', 'integer', 'min:2', 'max:99'],
            'transport_allowance_mid_min_level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:98'],
            'payroll_revision_effective_from' => ['nullable', 'date'],
            'payroll_revision_effective_to' => ['nullable', 'date', 'after_or_equal:payroll_revision_effective_from'],
            'apply_da_hra_revision' => ['nullable', 'boolean'],
        ]);

        $this->assertTransportLevelBands($payload, $company);

        // DA for a past period only ("60% from 01-04-2026 to 30-06-2026"): the current DA and every month outside
        // the period stay as they are.
        $periodTo = $request->input('payroll_revision_effective_to');
        if ($periodTo !== null && $periodTo !== '' && array_key_exists('default_da_percent', $payload)) {
            return $this->applyPastPeriodDa($request, $company, $payload, (string) $periodTo);
        }

        $baselineDa = $this->payrollArrearService->getCurrentTargetDaPercent($companyId);
        $oldDa = (float) ($company->default_da_percent ?? $baselineDa ?? 53);
        $oldHra = (float) ($company->default_hra_percent ?? 30);
        $newDa = array_key_exists('default_da_percent', $payload)
            ? (float) ($payload['default_da_percent'] ?? $oldDa)
            : $oldDa;
        $newHra = array_key_exists('default_hra_percent', $payload)
            ? (float) ($payload['default_hra_percent'] ?? $oldHra)
            : $oldHra;

        $daChanged = abs($newDa - $oldDa) >= 0.001;
        $hraChanged = abs($newHra - $oldHra) >= 0.001;
        $payrollRevision = null;
        $daRevisionEvent = null;

        if ($payload !== []) {
            $company->update($payload);
        }

        if (($daChanged || $hraChanged) && $request->boolean('apply_da_hra_revision', true)) {
            $effectiveFrom = $request->input('payroll_revision_effective_from') ?? now()->toDateString();
            if (config('app.debug')) {
                Log::debug('company.settings_da_hra_revision', [
                    'company_id' => $companyId,
                    'old_da' => $oldDa,
                    'new_da' => $newDa,
                    'old_hra' => $oldHra,
                    'new_hra' => $newHra,
                    'effective_from' => $effectiveFrom,
                ]);
            }
            $revisionReason = sprintf(
                'Institute DA/HRA revision: DA %.2f%% → %.2f%%, HRA %.2f%% → %.2f%%',
                $oldDa,
                $newDa,
                $oldHra,
                $newHra,
            );
            $payrollRevision = $this->payrollMasterService->applyInstituteDaHraRevisionToPayrollMasters(
                $companyId,
                $newDa,
                $newHra,
                $effectiveFrom,
                $revisionReason,
                $user->id,
            );

            if ($daChanged && $newDa > $oldDa + 0.001) {
                $daRevisionEvent = $this->payrollArrearService->createRevisionEvent(
                    $companyId,
                    $oldDa,
                    $newDa,
                    $effectiveFrom,
                    sprintf('Institute DA revision: %.2f%% → %.2f%%', $oldDa, $newDa),
                    $user->id,
                );
            }
        }

        $arrearPreview = null;
        if ($daRevisionEvent) {
            $previewRunYear = (int) ($request->input('payroll_run_year') ?? $request->input('payrollRunYear') ?? 0);
            $previewRunMonth = (int) ($request->input('payroll_run_month') ?? $request->input('payrollRunMonth') ?? 0);
            $arrearPeriod = null;
            if ($previewRunYear >= 2000 && $previewRunMonth >= 1 && $previewRunMonth <= 12) {
                $arrearPeriod = $this->payrollArrearService->arrearPeriodForRevision(
                    $daRevisionEvent->effective_from->format('Y-m-d'),
                    $previewRunYear,
                    $previewRunMonth,
                );
            }
            $arrearPreview = [
                'revisionEventId' => $daRevisionEvent->id,
                'oldDaPercent' => $oldDa,
                'newDaPercent' => $newDa,
                'effectiveFrom' => $daRevisionEvent->effective_from->format('Y-m-d'),
                'pendingArrearPeriod' => $arrearPeriod ? [
                    'from' => $arrearPeriod['from']->format('Y-m-d'),
                    'to' => $arrearPeriod['to']->format('Y-m-d'),
                ] : null,
                'note' => $arrearPeriod === null && ($previewRunYear < 2000 || $previewRunMonth < 1)
                    ? 'Arrear months are calculated from the month you select on Run Payroll, not today\'s date.'
                    : null,
            ];
        }

        return response()->json([
            'company' => $this->fixedOrganizationProfile($company->refresh()),
            'payroll_revision' => $payrollRevision,
            'da_revision_event' => $daRevisionEvent,
            'arrear_preview' => $arrearPreview,
        ]);
    }

    /**
     * DA % for a past period. Only DA: HRA and the other settings in the same save are applied as usual, but the
     * institute default DA is NOT changed (it is the current rate). Refused when the period touches a month whose
     * payroll is already generated (those months keep what was paid; differences go through arrears).
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyPastPeriodDa(Request $request, HrmsCompany $company, array $payload, string $periodTo): JsonResponse
    {
        $companyId = (string) $company->id;
        $from = \Illuminate\Support\Carbon::parse((string) ($request->input('payroll_revision_effective_from') ?: now()->toDateString()))->toDateString();
        $to = \Illuminate\Support\Carbon::parse($periodTo)->toDateString();
        $da = (float) $payload['default_da_percent'];
        unset($payload['default_da_percent']);
        if (array_key_exists('default_hra_percent', $payload)
            && abs((float) $payload['default_hra_percent'] - (float) ($company->default_hra_percent ?? 30)) >= 0.001) {
            return response()->json(['error' => 'A past-period change applies to DA only. Save the HRA change separately (without an end date).'], 422);
        }

        $generated = \Illuminate\Support\Facades\DB::table('cirt_monthly_payroll')
            ->where('company_id', $companyId)
            ->whereDate('month_year', '>=', substr($from, 0, 7).'-01')
            ->whereDate('month_year', '<=', $to)
            ->selectRaw("to_char(month_year, 'Mon YYYY') as label, min(month_year) as m")
            ->groupBy('label')->orderBy('m')->pluck('label')->all();
        if ($generated !== []) {
            return response()->json([
                'error' => 'Payroll is already generated for '.implode(', ', $generated).'. A past DA period cannot include a generated month; end the period before it.',
            ], 422);
        }

        if ($payload !== []) {
            $company->update($payload);
        }
        $user = $request->user();
        $summary = $this->payrollMasterService->applyInstituteDaForPastPeriod(
            $companyId,
            $da,
            $from,
            $to,
            sprintf('Institute DA %.2f%% for %s to %s', $da, $from, $to),
            (string) $user->id,
        );

        return response()->json([
            'company' => $this->fixedOrganizationProfile($company->refresh()),
            'payroll_revision' => $summary + ['period' => ['from' => $from, 'to' => $to, 'daPercent' => $da]],
            'da_revision_event' => null,
            'arrear_preview' => null,
        ]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->role?->isManagerial()) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $request->validate(['logo' => ['required', 'image', 'max:2048']]);

        $path = $request->file('logo')->store('company-logos', 'public');
        $url = Storage::disk('public')->url($path);

        $company = HrmsCompany::findOrFail(CompanyContext::id($request));
        $company->update(['logo_url' => $url]);

        return response()->json(['logo_url' => $url]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixedOrganizationProfile(HrmsCompany $company): array
    {
        $profile = $company->toArray();
        $profile['name'] = (string) config('app.organization_name', 'CIRT');
        $profile['code'] = (string) config('app.default_company_code', 'CIRT');
        $profile['app_name'] = (string) config('app.name', 'CIRT Payroll');
        $profile['organization_name'] = $profile['name'];
        $profile['organization_name_editable'] = false;

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertTransportLevelBands(array $payload, HrmsCompany $company): void
    {
        $high = array_key_exists('transport_allowance_high_min_level', $payload)
            ? (int) ($payload['transport_allowance_high_min_level'] ?? $company->transport_allowance_high_min_level ?? 9)
            : (int) ($company->transport_allowance_high_min_level ?? 9);
        $mid = array_key_exists('transport_allowance_mid_min_level', $payload)
            ? (int) ($payload['transport_allowance_mid_min_level'] ?? $company->transport_allowance_mid_min_level ?? 3)
            : (int) ($company->transport_allowance_mid_min_level ?? 3);

        if ($mid < 1 || $high < 2) {
            abort(422, 'Transport Pay Level bands must be at least 1.');
        }
        if ($mid >= $high) {
            abort(422, 'Middle band minimum Pay Level must be lower than the high band minimum.');
        }
    }
}

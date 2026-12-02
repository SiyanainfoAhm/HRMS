<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\HrmsUser;
use App\Services\PayrollBankLetterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PayrollBankLetterController extends Controller
{
    public function __construct(
        private readonly PayrollBankLetterService $service,
        private readonly \App\Services\PayrollFinalisedSnapshotService $snapshots,
    ) {}

    public function store(Request $request): BinaryFileResponse|JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->assertAdmin($user)) {
            return $denied;
        }

        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'source' => ['nullable', 'string', 'max:64'],
            'employee_count' => ['nullable', 'integer', 'min:1'],
            'employeeCount' => ['nullable', 'integer', 'min:1'],
            'draft_id' => ['nullable', 'string', 'max:64'],
            'draftId' => ['nullable', 'string', 'max:64'],
            'draft_version' => ['nullable', 'integer', 'min:1'],
            'draftVersion' => ['nullable', 'integer', 'min:1'],
            'employees' => ['required', 'array', 'min:1'],
        ]);

        $expectedCount = $data['employee_count'] ?? $data['employeeCount'] ?? null;

        try {
            // A month generated with a finalise snapshot pays exactly the finalised net pay, whatever the browser sent.
            // Months without a snapshot (generated before it existed, or not generated) keep today's behaviour.
            $data['employees'] = $this->snapshots->applyFinalisedNetPay(
                (string) $user->company_id,
                (int) $data['year'],
                (int) $data['month'],
                $data['employees'],
            );
            $normalized = $this->service->normalizeEmployees(
                (string) $user->company_id,
                $data['employees'],
                isset($expectedCount) ? (int) $expectedCount : null,
            );

            return $this->service->generateDownloadResponse(
                (int) $data['month'],
                (int) $data['year'],
                $normalized['rows'],
                $normalized['total'],
            );
        } catch (InvalidArgumentException $e) {
            Log::warning('Bank letter refused', $this->logContext($user, $data, $e));

            return response()->json([
                'error' => $e->getMessage(),
                'message' => $e->getMessage(),
                'errors' => ['employees' => [$e->getMessage()]],
            ], 422);
        } catch (\Throwable $e) {
            // Template unreadable, Word library failure, storage/app/tmp not writable, ...: log the cause, tell the user.
            Log::error('Bank letter generation failed', $this->logContext($user, $data, $e) + [
                'exception' => get_class($e),
                'file' => $e->getFile().':'.$e->getLine(),
                'template' => $this->service->templatePath(),
            ]);

            return response()->json([
                'error' => 'Bank letter could not be generated: '.$e->getMessage(),
                'message' => 'Bank letter could not be generated: '.$e->getMessage(),
            ], 500);
        }
    }

    /** @param array<string, mixed> $data */
    private function logContext(HrmsUser $user, array $data, \Throwable $e): array
    {
        return [
            'user_id' => (string) $user->id,
            'company_id' => (string) $user->company_id,
            'year' => $data['year'] ?? null,
            'month' => $data['month'] ?? null,
            'source' => $data['source'] ?? null,
            'employees' => is_array($data['employees'] ?? null) ? count($data['employees']) : 0,
            'reason' => $e->getMessage(),
        ];
    }

    private function assertAdmin(HrmsUser $user): ?JsonResponse
    {
        $role = $user->role;
        $roleKey = $role instanceof UserRole ? $role->value : (is_string($role) ? $role : '');
        if (! in_array($roleKey, [UserRole::Admin->value], true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return null;
    }
}

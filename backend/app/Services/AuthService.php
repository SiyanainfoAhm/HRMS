<?php

namespace App\Services;

use App\Enums\AuthProvider;
use App\Models\HrmsUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function __construct(
        private readonly DefaultCompanyService $defaultCompanyService,
    ) {}

    public function login(string $email, string $password): array
    {
        $user = $this->findUserForLogin($email);
        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email / employee code or password.'],
            ]);
        }

        $provider = $user->auth_provider;
        if ($provider !== null && $provider !== AuthProvider::Password) {
            throw ValidationException::withMessages([
                'email' => ['This account uses Google sign-in. Please continue with Google.'],
            ]);
        }

        if (empty($user->password_hash) || ! Hash::check($password, $user->password_hash)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid email / employee code or password.'],
            ]);
        }

        $this->assertAccessNotEnded($user);

        $this->defaultCompanyService->ensureUserOnDefaultCompany($user);

        $token = $user->createToken(
            'hrms-web',
            ['sv:'.$user->auth_session_version]
        );

        return [
            'user' => $user->refresh(),
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
        ];
    }

    public function findUserForLogin(string $email): ?HrmsUser
    {
        $identifier = mb_strtolower(trim($email));
        if ($identifier === '') {
            return null;
        }
        $user = HrmsUser::query()->whereRaw('LOWER(email) = ?', [$identifier])->first();
        if (! $user && ! str_contains($identifier, '@')) {
            // Employee code login ("065", "EMP-001"): case and surrounding spaces do not matter. A code shared by
            // more than one account never signs in (it would be ambiguous which password is meant).
            $matches = HrmsUser::query()->whereRaw('LOWER(TRIM(employee_code)) = ?', [$identifier])->limit(2)->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
        }
        if (! $user && $identifier === 'admin@cirt') {
            // CIRT's short administrator login is an alias for the existing
            // organization admin account; it must never create another user.
            $user = HrmsUser::query()->whereRaw('LOWER(email) = ?', ['admin@cirtindia.com'])->first();
            if ($user && ! $user->hasManagerialRole()) $user = null;
        }

        return $user;
    }

    public function googleLogin(string $idToken, string $mode = 'login'): array
    {
        $payload = $this->verifyGoogleToken($idToken);
        if (! $payload) {
            throw ValidationException::withMessages([
                'idToken' => ['Invalid Google token.'],
            ]);
        }

        $email = mb_strtolower(trim($payload['email'] ?? ''));
        $name = trim($payload['name'] ?? '');
        $emailVerified = ($payload['email_verified'] ?? false) === true
            || ($payload['email_verified'] ?? '') === 'true';

        if (! $email) {
            throw ValidationException::withMessages([
                'idToken' => ['Google token missing email.'],
            ]);
        }
        if (! $emailVerified) {
            throw ValidationException::withMessages([
                'idToken' => ['Google email is not verified.'],
            ]);
        }

        $user = HrmsUser::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $user && $mode === 'login') {
            throw ValidationException::withMessages([
                'email' => ['No account found for this Google email.'],
            ]);
        }

        if (! $user) {
            $user = HrmsUser::create([
                'email' => $email,
                'password_hash' => null,
                'auth_provider' => AuthProvider::Google->value,
                'name' => $name ?: null,
                'role' => 'employee',
                'auth_session_version' => 0,
                'employment_status' => 'current',
            ]);
        }

        $this->assertAccessNotEnded($user);

        if ($user->employment_status?->value === 'past') {
            throw ValidationException::withMessages([
                'email' => ['This user is offboarded and cannot sign in.'],
            ]);
        }

        $this->defaultCompanyService->ensureUserOnDefaultCompany($user);

        $token = $user->createToken('hrms-web', ['sv:'.$user->auth_session_version]);

        return [
            'user' => $user->refresh(),
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
        ];
    }

    private function verifyGoogleToken(string $idToken): ?array
    {
        $clientId = config('services.google.client_id');
        if (! $clientId) {
            return null;
        }

        $response = @file_get_contents(
            'https://oauth2.googleapis.com/tokeninfo?id_token='.urlencode($idToken)
        );

        if ($response === false) {
            return null;
        }

        $data = json_decode($response, true);
        if (! is_array($data) || empty($data['email'])) {
            return null;
        }

        if (($data['aud'] ?? '') !== $clientId) {
            return null;
        }

        return $data;
    }

    /**
     * An employee with a leaving date (Payroll Master deactivation, or offboarding with a last working date) can use
     * the app up to and including that day, India time, and not from the next day. Reactivating clears the date.
     * Returns the message to show, or null while access is still open.
     */
    public function accessEndedMessage(HrmsUser $user): ?string
    {
        $leaving = $user->date_of_leaving;
        if ($leaving === null) {
            return null;
        }
        $lastDay = Carbon::parse($leaving)->toDateString();
        if ($lastDay >= Carbon::now('Asia/Kolkata')->toDateString()) {
            return null;
        }

        return 'Your access ended after your last working day ('.Carbon::parse($lastDay)->format('d-m-Y').'). Please contact the administrator.';
    }

    public function assertAccessNotEnded(HrmsUser $user): void
    {
        if ($message = $this->accessEndedMessage($user)) {
            throw ValidationException::withMessages(['email' => [$message]]);
        }
    }

    public function logout(HrmsUser $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    public function assertTokenSessionVersion(HrmsUser $user): void
    {
        $token = $user->currentAccessToken();
        if (! $token) {
            return;
        }

        $expected = 'sv:'.$user->auth_session_version;
        $abilities = $token->abilities ?? [];

        if (! in_array($expected, $abilities, true)) {
            $token->delete();
            throw ValidationException::withMessages([
                'token' => ['Session expired. Please sign in again.'],
            ]);
        }
    }
}

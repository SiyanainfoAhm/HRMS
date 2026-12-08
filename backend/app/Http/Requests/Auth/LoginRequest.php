<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void {
                $identifier = mb_strtolower(trim((string) $value));
                // Email, the admin@cirt alias, or an employee code (no "@": letters, digits, - _ . / and spaces).
                $isCode = ! str_contains($identifier, '@') && preg_match('~^[\p{L}\p{N}][\p{L}\p{N}\-_./ ]{0,63}$~u', $identifier) === 1;
                if ($identifier !== 'admin@cirt' && ! $isCode && filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
                    $fail('Enter a valid email or employee code.');
                }
            }],
            'password' => ['required', 'string', 'min:1', 'max:255'],
        ];
    }
}

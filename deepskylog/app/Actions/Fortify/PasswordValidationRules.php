<?php

namespace App\Actions\Fortify;

use App\Support\LegacyPassword;
use Closure;
use Laravel\Fortify\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return array<int, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    protected function passwordRules(): array
    {
        return ['required', 'string', new Password, 'confirmed', self::notMd5Rule()];
    }

    /**
     * A password of 32 hex digits looks like an MD5 hash of the old site, and
     * the login never checks one as a normal password (LegacyPassword).
     */
    protected static function notMd5Rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && LegacyPassword::isRefusedPassword($value)) {
                $fail(__('A password of 32 characters that are all digits and the letters a to f is not allowed. Choose another password.'));
            }
        };
    }
}

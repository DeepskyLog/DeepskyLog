<?php

namespace App\Actions\Socialstream;

use App\Actions\Fortify\PasswordValidationRules;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JoelButcher\Socialstream\Contracts\SetsUserPasswords;

class SetUserPassword implements SetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     */
    public function set(mixed $user, array $input): void
    {
        // Only for an account without a password (made with Google or
        // GitHub): one that has a password changes it with the current one,
        // so a stolen session cannot replace it.
        if (! empty($user->password)) {
            throw ValidationException::withMessages([
                'password' => __('Your account already has a password. Change it with your current password.'),
            ])->errorBag('setPassword');
        }

        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validateWithBag('setPassword');

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();
    }
}

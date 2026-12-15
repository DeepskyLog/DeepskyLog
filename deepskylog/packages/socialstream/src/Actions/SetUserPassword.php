<?php

namespace JoelButcher\Socialstream\Actions;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JoelButcher\Socialstream\Contracts\SetsUserPasswords;
use Laravel\Fortify\Rules\Password;

class SetUserPassword implements SetsUserPasswords
{
    /**
     * Validate and update the user's password.
     */
    public function set(mixed $user, array $input): void
    {
        // Only for an account without a password: one that has a password
        // changes it with the current one, so a stolen session cannot.
        if (! empty($user->password)) {
            throw ValidationException::withMessages([
                'password' => __('Your account already has a password. Change it with your current password.'),
            ])->errorBag('setPassword');
        }

        Validator::make($input, [
            'password' => ['required', 'string', new Password, 'confirmed'],
        ])->validateWithBag('setPassword');

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();
    }
}

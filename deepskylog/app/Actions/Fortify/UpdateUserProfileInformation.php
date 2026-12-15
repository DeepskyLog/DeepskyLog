<?php

namespace App\Actions\Fortify;

use App\Models\Country;
use App\Models\User;
use App\Support\LegacyPassword;
use App\Support\OAuthEmail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Monarobase\CountryList\CountryListFacade as Countries;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        // The country of residence is the ISO code of the select. An account
        // can still hold a country name of the old site (users:fill-country
        // converts them daily): its code, so the profile can still be saved.
        $country = trim((string) ($input['country'] ?? ''));
        $codes = Countries::getList('en');
        if ($country !== '' && ! array_key_exists(strtoupper($country), $codes)) {
            $country = Country::codeFor($country) ?? $country;
        }
        $input['country'] = $country === '' ? '' : (array_key_exists(strtoupper($country), $codes) ? strtoupper($country) : $country);

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id), OAuthEmail::notGeneratedRule($user->email)],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
            // A code of the country list; the charts of /statistics show it
            'country' => ['nullable', 'string', Rule::in(array_keys($codes))],
            'about' => ['nullable', 'string', 'max:1000'],
            'fstOffset' => ['numeric', 'min:-5.0', 'max:5.0'],
            // The ICQ/COBS observer code: three letters and up to two digits (KAR02).
            'icqname' => ['nullable', 'string', 'regex:/^\s*[A-Za-z]{3}\d{0,2}\s*$/'],
            // The AAVSO observer code: a few letters (and digits), for the export of variable star estimates.
            'aavso_code' => ['nullable', 'string', 'regex:/^\s*[A-Za-z0-9]{1,8}\s*$/'],
            // A new email address needs the password (of an account that has
            // one): with only a stolen session, nobody takes over the account
            // through the forgotten password mail.
            'current_password' => self::needsPassword($user, $input)
                ? ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($user) {
                    if (! LegacyPassword::verify((string) $value, $user->password)) {
                        $fail(__('The provided password does not match your current password.'));
                    }
                }]
                : ['nullable'],
        ], [
            'current_password.required' => __('Enter your password to change your email address.'),
        ])->validateWithBag('updateProfileInformation');

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        if ($input['copyrightSelection'] === 'Enter your own copyright text') {
            $copyright = $input['copyright'];
        } else {
            $copyright = $input['copyrightSelection'];
        }

        // The other fields are saved too when the email address changes
        $user->forceFill([
            'name' => $input['name'],
            'country' => $input['country'],
            'about' => Str::limit($input['about'], 1000),
            'fstOffset' => $input['fstOffset'],
            'copyright' => $copyright,
            'copyrightSelection' => $input['copyrightSelection'],
            'icqname' => strtoupper(trim((string) ($input['icqname'] ?? ''))) ?: null,
            'aavso_code' => strtoupper(trim((string) ($input['aavso_code'] ?? ''))) ?: null,
        ]);

        if ($input['email'] !== $user->email) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->save();
        }
    }

    /**
     * Whether the input changes the email address of an account that has a
     * password (one made with Google or GitHub may have none).
     *
     * @param  array<string, mixed>  $input
     */
    public static function needsPassword(User $user, array $input): bool
    {
        return isset($input['email']) && $input['email'] !== $user->email && ! empty($user->password);
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $user->forceFill([
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }
}

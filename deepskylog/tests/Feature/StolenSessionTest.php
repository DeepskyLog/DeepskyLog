<?php

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Actions\Socialstream\SetUserPassword;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

function profileInput(User $user, array $changes = []): array
{
    return array_merge([
        'name' => $user->name,
        'email' => $user->email,
        'country' => '',
        'about' => '',
        'fstOffset' => 0,
        'copyrightSelection' => 'Attribution CC BY',
        'copyright' => '',
    ], $changes);
}

it('changes the email address only with the password', function () {
    $user = User::factory()->create(['password' => Hash::make('secret-password-1')]);
    $action = app(UpdateUserProfileInformation::class);

    expect(fn () => $action->update($user, profileInput($user, ['email' => 'thief@example.com'])))->toThrow(ValidationException::class);
    expect(fn () => $action->update($user, profileInput($user, ['email' => 'thief@example.com', 'current_password' => 'wrong'])))->toThrow(ValidationException::class);
    expect($user->fresh()->email)->not->toBe('thief@example.com');

    // Other fields need no password
    $action->update($user, profileInput($user, ['name' => 'New Name']));
    expect($user->fresh()->name)->toBe('New Name');

    $action->update($user->fresh(), profileInput($user->fresh(), ['email' => 'mine@example.com', 'current_password' => 'secret-password-1']));
    expect($user->fresh()->email)->toBe('mine@example.com');
});

it('lets an account without a password change its email address', function () {
    $user = User::factory()->create();
    $user->forceFill(['password' => null])->save();

    app(UpdateUserProfileInformation::class)->update($user, profileInput($user, ['email' => 'new@example.com']));

    expect($user->fresh()->email)->toBe('new@example.com');
});

it('sets a password only on an account without one', function () {
    $user = User::factory()->create(['password' => Hash::make('secret-password-1')]);

    expect(fn () => app(SetUserPassword::class)->set($user, ['password' => 'Another-password-2', 'password_confirmation' => 'Another-password-2']))
        ->toThrow(ValidationException::class);
    expect(Hash::check('secret-password-1', $user->fresh()->password))->toBeTrue();

    $user->forceFill(['password' => null])->save();
    app(SetUserPassword::class)->set($user, ['password' => 'Another-password-2', 'password_confirmation' => 'Another-password-2']);
    expect(Hash::check('Another-password-2', $user->fresh()->password))->toBeTrue();
});

it('asks for the password on the profile form only when the email address changes', function () {
    $user = User::factory()->withPersonalTeam()->create(['copyrightSelection' => 'Attribution CC BY', 'copyright' => '']);
    $this->actingAs($user);

    \Livewire\Livewire::test(\Laravel\Jetstream\Http\Livewire\UpdateProfileInformationForm::class)
        ->assertDontSee('Enter your password to change your email address.')
        ->set('state.email', 'other@example.com')
        ->assertSee('Enter your password to change your email address.');
});

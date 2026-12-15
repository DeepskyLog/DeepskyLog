<?php

use App\Actions\Socialstream\CreateUserFromProvider;
use App\Support\TakenUsernames;
use Database\Seeders\GroupSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Two\User as SocialiteUser;

// Observations, sessions and messages belong to a username. A new account
// with the username of a deleted account (or of an old-site account deleted
// without its observations) would get them.

function takenObservationOf(string $username): void
{
    DB::table('observations')->insert([
        'observer_username' => $username, 'observed_on' => '2008-07-25',
        'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => 'M 31', 'target_name' => 'M 31',
        'has_drawing' => false, 'language' => 'en', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function takenRegistration(string $username): array
{
    return [
        'name' => 'New Observer', 'username' => $username, 'email' => 'new@example.com',
        'password' => 'password', 'password_confirmation' => 'password', 'terms' => true,
    ];
}

it('knows the usernames the data still uses', function () {
    takenObservationOf('vvs03065');
    DB::table('messages')->insert(['sender' => 'GoneObserver', 'receiver' => 'all', 'subject' => 's', 'message' => 'm', 'date' => now()]);
    DB::table('observation_sessions')->insert(['name' => 'Night', 'observerid' => 'SessionOwner', 'locationid' => 0, 'active' => 1, 'begindate' => now(), 'enddate' => now()]);

    expect(TakenUsernames::isTaken('vvs03065'))->toBeTrue()
        ->and(TakenUsernames::isTaken('VVS03065'))->toBeTrue()
        ->and(TakenUsernames::isTaken('GoneObserver'))->toBeTrue()
        ->and(TakenUsernames::isTaken('SessionOwner'))->toBeTrue()
        ->and(TakenUsernames::isTaken('Someone Else'))->toBeFalse();
});

it('refuses to register a username that still has observations or sent messages', function () {
    $this->seed(GroupSeeder::class);
    takenObservationOf('vvs03065');
    DB::table('messages')->insert(['sender' => 'GoneObserver', 'receiver' => 'wim', 'subject' => 's', 'message' => 'm', 'date' => now()]);

    $this->post('/register', takenRegistration('vvs03065'))->assertSessionHasErrors('username');
    $this->post('/register', takenRegistration('goneobserver'))->assertSessionHasErrors('username');
    $this->assertGuest();

    $this->post('/register', takenRegistration('FreeName'))->assertSessionHasNoErrors();
    $this->assertAuthenticated();
});

it('gives a social login another username than one the data still uses', function () {
    $this->getTeamFromString('Observers');
    takenObservationOf('JaneDoe');

    $user = app(CreateUserFromProvider::class)->create('github', (new SocialiteUser)->map([
        'id' => '9', 'nickname' => null, 'name' => 'Jane Doe', 'email' => 'jane@example.com', 'avatar' => null, 'avatar_original' => null,
    ])->setToken('t')->setRefreshToken('r')->setExpiresIn(3600));

    expect($user->username)->toBe('JaneDoe2');
});

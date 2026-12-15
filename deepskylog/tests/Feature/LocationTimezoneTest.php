<?php

use App\Models\User;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\CreateLocationCountingLookups;

// The location form sends the time zone as a hidden field: a value PHP does
// not know would break every page that uses the location's time zone.

it('looks an unknown time zone up again instead of storing it', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    CreateLocationCountingLookups::$lookups = 0;

    // The test double looks nothing up, so the time zone stays missing.
    Livewire::test(CreateLocationCountingLookups::class)
        ->set('name', 'Dark site')
        ->set('latitude', 50.5)
        ->set('longitude', 4.5)
        ->set('elevation', 100)
        ->set('country', 'Belgium')
        ->set('timezone', 'Mars/Olympus_Mons')
        ->call('save')
        ->assertHasErrors(['timezone' => 'required']);

    expect(CreateLocationCountingLookups::$lookups)->toBeGreaterThan(0)
        ->and(DB::table('locations')->where('name', 'Dark site')->exists())->toBeFalse();
});

it('stores a valid time zone and keeps that of an edited location', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CreateLocationCountingLookups::class)
        ->set('name', 'Dark site')
        ->set('latitude', 50.5)
        ->set('longitude', 4.5)
        ->set('elevation', 100)
        ->set('country', 'Belgium')
        ->set('timezone', 'Europe/Brussels')
        ->call('save')
        ->assertHasNoErrors();
    expect(DB::table('locations')->where('name', 'Dark site')->value('timezone'))->toBe('Europe/Brussels');

    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'latitude' => 22.6, 'longitude' => 88.4,
        'elevation' => 10, 'country' => 'India', 'timezone' => 'Asia/Kolkata',
    ]);
    Livewire::test(CreateLocationCountingLookups::class, ['location' => $location->fresh()])
        ->call('save')
        ->assertHasNoErrors();
    expect($location->fresh()->timezone)->toBe('Asia/Kolkata');
});

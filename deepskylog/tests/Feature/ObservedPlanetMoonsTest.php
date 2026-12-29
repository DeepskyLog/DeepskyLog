<?php

use App\Models\GreatRedSpotPosition;
use App\Models\Instrument;
use App\Models\Observation;
use App\Models\User;
use App\Services\Planets\ObservedPlanetMoons;
use Database\Factories\LocationFactory;

// The moons of Jupiter and Saturn at the moment of an observation, on its page.

function observationOfPlanet(string $key, ?string $time, string $table = 'planets', string $date = '1992-12-16'): Observation
{
    $user     = User::factory()->create();
    $location = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username,
        'latitude'                                        => 50.85, 'longitude' => 4.35, 'timezone' => 'Europe/Brussels']);

    return Observation::create([
        'observer_username' => $user->username, 'observer_user_id' => $user->id, 'location_id' => $location->id,
        'observed_on'       => $date, 'observed_time' => $time, 'target_type' => 'planet', 'target_table' => $table,
        'target_key'        => $key, 'target_name' => ucfirst($key), 'description' => 'Seen',
    ]);
}

it('draws the moons at the moment of the observation', function () {
    // Meeus example 44.b: 1992 December 16, 0h UT, Io 3.45 radii east, Europa 7.44 west
    $moons = ObservedPlanetMoons::for(observationOfPlanet('jupiter', '00:00:00'));

    expect($moons['planet'])->toBe('jupiter')
        ->and($moons['time'])->toBe('01:00')
        ->and($moons['orientation'])->toBe('north')
        ->and(array_keys($moons['views']))->toBe(['north', 'south', 'mirror'])
        ->and($moons['views']['north']['svg'])->toContain('Io', 'Europa', 'Ganymede', 'Callisto');

    preg_match('/cx="([\d.]+)"[^>]*><title>Europa/', $moons['views']['north']['svg'], $north);
    preg_match('/cx="([\d.]+)"[^>]*><title>Europa/', $moons['views']['south']['svg'], $south);
    expect((float) $north[1])->toBeGreaterThan(320.0)->and((float) $south[1])->toBeLessThan(320.0);
});

it('gives every drawing ids of its own', function () {
    $views = ObservedPlanetMoons::for(observationOfPlanet('saturn', '20:00:00'))['views'];
    preg_match_all('/clipPath id="([^"]+)"/', implode('', array_merge(...array_map('array_values', array_values($views)))), $ids);

    expect($ids[1])->toHaveCount(6)->and(array_unique($ids[1]))->toHaveCount(6);
});

it('takes the planet of a moon, and nothing without a time or for other objects', function () {
    expect(ObservedPlanetMoons::for(observationOfPlanet('io', '20:00:00', 'moons'))['planet'])->toBe('jupiter')
        ->and(ObservedPlanetMoons::for(observationOfPlanet('titan', '20:00:00', 'moons'))['planet'])->toBe('saturn')
        ->and(ObservedPlanetMoons::for(observationOfPlanet('jupiter', null)))->toBeNull()
        ->and(ObservedPlanetMoons::for(observationOfPlanet('mars', '20:00:00')))->toBeNull()
        ->and(ObservedPlanetMoons::for(observationOfPlanet('moon', '20:00:00', 'moons')))->toBeNull();
});

it('turns the view as the instrument does', function () {
    expect(ObservedPlanetMoons::orientation(null))->toBe('north')
        ->and(ObservedPlanetMoons::orientation(new Instrument(['flip_image' => 1, 'flop_image' => 1])))->toBe('south')
        ->and(ObservedPlanetMoons::orientation(new Instrument(['flip_image' => 0, 'flop_image' => 1])))->toBe('mirror');
});

it('draws the Great Red Spot only near a measurement of its longitude', function () {
    GreatRedSpotPosition::query()->delete();
    GreatRedSpotPosition::create(['longitude' => 91, 'measured_on' => '2026-06-01', 'drift' => 21]);

    expect(ObservedPlanetMoons::for(observationOfPlanet('jupiter', '20:00:00'))['grs_unknown'])->toBeTrue()
        ->and(ObservedPlanetMoons::for(observationOfPlanet('jupiter', '20:00:00', date: '2026-10-01'))['grs_unknown'])->toBeFalse();
});

it('shows the moons on the page of the observation', function () {
    $observation = observationOfPlanet('jupiter', '20:00:00');
    $observer    = User::where('username', $observation->observer_username)->first();

    $this->get('/observation/' . $observer->slug . '/1992-12-16/jupiter')
        ->assertOk()
        ->assertSee('The moons at the time of the observation')
        ->assertSee('Callisto');
});

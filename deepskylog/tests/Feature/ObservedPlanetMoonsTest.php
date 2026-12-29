<?php

use App\Models\GreatRedSpotPosition;
use App\Models\Instrument;
use App\Models\Observation;
use App\Models\User;
use App\Services\Planets\ObservedPlanetDisk;
use App\Services\Planets\ObservedPlanetMoons;
use App\Services\Planets\PlanetMoonEvents;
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

it('interpolates the longitude of the Great Red Spot in the past', function () {
    GreatRedSpotPosition::query()->delete();
    GreatRedSpotPosition::create(['longitude' => 91, 'measured_on' => '2026-06-01', 'drift' => 21]);
    $at = fn (string $date) => PlanetMoonEvents::grsLongitude(strtotime($date . ' UTC'));

    // Project Pluto's table: 34 in March 1992, -1 in June 1972, 439 (79) in December 2025
    expect($at('1992-03-01'))->toEqualWithDelta(34.0, 0.01)
        ->and($at('1972-06-08'))->toEqualWithDelta(359.0, 0.01)
        ->and($at('2012-04-16'))->toEqualWithDelta(178.0, 0.1)
        ->and($at('2025-12-01'))->toEqualWithDelta(79.0, 0.01)
        // then between the table and the measurement, and with its drift after it
        ->and($at('2026-03-02'))->toEqualWithDelta(85.0, 0.1)
        ->and($at('2027-06-01'))->toEqualWithDelta(112.0, 0.1);

    // The spot moved more than half a turn between some of the oldest dates: 3220 in 1832, 2816 in 1840
    $half = intdiv(strtotime('1832-09-22 UTC') + strtotime('1840-05-14 UTC'), 2);
    expect(PlanetMoonEvents::grsLongitude($half))->toEqualWithDelta(3018.0 - 8 * 360, 0.01);
});

it('draws the Great Red Spot or says it was on the far side', function () {
    foreach (['00:00:00', '05:00:00'] as $time) {
        $moons = ObservedPlanetMoons::for(observationOfPlanet('jupiter', $time));
        expect(str_contains($moons['views']['north']['close_up'], 'Great Red Spot'))->toBe(! $moons['grs_hidden']);
        $hidden[] = $moons['grs_hidden'];
    }
    expect(array_unique($hidden))->toHaveCount(2);
});

it('draws the disk of Venus and Mars with their phase', function () {
    // Venus was a thin crescent before its inferior conjunction of 25 March 2017
    $venus = ObservedPlanetDisk::for(observationOfPlanet('venus', '18:00:00', date: '2017-03-10'));
    expect($venus['disk']['illuminated'])->toBeLessThan(0.1)
        ->and($venus['disk']['diameter'])->toBeGreaterThan(50.0)
        ->and(array_keys($venus['views']))->toBe(['north', 'south', 'mirror']);

    $mars = ObservedPlanetDisk::for(observationOfPlanet('mars', '22:00:00', date: '2018-07-27'));
    expect($mars['disk']['diameter'])->toEqualWithDelta(24.3, 0.2)
        ->and($mars['facing'])->not->toBeEmpty()
        ->and($mars['views']['north'])->toContain('Central meridian');

    // Without a time the phase, but not the side of Mars
    $mars = ObservedPlanetDisk::for(observationOfPlanet('mars', null, date: '2018-07-27'));
    expect($mars['time'])->toBeNull()->and($mars['facing'])->toBe([])
        ->and($mars['views']['north'])->not->toContain('Central meridian')
        ->and(ObservedPlanetDisk::for(observationOfPlanet('jupiter', '22:00:00')))->toBeNull();
});

it('shows the disk on the page of the observation', function (string $planet, ?string $time, string $text) {
    $observation = observationOfPlanet($planet, $time, date: '2018-07-27');
    $observer    = User::where('username', $observation->observer_username)->first();

    $this->get('/observation/' . $observer->slug . '/2018-07-27/' . $planet)
        ->assertOk()->assertSee('The planet at the time of the observation')->assertSee($text);
})->with([['mars', '22:00:00', 'Turned towards us'], ['mars', null, 'Without a time'], ['venus', '20:00:00', 'evening sky']]);

it('shows the moons on the page of the observation', function () {
    $observation = observationOfPlanet('jupiter', '20:00:00');
    $observer    = User::where('username', $observation->observer_username)->first();

    $this->get('/observation/' . $observer->slug . '/1992-12-16/jupiter')
        ->assertOk()
        ->assertSee('The moons at the time of the observation')
        ->assertSee('Callisto');
});

<?php

use App\Livewire\ObservationConditions;
use App\Models\Location;
use App\Models\Observation;
use App\Models\User;
use Database\Factories\LocationFactory;
use Livewire\Livewire;

// A location or observation can have an SQM slightly above 22, which
// Magnitude of the astronomy library refuses to convert.

it('shows a location with an SQM above 22', function () {
    $user = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'name' => 'Desert', 'latitude' => -23.2, 'longitude' => 16.4,
        'timezone' => 'Africa/Windhoek', 'skyBackground' => 22.22, 'limitingMagnitude' => -999,
    ]);
    $natural = new Location(['skyBackground' => 22.0, 'limitingMagnitude' => -999]);

    expect((float) $location->getSqm())->toBe(22.22)
        ->and($location->getNelm())->toBe($natural->getNelm())
        ->and($location->getBortle())->toBe(1);

    $this->actingAs($user)->get(route('location.show', [$user->slug, $location->slug]))
        ->assertOk()
        ->assertSee('22.22');
});

it('gives an observation with an SQM above 22 a limiting magnitude and Bortle class', function () {
    $dark = new Observation(['sqm' => 22.8]);
    $natural = new Observation(['sqm' => 22.0]);

    expect($dark->SQM)->toBe(22.8)
        ->and($dark->limmag)->toBe($natural->limmag)->not->toBeNull()
        ->and($dark->bortle)->toBe(1);
});

it('converts an SQM above 22 on the observation form', function () {
    Livewire::test(ObservationConditions::class, ['initialSqm' => 22.2])->assertSet('bortle', 1);
    Livewire::test(ObservationConditions::class)
        ->set('sqm', 22.2)
        ->assertSet('sqm', 22.2)
        ->assertSet('nelm', 6.6)
        ->assertSet('bortle', 1);
});

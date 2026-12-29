<?php

use App\Models\Location;
use App\Models\User;
use Database\Factories\LocationFactory;

// A location of the old site can have an SQM slightly above 22, which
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

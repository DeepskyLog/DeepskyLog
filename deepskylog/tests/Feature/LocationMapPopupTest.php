<?php

use App\Models\User;
use Database\Factories\LocationFactory;

// The popup of the map on a location page is HTML (Leaflet's bindPopup with a
// string): the name, the observer's own text, has to be escaped in the script.

it('escapes the name of the location in the map popup', function () {
    $owner = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $owner->id, 'observer' => $owner->username, 'hidden' => false,
        'name' => 'Dark <img src=x onerror=alert(1)> site',
    ]);

    $this->get('/location/'.$owner->slug.'/'.$location->slug)
        ->assertOk()
        ->assertSee('escapeHtml(loc.name)', false)
        ->assertDontSee('${loc.name}', false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false);
});

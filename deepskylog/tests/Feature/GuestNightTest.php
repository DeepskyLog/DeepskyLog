<?php

use App\Models\User;
use Database\Factories\LocationFactory;

// The night pages show guests only tonight (App\Support\GuestNight): a
// guest's ?night= and ?location= are redirected away, and the pages offer
// guests no other nights; logged-in observers keep choosing any night.

/** A night other than tonight. */
const GUEST_NIGHT_OTHER = '2027-02-19';

/** An observer with a standard location; guests see the night at it too, the first active location. */
function guestNightObserver(): User
{
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Leuven',
        'latitude'                                        => 50.85, 'longitude' => 4.35, 'timezone' => 'Europe/Brussels', 'active' => true]);
    $user->forceFill(['stdlocation' => $location->id])->save();

    return $user->fresh();
}

dataset('night pages', [
    'moon'           => ['/moon', 'moon.show'],
    'jupiter-saturn' => ['/jupiter-saturn', 'planet-moons.show'],
    'mars-venus'     => ['/mars-venus', 'mars-venus.show'],
]);

it('sends a guest asking for another night to tonight', function (string $path, string $route) {
    guestNightObserver();

    $this->get($path . '?night=2029-03-25&time=21%3A00&view=mirror&location=1')
        ->assertRedirect(route($route, ['time' => '21:00', 'view' => 'mirror']));
})->with('night pages');

it('shows a guest tonight without links to other nights', function (string $path) {
    guestNightObserver();

    $response = $this->get($path . '?view=mirror')->assertOk()
        ->assertSee('Log in to choose another night')
        ->assertDontSee('name="night"', false);

    expect($response->getContent())->not->toMatch('/href="[^"]*[?&]night=/');
})->with('night pages');

it('keeps the feature and time of tonight for a guest on the Mars page', function () {
    guestNightObserver();

    $this->get('/mars-venus?feature=syrtis-major&time=22%3A00')->assertOk()
        ->assertSee('crosses the central meridian');
});

it('lets an observer choose another night', function (string $path) {
    $this->actingAs(guestNightObserver());

    $this->get($path . '?night=' . GUEST_NIGHT_OTHER)->assertOk()
        ->assertSee('name="night"', false)
        ->assertSee('value="' . GUEST_NIGHT_OTHER . '"', false)
        ->assertDontSee('Log in to choose another night');
})->with('night pages');

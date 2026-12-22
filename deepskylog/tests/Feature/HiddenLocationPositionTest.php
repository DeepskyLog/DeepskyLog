<?php

use App\Livewire\ObservationSearchTable;
use App\Models\Location;
use App\Models\Observation;
use App\Models\ObservationSession;
use App\Models\User;
use Database\Factories\LocationFactory;
use Livewire\Livewire;

// "Details visible for other users" off: only the owner and administrators
// see where the location is, on every page and in every export.

function hiddenLocationNight(bool $hidden): array
{
    $owner = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $owner->id, 'observer' => $owner->username, 'hidden' => $hidden,
        'name' => 'Home', 'latitude' => 50.123457, 'longitude' => 4.765432,
    ]);
    ObservationSession::forceCreate([
        'name' => 'Night', 'slug' => 'night', 'observerid' => $owner->username, 'locationid' => $location->id,
        'begindate' => '2026-01-01 00:00:00', 'enddate' => '2026-01-01 23:59:59', 'active' => 1,
        'weather' => '', 'equipment' => '', 'comments' => '', 'language' => 'en',
    ]);
    Observation::forceCreate([
        'observer_username' => $owner->username, 'observer_user_id' => $owner->id, 'location_id' => $location->id,
        'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => 'M 31', 'target_name' => 'M 31',
        'observed_on' => '2026-01-01', 'description' => 'x', 'language' => 'en',
    ]);

    return [$owner, $location];
}

function hiddenLocationPages(User $owner, Location $location): array
{
    return [
        "/location/{$owner->slug}/{$location->slug}",
        "/session/{$owner->slug}/night",
        "/session/{$owner->slug}/night/export.oal.xml",
        '/observations/search/export.oal.xml?q=M+31',
    ];
}

function hiddenLocationFound(): int
{
    return Livewire::test(ObservationSearchTable::class)
        ->set('latitudeMin', '50.1234')->set('latitudeMax', '50.1235')
        ->instance()->datasource()->count();
}

it('hides the position of a hidden location from guests and other observers', function (bool $loggedIn) {
    [$owner, $location] = hiddenLocationNight(true);
    if ($loggedIn) {
        $this->actingAs(User::factory()->create());
    }

    foreach (hiddenLocationPages($owner, $location) as $url) {
        $this->get($url)->assertOk()->assertDontSee('50.123457')->assertDontSee('4.765432');
    }
    expect(hiddenLocationFound())->toBe(0);
})->with(['guest' => false, 'observer' => true]);

it('shows the position of a hidden location to its owner', function () {
    [$owner, $location] = hiddenLocationNight(true);
    $this->actingAs($owner);

    foreach (hiddenLocationPages($owner, $location) as $url) {
        $this->get($url)->assertOk()->assertSee('50.123457');
    }
    expect(hiddenLocationFound())->toBe(1);
});

it('shows the position of a location that is not hidden to guests', function () {
    [$owner, $location] = hiddenLocationNight(false);

    foreach (hiddenLocationPages($owner, $location) as $url) {
        $this->get($url)->assertOk()->assertSee('50.123457');
    }
    expect(hiddenLocationFound())->toBe(1);
});

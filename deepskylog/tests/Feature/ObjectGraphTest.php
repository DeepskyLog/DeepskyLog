<?php

use App\Models\Location;
use App\Models\User;
use App\Services\ObjectGraphs;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

function objectGraphLocation(array $values = []): Location
{
    $id = DB::table('locations')->insertGetId($values + [
        'name' => 'Home', 'longitude' => 4.35, 'latitude' => 50.85, 'timezone' => 'Europe/Brussels',
        'limitingMagnitude' => -999, 'skyBackground' => -999, 'elevation' => 0, 'country' => 'Belgium',
        'active' => true, 'user_id' => User::factory()->create()->id, 'observer' => '', 'observations' => 0,
        'slug' => 'home', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return Location::findOrFail($id);
}

function objectGraphUrl(string $img): string
{
    preg_match('/src="([^"]+)"/', $img, $match);

    return html_entity_decode($match[1]);
}

it('draws the night and year graphs as images the browser keeps', function (string $graph) {
    $location = objectGraphLocation();

    $response = $this->get(objectGraphUrl(ObjectGraphs::img($graph, 250.42, 36.46, Carbon::parse('2026-06-10 12:00'), $location)))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    expect(substr($response->getContent(), 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=604800')->toContain('private')
        ->not->toContain('no-store');
})->with([ObjectGraphs::NIGHT, ObjectGraphs::YEAR]);

it('names the date at the location, and one date per year for the year graph', function () {
    $location = objectGraphLocation(['timezone' => 'America/Los_Angeles']);
    // Still 9 June in Los Angeles
    $date = Carbon::parse('2026-06-10 03:00', 'UTC');

    expect(objectGraphUrl(ObjectGraphs::img(ObjectGraphs::NIGHT, 10, 41, $date, $location)))->toContain('date=2026-06-09')
        ->and(objectGraphUrl(ObjectGraphs::img(ObjectGraphs::YEAR, 10, 41, $date, $location)))->toContain('date=2026-01-01')
        ->and($date->toDateTimeString())->toBe('2026-06-10 03:00:00');
});

it('refuses invalid coordinates, dates and graphs', function () {
    objectGraphLocation();

    $this->getJson('/object-graphs/night.png?ra=400&dec=10&date=2026-06-10')->assertUnprocessable();
    $this->getJson('/object-graphs/night.png?ra=10&dec=10&date=tomorrow')->assertUnprocessable();
    $this->get('/object-graphs/other.png?ra=10&dec=10&date=2026-06-10')->assertNotFound();
});

it('draws the graph for the location of the viewer, not the one in the address', function () {
    $other = objectGraphLocation(['latitude' => -35.0, 'slug' => 'south']);
    $user = User::factory()->create();
    $own = objectGraphLocation(['user_id' => $user->id, 'slug' => 'own']);
    $user->forceFill(['stdlocation' => $own->id])->save();
    $date = Carbon::parse('2026-06-10 12:00');

    $ofOther = $this->actingAs($user)->get(objectGraphUrl(ObjectGraphs::img(ObjectGraphs::YEAR, 250.42, 36.46, $date, $other)))->getContent();
    $ofOwn = $this->actingAs($user)->get(objectGraphUrl(ObjectGraphs::img(ObjectGraphs::YEAR, 250.42, 36.46, $date, $own)))->getContent();

    expect($ofOther)->toBe($ofOwn)
        ->and($ofOwn)->toBe(ObjectGraphs::png(ObjectGraphs::YEAR, 250.42, 36.46, '2026-01-01', $own));
});

it('puts the graphs on the object page of an observer as images, not as drawings', function () {
    $user = User::factory()->create();
    $location = objectGraphLocation(['user_id' => $user->id]);
    $user->forceFill(['stdlocation' => $location->id])->save();

    \Livewire\Livewire::actingAs($user)->test(\App\Http\Livewire\ObjectEphemerides::class, ['objectId' => 'X'])
        ->call('recalculate', ['objectId' => 'X', 'ephemerides' => ['raDeg' => 10.68, 'decDeg' => 41.27], 'date' => '2026-10-01'])
        ->assertSeeHtml('/object-graphs/night.png?ra=10.68&amp;dec=41.27&amp;date=2026-10-01')
        ->assertSeeHtml('/object-graphs/year.png?ra=10.68&amp;dec=41.27&amp;date=2026-01-01')
        ->assertDontSeeHtml('data:image');
});

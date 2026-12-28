<?php

use App\Http\Livewire\QuickSearch;
use App\Livewire\ObservationSearchTable;
use App\Mcp\Servers\DeepskyLogServer;
use App\Mcp\Tools\CreateObservation;
use App\Mcp\Tools\ListMyObservations;
use App\Mcp\Tools\SearchObjects;
use App\Models\Observation;
use App\Models\User;
use App\Services\Atmosphere\AtmosphericPhenomena;
use App\Services\Import\CsvObservationImporter;
use App\Services\Import\OalObservationImporter;
use App\Services\ObserverBlog;
use Carbon\Carbon;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Halos, rainbows, aurora, ... as the target of an observation: the pages, the
// form, the searches, the files and the MCP server.

function phenomenonObserver(): User
{
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Leuven', 'latitude' => 50.85, 'longitude' => 4.35, 'timezone' => 'Europe/Brussels', 'active' => true]);
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);
    $user->forceFill(['stdlocation' => $location->id, 'stdtelescope' => $instrument->id])->save();

    return $user->fresh();
}

function phenomenonPost(User $user, string $slug, array $extra = []): array
{
    return array_merge([
        'target_table' => AtmosphericPhenomena::TABLE, 'target_slug' => $slug, 'observed_on' => '2026-05-10', 'observed_time' => '15:00',
        'location_id' => $user->stdlocation, 'description' => '<p>Bright and coloured.</p>',
    ], $extra);
}

function phenomenonObservation(User $user, string $slug, array $extra = []): Observation
{
    return Observation::create(array_merge([
        'observer_username' => $user->username, 'observer_user_id' => $user->id, 'observed_on' => '2026-05-10', 'observed_time' => '13:00:00',
        'target_type' => 'atmospheric', 'target_table' => AtmosphericPhenomena::TABLE, 'target_key' => $slug, 'target_name' => AtmosphericPhenomena::name($slug),
        'location_id' => $user->stdlocation, 'language' => 'en', 'has_drawing' => false, 'description' => 'What I saw.',
    ], $extra));
}

it('stores the phenomena and their names, also after a reindex', function () {
    $count = count(AtmosphericPhenomena::slugs());
    $names = DB::table('search_index')->where('source_table', AtmosphericPhenomena::TABLE)->count();
    expect(DB::table('atmospheric_phenomena')->count())->toBe($count)->and($names)->toBeGreaterThan($count);

    AtmosphericPhenomena::sync();
    Artisan::call('search:reindex');
    expect(DB::table('atmospheric_phenomena')->count())->toBe($count)
        ->and(DB::table('search_index')->where('source_table', AtmosphericPhenomena::TABLE)->count())->toBe($names);
});

it('lists the phenomena and has a page for each', function () {
    $user = phenomenonObserver();
    phenomenonObservation($user, 'sun-dog', ['description' => 'Two mock suns.', 'has_drawing' => true, 'drawing_filename' => 'observations/sundog.jpg']);

    $this->get(route('atmospheric-phenomena.index'))->assertOk()
        ->assertSee('Parry arc')->assertSee('Rainbow')->assertSee(route('object.show', 'sun-dog'), false)
        ->assertDontSee('You have observed this');
    $this->actingAs($user)->get(route('atmospheric-phenomena.index'))->assertOk()->assertSee('You have observed this');

    $this->get(route('object.show', 'sun-dog'))->assertOk()->assertSee('Two mock suns.')->assertSee('observations/sundog.jpg', false)
        ->assertSee(route('observation.create', ['slug' => 'sun-dog']), false);
    foreach (AtmosphericPhenomena::slugs() as $slug) {
        $this->get(route('object.show', $slug))->assertOk()->assertSee(AtmosphericPhenomena::name($slug));
    }
});

it('stores an observation without an instrument, and the phenomena seen with it', function () {
    $user = phenomenonObserver();
    $this->actingAs($user)->get(route('observation.create', ['slug' => 'sun-dog']))->assertOk()
        ->assertSee('Also seen at the same time')->assertSee('You can leave the instrument empty');

    $this->post(route('observation.store'), phenomenonPost($user, 'sun-dog', ['also_seen' => ['parry-arc', 'sun-dog', 'nonsense'], 'sqm' => 21.3, 'seeing' => 2]))->assertSessionHasNoErrors();

    $dog = Observation::where('target_key', 'sun-dog')->sole();
    $arc = Observation::where('target_key', 'parry-arc')->sole();
    expect(Observation::count())->toBe(2)
        ->and($dog->only(['target_type', 'target_table', 'target_name', 'instrument_id', 'sqm', 'seeing']))->toBe([
            'target_type' => 'atmospheric', 'target_table' => 'atmospheric_phenomena', 'target_name' => 'Sun dog', 'instrument_id' => null, 'sqm' => null, 'seeing' => null,
        ])
        ->and($arc->seen_with_observation_id)->toBe($dog->id)
        ->and($arc->target_name)->toBe('Parry arc')
        ->and($arc->description)->toBe($dog->description);

    // Both are shown with each other, and the observation can be changed
    $this->get($dog->detailUrl($user->slug))->assertOk()->assertSee('Parry arc');
    $this->get($dog->detailUrl($user->slug).'/1/edit')->assertRedirect();
    $this->post(route('observation.store'), phenomenonPost($user, 'sun-dog', ['edit_unified_id' => $dog->id, 'description' => '<p>Only the left one.</p>']))->assertSessionHasNoErrors();
    expect($dog->fresh()->description)->toContain('Only the left one.')->and(Observation::count())->toBe(2);
});

it('still asks for an instrument for other objects', function () {
    DB::table('planets')->updateOrInsert(['slug' => 'mars'], ['name' => 'Mars']);
    $user = phenomenonObserver();
    $this->actingAs($user)->post(route('observation.store'), phenomenonPost($user, 'mars', ['target_table' => 'planets']))->assertSessionHasErrors('instrument_id');
});

it('shows the observations in the listings, in the language of the reader', function () {
    $user = phenomenonObserver();
    $user->forceFill(['language' => 'nl'])->save();
    $observation = phenomenonObservation($user, 'rainbow', ['has_drawing' => true, 'drawing_filename' => 'observations/rainbow.jpg']);

    foreach ([
        '/observations?type=atmospheric', '/observations?type=atmospheric&view=list', '/drawings?type=atmospheric',
        route('observations.object', 'rainbow'), route('observations.user.object', ['observer' => $user->slug, 'object' => 'rainbow']),
        $observation->detailUrl($user->slug), route('observer.show', $user->slug), '/statistics',
    ] as $url) {
        $this->actingAs($user)->followingRedirects()->get($url)->assertOk();
    }
    $this->withSession(['locale' => 'nl'])->get(route('object.show', 'rainbow'))->assertOk()->assertSee(__('atmosphere.names.rainbow', [], 'nl'));
});

it('finds a phenomenon in the quick search by any of its names', function (string $query, string $slug) {
    Livewire::test(QuickSearch::class)->set('query', $query)->call('submit')->assertRedirect(route('object.show', ['slug' => $slug]));
})->with([['sun dog', 'sun-dog'], ['parhelion', 'sun-dog'], ['regenboog', 'rainbow'], ['Nordlicht', 'aurora']]);

it('finds the observations in the advanced search', function () {
    $user = phenomenonObserver();
    $rainbow = phenomenonObservation($user, 'rainbow');
    $dog = phenomenonObservation($user, 'sun-dog');
    phenomenonObservation($user, 'mars', ['target_type' => 'planet', 'target_table' => 'planets', 'target_name' => 'Mars']);

    $ids = fn (array $filters) => Livewire::test(ObservationSearchTable::class, ['filters' => $filters])->instance()->datasource()->pluck('observations.id')->sort()->values()->all();
    expect($ids(['object_categories' => [AtmosphericPhenomena::TABLE]]))->toBe([$rainbow->id, $dog->id])
        ->and($ids(['name_text' => 'parhelion']))->toBe([$dog->id]);
    $this->get(route('search.observations.advanced.results', ['object_categories' => [AtmosphericPhenomena::TABLE]]))->assertOk();
});

it('imports a CSV row without an instrument and reads back its own OAL export', function () {
    $user = phenomenonObserver();
    $result = (new CsvObservationImporter($user))->import("Regenbogen;;10-05-2026;13:00;Leuven;;;;;;;;;de;Doppelt.;;;\nMars;;10-05-2026;13:00;Leuven;;;;;;;;;de;Rot.;;;");
    expect($result->imported)->toBe(1)->and($result->skipped)->toBe(1);
    $rainbow = Observation::sole();
    expect($rainbow->target_key)->toBe('rainbow')->and($rainbow->instrument_id)->toBeNull();

    $response = $this->actingAs($user)->get('/observations/search/export.oal.xml?'.http_build_query(['object_categories' => [AtmosphericPhenomena::TABLE]]))->assertOk();
    $xml = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    expect($xml)->toContain('Rainbow');

    Observation::query()->delete();
    (new OalObservationImporter($user))->import($xml);
    expect(Observation::sole()->only(['target_type', 'target_key']))->toBe(['target_type' => 'atmospheric', 'target_key' => 'rainbow']);
});

it('puts a halo in the morning on its own day and a nightly aurora in the night before', function () {
    $user = phenomenonObserver();
    $blog = new ObserverBlog($user);
    // 09:30 and 01:30 in Belgium
    $halo = phenomenonObservation($user, '22-halo', ['observed_time' => '07:30:00']);
    $aurora = phenomenonObservation($user, 'aurora', ['observed_on' => '2026-05-10', 'observed_time' => '23:30:00']);

    expect($blog->night($halo, $halo->location))->toBe('2026-05-10')
        ->and($blog->night($aurora, $aurora->location))->toBe('2026-05-10');
});

it('logs and lists a phenomenon through the MCP server, without an instrument', function () {
    Carbon::setTestNow('2026-06-01 12:00:00');
    $user = phenomenonObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(SearchObjects::class, ['query' => 'sun dog', 'kind' => 'atmospheric'])->assertOk()->assertSee('Sun dog');
    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'Sun dog', 'night' => '2026-05-10', 'time' => '09:30', 'description' => 'Left of the Sun.', 'sqm' => 21.0])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('kind', 'atmospheric')->where('local_date', '2026-05-10')->where('night', '2026-05-10')
        ->missing('instrument')->has('warnings', 1)->etc());
    expect(Observation::sole()->only(['instrument_id', 'sqm']))->toBe(['instrument_id' => null, 'sqm' => null]);

    // Twice is refused; with an instrument of their own it is kept
    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'Sun dog', 'night' => '2026-05-10', 'time' => '09:30', 'description' => 'Again.'])->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'Aurora', 'night' => '2026-05-10', 'time' => '01:30', 'description' => 'Green.', 'instrument_id' => (int) $user->stdtelescope])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('local_date', '2026-05-11')->has('instrument')->etc());
    DeepskyLogServer::tool(ListMyObservations::class, ['kind' => 'atmospheric'])->assertOk()->assertSee('Sun dog')->assertSee('Aurora');
    Carbon::setTestNow();
});

<?php

use App\Mcp\Servers\DeepskyLogServer;
use App\Mcp\Tools\AddNamesAndParts;
use App\Mcp\Tools\AddObjects;
use App\Mcp\Tools\CorrectObject;
use App\Mcp\Tools\CreateLocation;
use App\Mcp\Tools\CreateObservation;
use App\Mcp\Tools\CreateObservingList;
use App\Mcp\Tools\CreateSession;
use App\Mcp\Tools\CreateTripLists;
use App\Mcp\Tools\EditObservingListObjects;
use App\Mcp\Tools\FindBestSite;
use App\Mcp\Tools\FindObjects;
use App\Mcp\Tools\GetCatalogProgress;
use App\Mcp\Tools\GetEquipmentGain;
use App\Mcp\Tools\GetEyepieceGaps;
use App\Mcp\Tools\GetMyProfile;
use App\Mcp\Tools\GetMyStatistics;
use App\Mcp\Tools\GetNextForYou;
use App\Mcp\Tools\GetObject;
use App\Mcp\Tools\GetObjectOfTheMonth;
use App\Mcp\Tools\GetObjectsToRevisit;
use App\Mcp\Tools\GetObservation;
use App\Mcp\Tools\GetObservingList;
use App\Mcp\Tools\GetSolarSystemObject;
use App\Mcp\Tools\GetTonightsBest;
use App\Mcp\Tools\ListMyGoals;
use App\Mcp\Tools\ListMyInstrumentSets;
use App\Mcp\Tools\ListMyObservations;
use App\Mcp\Tools\ListMyObservingLists;
use App\Mcp\Tools\ListMySessions;
use App\Mcp\Tools\ListObjectObservations;
use App\Mcp\Tools\ListSkyEvents;
use App\Mcp\Tools\PlanObservingList;
use App\Mcp\Tools\PlanTrip;
use App\Mcp\Tools\SaveObservingListTimes;
use App\Mcp\Tools\SearchObjects;
use App\Mcp\Tools\UpdateLocation;
use App\Mcp\Tools\UpdateObservation;
use App\Mcp\Tools\UpdateObservingList;
use App\Mcp\Tools\UpdateSession;
use App\Models\Location;
use App\Models\NewsItem;
use App\Models\ObjectFindingNote;
use App\Models\Observation;
use App\Models\ObservationSession;
use App\Models\ObservingList;
use App\Models\User;
use App\Services\AlsoSeenObjects;
use Database\Factories\EyepieceFactory;
use Database\Factories\InstrumentFactory;
use Database\Factories\InstrumentSetFactory;
use Database\Factories\LensFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;

function mcpObject(string $name, string $type = 'GALXY', array $attributes = []): void
{
    DB::table('deepskytypes')->insertOrIgnore([['code' => 'GALXY', 'name' => 'Galaxy'], ['code' => 'DS', 'name' => 'Double star']]);
    DB::table('constellations')->insertOrIgnore(['id' => 'LEO', 'name' => 'Leo']);
    $slug = Str::slug($name);
    DB::table('objects')->insert($attributes + [
        'name'           => $name, 'slug' => $slug, 'type' => $type, 'con' => 'LEO', 'ra' => 11.3155, 'decl' => 13.0922,
        'mag'            => 9.3, 'subr' => 12.4, 'pa' => 174, 'urano' => 0, 'urano_new' => 0, 'sky' => 0, 'millenium' => '',
        'diam1'          => 600.0, 'diam2' => 180.0, 'datasource' => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '',
        'psa'            => '', 'torresB' => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP'          => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0', 'DeepskyHunter' => '0',
        'Interstellarum' => '0', 'timestamp' => now(),
    ]);
    DB::table('search_index')->insert(['name' => $name, 'source_table' => 'objects', 'source_pk' => $slug, 'display_name' => $name, 'source_type' => $type]);
    [$catalog, $index] = explode(' ', $name, 2);
    DB::table('objectnames')->insertOrIgnore(['objectname' => $name, 'altname' => $name, 'catalog' => $catalog, 'catindex' => $index, 'slug' => $slug, 'timestamp' => now()]);
}

function mcpObservation(User $user, string $object, array $attributes = [], ?int $visibility = 2): Observation
{
    $observation = Observation::create($attributes + [
        'observer_username' => $user->username,
        'observer_user_id'  => $user->id,
        'observed_on'       => '2026-03-01',
        'description'       => '<p>Bright core, &amp; a dust lane</p>',
        'target_type'       => 'deepsky',
        'target_table'      => 'objects',
        'target_key'        => $object,
        'target_name'       => $object,
    ]);
    if ($visibility !== null) {
        DB::table('deepsky_observation_details')->insert(['observation_id' => $observation->id, 'visibility' => $visibility, 'magnification' => 120]);
    }

    return $observation;
}

/** An observer with a standard location (SQM 21) and a 250 mm telescope. */
function mcpObserver(): User
{
    // in the Observer role, which makes observing lists
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location   = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Backyard', 'latitude' => 51.0, 'longitude' => 4.5, 'skyBackground' => 21.0, 'timezone' => 'Europe/Brussels']);
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Dob', 'aperture_mm' => 250, 'focal_length_mm' => 1200]);
    $user->forceFill(['stdlocation' => $location->id, 'stdtelescope' => $instrument->id])->save();

    return $user->fresh();
}

function mcpRpc(string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + [
        'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1'],
    ]];
}

it('refuses a request without a token', function () {
    $this->postJson('/mcp', mcpRpc('initialize'))->assertUnauthorized();
});

it('refuses a token without the read ability', function () {
    $token = User::factory()->create()->createToken('assistant', [])->plainTextToken;

    $this->withToken($token)->postJson('/mcp', mcpRpc('initialize'))->assertForbidden();
});

it('accepts a personal access token', function () {
    $token = User::factory()->create()->createToken('assistant', ['read'])->plainTextToken;

    $this->withToken($token)->postJson('/mcp', mcpRpc('initialize'))
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'DeepskyLog');
});

it('offers creating a list only to a token that may write', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertRegistered(GetMyProfile::class)->assertNotRegistered(CreateObservingList::class);

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tools()->assertRegistered(CreateObservingList::class);
});

it('offers logging an observation only to a token that may write', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertNotRegistered(CreateObservation::class)->assertNotRegistered(UpdateObservation::class);

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tools()->assertRegistered(CreateObservation::class)->assertRegistered(UpdateObservation::class);
});

it('lists all tools on one page and says which ones can overwrite something', function () {
    $user  = User::factory()->create();
    $token = $user->createToken('test', ['read', 'write'])->plainTextToken;

    $result = $this->withToken($token)
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()->json('result');
    $tools = collect($result['tools'])->keyBy('name');

    expect($result)->not->toHaveKey('nextCursor')
        ->and($tools->keys()->all())->toContain('create-observing-list', 'update-observing-list', 'save-observing-list-times')
        ->and($tools['create-observation']['annotations']['destructiveHint'])->toBeFalse()
        ->and($tools['create-observing-list']['annotations']['destructiveHint'])->toBeFalse()
        ->and($tools['update-observation']['annotations']['destructiveHint'])->toBeTrue()
        ->and($tools['update-observing-list']['annotations']['destructiveHint'])->toBeTrue();
});

it('links the statistics of a year to its review only when that page exists', function () {
    mcpObject('M 65');
    $user     = mcpObserver();
    $thisYear = (int) now()->year;
    mcpObservation($user, 'M 65', ['observed_on' => ($thisYear - 1) . '-01-10']);
    mcpObservation($user, 'M 65', ['observed_on' => $thisYear . '-01-01']);
    Sanctum::actingAs($user, ['read']);

    foreach ([$thisYear - 1 => "/observers/{$user->slug}/year/" . ($thisYear - 1), $thisYear => "/observers/{$user->slug}"] as $year => $path) {
        DeepskyLogServer::tool(GetMyStatistics::class, ['year' => $year])
            ->assertStructuredContent(fn ($json) => $json->where('url', url($path))->etc());
    }
});

it('gives the profile with the observer\'s own equipment only', function () {
    $user = mcpObserver();
    InstrumentFactory::new()->create(['name' => 'Somebody elses', 'observer' => 'somebody']);
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(GetMyProfile::class)
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('username', $user->username)
            ->where('standard_instrument_id', $user->stdtelescope)
            ->has('instruments', 1)
            ->where('instruments.0.aperture_mm', 250)
            ->where('locations.0.name', 'Backyard')
            ->where('locations.0.sqm', 21)
            ->etc());
});

it('finds objects in another spelling', function () {
    mcpObject('M 65');
    Sanctum::actingAs(User::factory()->create(), ['read']);

    DeepskyLogServer::tool(SearchObjects::class, ['query' => 'm65'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('results.0.name', 'M 65')
            ->where('results.0.type', 'Galaxy')
            ->where('results.0.size_arcmin', '10 x 3')
            ->etc());
});

it('describes an object with the observer\'s observations and contrast reserve', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    mcpObservation($user, 'M 65', ['observed_on' => '2025-04-01']);
    mcpObservation($user, 'M 65', ['observed_on' => '2026-03-01', 'has_drawing' => true]);
    mcpObservation(User::factory()->create(), 'M 65');
    Sanctum::actingAs($user, ['read']);

    $response = DeepskyLogServer::tool(GetObject::class, ['name' => 'm 65'])->assertOk();
    $response->assertStructuredContent(fn ($json) => $json->where('name', 'M 65')
        ->where('constellation', 'Leo')
        ->where('my_observations.count', 2)
        ->where('my_observations.drawings', 1)
        ->where('my_observations.first_date', '2025-04-01')
        ->where('visibility.instrument', fn ($name) => str_contains($name, 'Dob'))
        ->where('visibility.contrast_reserve', fn ($reserve) => is_numeric($reserve))
        ->etc());
});

it('tells which filters help on an object, when it is well placed and how to find it', function () {
    mcpObject('M 65');
    mcpObject('Tst 1', 'PLNNB', ['mag' => 11.0, 'diam1' => 200.0, 'diam2' => 200.0]);
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);

    $nebula = mcpContent(GetObject::class, ['name' => 'Tst 1']);
    expect($nebula['visibility']['filters']['note'])->toContain('no active nebula filter')
        ->and($nebula)->not->toHaveKey('finding_notes')
        ->and($nebula['well_placed_months'])->toContain('March')->not->toContain('September');

    Database\Factories\FilterFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Lumicon O-III', 'active' => 1]);
    // not another observer's filter
    Database\Factories\FilterFactory::new()->create(['user_id' => User::factory()->create()->id, 'observer' => 'someone', 'name' => 'UHC', 'active' => 1]);
    ObjectFindingNote::add($user, 'Tst 1', 'Hop from Denebola');
    $liked = ObjectFindingNote::add(User::factory()->create(), 'Tst 1', 'Blink it with the O-III');
    $liked->toggleLike($user);

    $nebula = mcpContent(GetObject::class, ['name' => 'Tst 1']);
    expect(array_column($nebula['visibility']['filters']['advice'], 'filter'))->toBe(['Lumicon O-III'])
        ->and($nebula['visibility']['filters']['advice'][0]['gain'])->toBeGreaterThan(0)
        ->and($nebula['finding_notes']['count'])->toBe(2)
        ->and(array_column($nebula['finding_notes']['most_liked'], 'text'))->toBe(['Blink it with the O-III', 'Hop from Denebola']);

    $galaxy = mcpContent(GetObject::class, ['name' => 'M 65'])['visibility']['filters'];
    expect($galaxy)->toHaveKey('note')->not->toHaveKey('advice');
});

it('says when an object is unknown', function () {
    Sanctum::actingAs(User::factory()->create(), ['read']);

    DeepskyLogServer::tool(GetObject::class, ['name' => 'NGC 99999'])->assertHasErrors();
});

it('refuses an instrument of another observer', function () {
    mcpObject('M 65');
    $other = InstrumentFactory::new()->create(['observer' => 'somebody']);
    Sanctum::actingAs(mcpObserver(), ['read']);

    DeepskyLogServer::tool(GetObject::class, ['name' => 'M 65', 'instrument_id' => $other->id])->assertHasErrors();
});

it('lists and filters only the observer\'s own observations', function () {
    mcpObject('M 65');
    mcpObject('M 66');
    $user = mcpObserver();
    mcpObservation($user, 'M 65', ['observed_on' => '2026-01-10']);
    mcpObservation($user, 'M 66', ['observed_on' => '2026-02-10'], visibility: 7);
    mcpObservation(User::factory()->create(), 'M 65');
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(ListMyObservations::class)
        ->assertStructuredContent(fn ($json) => $json->where('total', 2)
            ->where('observations.0.object', 'M 66')
            ->where('observations.1.description', 'Bright core, & a dust lane')
            ->etc());
    DeepskyLogServer::tool(ListMyObservations::class, ['seen' => true])
        ->assertStructuredContent(fn ($json) => $json->where('total', 1)->where('observations.0.object', 'M 65')->etc());
    DeepskyLogServer::tool(ListMyObservations::class, ['object' => 'm66', 'constellation' => 'LEO'])
        ->assertStructuredContent(fn ($json) => $json->where('total', 1)->etc());
});

it('gives one observation only to its observer', function () {
    mcpObject('M 65');
    $user  = mcpObserver();
    $own   = mcpObservation($user, 'M 65');
    $other = mcpObservation(User::factory()->create(), 'M 65');
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(GetObservation::class, ['id' => $own->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('object', 'M 65')->where('magnification', 120)->missing('details.magnification')->etc());
    DeepskyLogServer::tool(GetObservation::class, ['id' => $other->id])->assertHasErrors();
});

it('does not take the -1 of the old site for a detail that was seen', function () {
    mcpObject('M 31');
    mcpObject('STF 2382', 'DS');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);
    $notGiven = array_fill_keys(['stellar', 'extended', 'resolved', 'mottled', 'unusual_shape', 'nice_field', 'equal_brightness', 'component1', 'component2'], -1);

    $galaxy = mcpObservation($user, 'M 31');
    DB::table('deepsky_observation_details')->where('observation_id', $galaxy->id)->update(['extended' => 1, 'mottled' => 0] + $notGiven);
    DeepskyLogServer::tool(GetObservation::class, ['id' => $galaxy->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('details.extended', true)
            ->missing('details.stellar')->missing('details.resolved')->missing('details.mottled')
            ->missing('details.unusual_shape')->missing('details.nice_field')->etc());

    $double = mcpObservation($user, 'STF 2382', visibility: 1);
    DB::table('deepsky_observation_details')->where('observation_id', $double->id)->update($notGiven);
    DeepskyLogServer::tool(GetObservation::class, ['id' => $double->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->has('details.visibility')->missing('details.equal_brightness')
            ->missing('details.component1_color')->missing('details.component2_color')->etc());
});

it('counts the statistics', function () {
    mcpObject('M 65');
    mcpObject('M 66');
    $user = mcpObserver();
    mcpObservation($user, 'M 65', ['observed_on' => '2025-01-10']);
    mcpObservation($user, 'M 65', ['observed_on' => '2026-01-10', 'has_drawing' => true]);
    mcpObservation($user, 'M 66', ['observed_on' => '2026-02-10'], visibility: 7);
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(GetMyStatistics::class)
        ->assertStructuredContent(fn ($json) => $json->where('observations', 3)
            ->where('different_deepsky_objects_seen', 1)
            ->where('drawings', 1)
            ->where('per_year.1.year', 2026)
            ->where('per_year.1.observations', 2)
            ->etc());
    DeepskyLogServer::tool(GetMyStatistics::class, ['year' => 2025])
        ->assertStructuredContent(fn ($json) => $json->where('observations', 1)->etc());
});

it('gives the progress in a catalogue with the objects still to see', function () {
    mcpObject('Tst 1');
    mcpObject('Tst 2');
    $user = mcpObserver();
    mcpObservation($user, 'Tst 1');
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(GetCatalogProgress::class, ['catalog' => 'Tst'])
        ->assertStructuredContent(fn ($json) => $json->where('objects', 2)
            ->where('seen', 1)
            ->where('still_unseen', 1)
            ->where('unseen_objects.0.name', 'Tst 2')
            ->etc());
    DeepskyLogServer::tool(GetCatalogProgress::class, ['catalog' => 'Nonexistent'])->assertHasErrors();
});

it('lists the observing lists and gives the objects with what was seen', function () {
    mcpObject('M 65');
    mcpObject('M 66');
    $user = mcpObserver();
    mcpObservation($user, 'M 66');
    $list    = ObservingList::createWithObjects($user, 'Leo triplet', ['M 65', 'M 66']);
    $private = ObservingList::createWithObjects(User::factory()->create(), 'Private', ['M 65']);
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(ListMyObservingLists::class)
        ->assertStructuredContent(fn ($json) => $json->where('returned', 1)->where('lists.0.objects', 2)->etc());
    DeepskyLogServer::tool(GetObservingList::class, ['id' => $list->id, 'only_unseen' => true])
        ->assertStructuredContent(fn ($json) => $json->where('seen_by_me', 1)->has('objects', 1)->where('objects.0.name', 'M 65')->etc());
    DeepskyLogServer::tool(GetObservingList::class, ['id' => $private->id])->assertHasErrors();
});

it('lists the goals', function () {
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(ListMyGoals::class)->assertOk()->assertStructuredContent(fn ($json) => $json->where('count', 0)->etc());
});

it('creates an observing list with a token that may write', function () {
    mcpObject('M 65');
    mcpObject('M 66');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(CreateObservingList::class, ['name' => 'For tonight', 'objects' => ['m66', 'M65', 'Nothing 1']])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('objects_added', 2)->where('unknown_names_left_out', ['Nothing 1'])->etc());

    $list = ObservingList::query()->where('owner_user_id', $user->id)->sole();
    expect($list->public)->toBeFalse()
        ->and($list->items()->orderBy('sort_order')->pluck('object_name')->all())->toBe(['M 66', 'M 65']);
});

it('does not create a list with a token that only reads', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);

    // not offered (tools/list), and refused when called anyway
    DeepskyLogServer::tool(CreateObservingList::class, ['name' => 'x', 'objects' => ['M 65']])->assertHasErrors();
    expect(ObservingList::query()->where('owner_user_id', $user->id)->exists())->toBeFalse();
});

it('lists the observer\'s own instrument sets with their magnifications', function () {
    $user     = mcpObserver();
    $eyepiece = EyepieceFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Wide', 'focal_length_mm' => 30, 'apparentFOV' => 68, 'field_stop_mm' => null, 'active' => true]);
    $lens     = LensFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Barlow', 'factor' => 2, 'active' => true]);
    $set      = InstrumentSetFactory::new()->create(['user_id' => $user->id, 'name' => 'Home kit']);
    $set->instruments()->attach($user->stdtelescope);
    $set->eyepieces()->attach($eyepiece->id);
    $set->lenses()->attach($lens->id);
    $user->forceFill(['stdinstrumentset' => $set->id])->save();
    InstrumentSetFactory::new()->create(['name' => 'Somebody elses']);
    InstrumentSetFactory::new()->create(['user_id' => $user->id, 'name' => 'Old kit', 'active' => false]);
    Sanctum::actingAs($user->fresh(), ['read']);

    DeepskyLogServer::tool(ListMyInstrumentSets::class)
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('count', 1)
            ->where('standard_instrument_set_id', $set->id)
            ->where('instrument_sets.0.name', 'Home kit')
            ->where('instrument_sets.0.standard', true)
            ->where('instrument_sets.0.instruments.0.aperture_mm', 250)
            ->where('instrument_sets.0.lenses.0.factor', 2)
            ->missing('instrument_sets.0.magnifications')
            ->etc());
    DeepskyLogServer::tool(ListMyInstrumentSets::class, ['include_retired' => true])
        ->assertStructuredContent(fn ($json) => $json->where('count', 2)->etc());
    DeepskyLogServer::tool(ListMyInstrumentSets::class, ['id' => $set->id])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->has('magnifications.0.combinations', 2)
            ->where('magnifications.0.combinations.0.magnification', 40)
            ->where('magnifications.0.combinations.0.exit_pupil_mm', 6.3)
            ->where('magnifications.0.combinations.0.true_field_deg', 1.7)
            ->where('magnifications.0.combinations.1.magnification', 80)
            ->where('magnifications.0.combinations.1.lens', fn ($name) => str_contains($name, 'Barlow'))
            ->etc());
});

it('refuses an instrument set of another observer', function () {
    $other = InstrumentSetFactory::new()->create();
    Sanctum::actingAs(mcpObserver(), ['read']);

    DeepskyLogServer::tool(ListMyInstrumentSets::class, ['id' => $other->id])->assertHasErrors();
});

it('filters the lists on public and description and gives the description', function () {
    mcpObject('M 65');
    $user  = mcpObserver();
    $bare  = ObservingList::createWithObjects($user, 'Bare public', ['M 65'], null, true);
    $blank = ObservingList::createWithObjects($user, 'Blank public', ['M 65'], '  ', true);
    ObservingList::createWithObjects($user, 'Described public', ['M 65'], "Galaxies\nfor spring", true);
    ObservingList::createWithObjects($user, 'Bare private', ['M 65']);
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(ListMyObservingLists::class, ['own_only' => true, 'public' => true, 'has_description' => false])
        ->assertStructuredContent(fn ($json) => $json->where('returned', 2)
            ->where('lists', fn ($lists) => collect($lists)->pluck('id')->sort()->values()->all() === [$bare->id, $blank->id])
            ->where('lists.0.description', '')->etc());
    DeepskyLogServer::tool(ListMyObservingLists::class, ['has_description' => true])
        ->assertStructuredContent(fn ($json) => $json->where('returned', 1)->where('lists.0.description', 'Galaxies for spring')->etc());
    DeepskyLogServer::tool(GetObservingList::class, ['id' => $bare->id])
        ->assertStructuredContent(fn ($json) => $json->where('description', '')->where('has_description', false)->etc());
});

it('changes the description and publicity of an own list with a token that may write', function () {
    mcpObject('M 65');
    $user  = mcpObserver();
    $list  = ObservingList::createWithObjects($user, 'Thin galaxies', ['M 65'], null, true);
    $other = ObservingList::createWithObjects(User::factory()->create(), 'Not mine', ['M 65'], 'Theirs', true);

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'description' => 'x'])->assertHasErrors();
    expect($list->fresh()->description)->toBeNull();

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tools()->assertRegistered(UpdateObservingList::class);
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'description' => "Edge-on galaxies\n<b>thin</b>"])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('description', "Edge-on galaxies\nthin")->where('previous.description', '')->where('public', true)->etc());
    expect($list->fresh()->description)->toBe("Edge-on galaxies\nthin");

    // publicity alone keeps the description
    $subscriber = User::factory()->create();
    $list->subscriptions()->create(['user_id' => $subscriber->id]);
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'public' => false])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('public', false)->where('previous.public', true)->where('subscriptions_ended', 1)->etc());
    expect($list->fresh())->public->toBeFalse()->description->toBe("Edge-on galaxies\nthin")
        ->and($list->subscriptions()->count())->toBe(0);

    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'public' => true, 'description' => ''])->assertOk();
    expect($list->fresh())->public->toBeTrue()->description->toBeNull();

    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $other->id, 'public' => false])->assertHasErrors();
    expect($other->fresh()->public)->toBeTrue();
});

it('renames an own list with a token that may write, keeping its link', function () {
    mcpObject('M 65');
    $user  = mcpObserver();
    $list  = ObservingList::createWithObjects($user, 'Thin galaxies', ['M 65'], 'Edge-on', true);
    $taken = ObservingList::createWithObjects($user, 'Friday night', ['M 65']);
    $slug  = $list->slug;

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'name' => 'Flat galaxies'])->assertHasErrors();

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'name' => '  Flat <b>galaxies</b> '])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('name', 'Flat galaxies')->where('previous.name', 'Thin galaxies')->where('description', 'Edge-on')->where('public', true)->etc());
    expect($list->fresh())->name->toBe('Flat galaxies')->slug->toBe($slug)->description->toBe('Edge-on');

    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'name' => 'friday night'])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'name' => ' '])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservingList::class, ['id' => $list->id, 'name' => 'Flat galaxies'])->assertOk();
    expect($list->fresh()->name)->toBe('Flat galaxies')
        ->and($taken->fresh()->name)->toBe('Friday night');
});

it('logs a deep-sky observation with a token that may write, the local time stored in UT', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(CreateObservation::class, [
        'object'        => 'm65',
        'night'         => '2026-03-01',
        'time'          => '23:00',
        'description'   => "Faint oval glow, brighter core.\n\nM 66 in the same field & mag <12 stars.",
        'visibility'    => 3,
        'magnification' => 120,
        'seeing'        => 2,
        'class'         => 'B',
        'mottled'       => true,
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('object', 'M 65')
        ->where('kind', 'deepsky')
        ->where('date_ut', '2026-03-01')
        ->where('time_ut', '22:00:00')
        ->where('instrument', fn ($name) => str_ends_with($name, 'Dob'))
        ->has('url')
        ->etc());

    $observation = Observation::query()->where('observer_username', $user->username)->sole();
    $details     = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->first();
    expect($observation->target_name)->toBe('M 65')
        ->and($observation->instrument_id)->toBe($user->stdtelescope)
        ->and($observation->location_id)->toBe($user->stdlocation)
        ->and($observation->seeing)->toBe(2)
        ->and($observation->observer_class)->toBe('B')
        ->and($observation->description)->toContain('<p>Faint oval glow, brighter core.</p>')
        ->and($observation->description)->toContain('&amp; mag &lt;12 stars.')
        ->and((int) $details->visibility)->toBe(3)
        ->and((float) $details->magnification)->toBe(120.0)
        ->and((int) $details->mottled)->toBe(1)
        ->and((int) $details->stellar)->toBe(0);
});

it('takes a time before noon as the morning after the night', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '01:30', 'description' => 'Seen.'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('date_ut', '2026-03-02')->where('time_ut', '00:30:00')->etc());
});

it('refuses an object below the horizon unless the observer confirmed it', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $arguments = ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '10:00', 'description' => 'Seen.'];

    DeepskyLogServer::tool(CreateObservation::class, $arguments)->assertHasErrors();
    expect(Observation::query()->where('observer_username', $user->username)->exists())->toBeFalse();

    DeepskyLogServer::tool(CreateObservation::class, $arguments + ['below_horizon_ok' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->has('warnings', 1)->etc());
});

it('does not change an observation that is already there', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $arguments = ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '23:00', 'description' => 'First.'];

    DeepskyLogServer::tool(CreateObservation::class, $arguments)->assertOk();
    DeepskyLogServer::tool(CreateObservation::class, ['description' => 'Second.'] + $arguments)->assertHasErrors();

    expect(Observation::query()->where('observer_username', $user->username)->sole()->description)->toContain('First.');
});

it('refuses to log with a read token, an unknown object or equipment of another observer', function () {
    mcpObject('M 65');
    $user  = mcpObserver();
    $other = InstrumentFactory::new()->create(['name' => 'Somebody elses', 'observer' => 'somebody']);
    $base  = ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '23:00', 'description' => 'Seen.'];

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(CreateObservation::class, $base)->assertHasErrors();

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'Nothing 1'] + $base)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, ['instrument_id' => $other->id] + $base)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, ['night' => now()->addDays(3)->toDateString()] + $base)->assertHasErrors();

    expect(Observation::query()->where('observer_username', $user->username)->exists())->toBeFalse();
});

/** An observation of M 65 logged through the tool, on 1 March 2026 at 23:00 in Brussels. */
function mcpLogged(User $user, array $arguments = []): Observation
{
    DeepskyLogServer::tool(CreateObservation::class, $arguments + [
        'object' => 'M 65', 'night' => '2026-03-01', 'time' => '23:00', 'description' => 'Faint glow.', 'visibility' => 4, 'magnification' => 120, 'seeing' => 3,
    ])->assertOk();

    return Observation::query()->where('observer_username', $user->username)->latest('id')->first();
}

it('changes only the given fields of an own observation', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $observation = mcpLogged($user);

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'visibility' => 2, 'transparency' => 1, 'append_description' => 'Later: the core <brighter>.'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('night', '2026-03-01')->where('local_time', '23:00')->etc());

    $observation->refresh();
    $details = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->first();
    expect($observation->description)->toBe('<p>Faint glow.</p><p>Later: the core &lt;brighter&gt;.</p>')
        ->and($observation->transparency)->toBe(1)
        ->and($observation->seeing)->toBe(3)
        ->and($observation->observed_time)->toBe('22:00:00')
        ->and((int) $details->visibility)->toBe(2)
        ->and((float) $details->magnification)->toBe(120.0);
});

it('moves an observation to another time in the same night and clears fields', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $observation = mcpLogged($user);

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'time' => '01:00', 'clear' => ['seeing', 'magnification']])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('night', '2026-03-01')->where('date_ut', '2026-03-02')->where('time_ut', '00:00:00')->etc());

    $observation->refresh();
    expect($observation->seeing)->toBeNull()
        ->and(DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->value('magnification'))->toBeNull();
});

it('refuses to change an observation into another kind, below the horizon, or of another observer', function () {
    mcpObject('M 65');
    DB::table('planets')->insertOrIgnore(['name' => 'Jupiter', 'slug' => 'jupiter']);
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $observation = mcpLogged($user);
    $other       = mcpObservation(User::factory()->create(), 'M 65');

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'object' => 'Jupiter'])->assertHasErrors(['not of the same kind']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'time' => '10:00'])->assertHasErrors(['below the horizon']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $other->id, 'seeing' => 1])->assertHasErrors(['No observation of yours']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id])->assertHasErrors(['Nothing to change']);

    expect($observation->fresh()->observed_time)->toBe('22:00:00')->and($other->fresh()->seeing)->toBeNull();

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'seeing' => 1])->assertHasErrors();
    expect($observation->fresh()->seeing)->toBe(3);
});

it('refuses a change that makes an observation the duplicate of another', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    mcpLogged($user);
    $second = mcpLogged($user, ['time' => '23:30']);

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $second->id, 'time' => '23:00'])->assertHasErrors(['another observation']);
    expect($second->fresh()->observed_time)->toBe('22:30:00');
});

it('keeps the magnification of a planet observation logged and changed through the tools', function () {
    DB::table('planets')->insertOrIgnore(['name' => 'Jupiter', 'slug' => 'jupiter', 'designation' => 'Jupiter', 'body_type' => 'planet']);
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'Jupiter', 'night' => '2026-03-01', 'time' => '21:00', 'description' => 'Two belts.', 'magnification' => 180, 'below_horizon_ok' => true])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('magnification', 180)->missing('warnings')->etc());
    $observation = Observation::query()->where('observer_username', $user->username)->sole();
    expect($observation->magnification)->toBe('180');

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'magnification' => 240])->assertOk();
    expect($observation->fresh()->magnification)->toBe('240');

    DeepskyLogServer::tool(GetObservation::class, ['id' => $observation->id])
        ->assertStructuredContent(fn ($json) => $json->where('magnification', 240)->etc());
    DeepskyLogServer::tool(ListMyObservations::class)
        ->assertStructuredContent(fn ($json) => $json->where('observations.0.magnification', 240)->etc());

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'clear' => ['magnification']])->assertOk();
    expect($observation->fresh()->magnification)->toBeNull();
});

it('logs a double star with its own visibility scale and the colours of its components', function () {
    mcpObject('STF 2382', 'DS', ['diam1' => 2.3, 'diam2' => 0, 'mag' => 5.0, 'subr' => 6.1]);
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $base = ['object' => 'STF 2382', 'night' => '2026-03-01', 'time' => '23:00', 'description' => 'Split at 200x.'];

    DeepskyLogServer::tool(CreateObservation::class, $base + ['visibility' => 5])->assertHasErrors(['scale of its own']);

    DeepskyLogServer::tool(CreateObservation::class, $base + ['visibility' => 2, 'equal_brightness' => true, 'component1_color' => 'yellow', 'component2_color' => 'blue'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('visibility', 'the pair appeared as an 8 (not split)')->missing('warnings')->etc());

    $observation = Observation::query()->where('observer_username', $user->username)->sole();
    $details     = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->first();
    expect((int) $details->visibility)->toBe(2)
        ->and((int) $details->equal_brightness)->toBe(1)
        ->and((int) $details->component1)->toBe(4)
        ->and((int) $details->component2)->toBe(6);

    DeepskyLogServer::tool(GetObservation::class, ['id' => $observation->id])
        ->assertStructuredContent(fn ($json) => $json->where('details.visibility', 'the pair appeared as an 8 (not split)')
            ->where('details.component1_color', 'yellow')->where('details.component2_color', 'blue')->where('details.equal_brightness', true)->etc());
    DeepskyLogServer::tool(ListMyObservations::class)
        ->assertStructuredContent(fn ($json) => $json->where('observations.0.visibility', 'the pair appeared as an 8 (not split)')->etc());

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'visibility' => 6])->assertHasErrors(['scale of its own']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'visibility' => 1, 'clear' => ['component2_color']])->assertOk();
    $details = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->first();
    expect((int) $details->visibility)->toBe(1)->and($details->component2)->toBeNull()->and((int) $details->component1)->toBe(4);
});

it('leaves the double star details out for other objects and asks for the visibility when the scale changes', function () {
    mcpObject('M 65');
    mcpObject('STF 2382', 'DS');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '23:00', 'description' => 'Seen.', 'visibility' => 4, 'component1_color' => 'red'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('warnings.0', 'component1_color only apply to double stars and were left out.')->etc());
    $observation = Observation::query()->where('observer_username', $user->username)->sole();
    expect(DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->value('component1'))->toBeNull();

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'object' => 'STF 2382'])->assertHasErrors(['different visibility scales']);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'object' => 'STF 2382', 'visibility' => 1])->assertOk();
    expect($observation->fresh()->target_name)->toBe('STF 2382');
});

/** The names find-objects gives for the criteria, in its order. */
function mcpFound(array $criteria): array
{
    $names = null;
    DeepskyLogServer::tool(FindObjects::class, $criteria)->assertOk()
        ->assertStructuredContent(function ($json) use (&$names) {
            $names = array_column($json->toArray()['objects'], 'name');
            $json->where('total', count($names))->etc();
        });

    return $names;
}

it('finds objects by type, constellation, magnitude, size and separation', function () {
    DB::table('constellations')->insertOrIgnore(['id' => 'LYR', 'name' => 'Lyra']);
    mcpObject('Tst 1', attributes: ['mag' => 9.0]);
    mcpObject('Tst 2', attributes: ['mag' => 13.0, 'diam1' => 60.0, 'diam2' => 30.0]);
    // the major axis in diam2, and no magnitude
    mcpObject('Tst 3', attributes: ['mag' => 99.9, 'diam1' => 60.0, 'diam2' => 1200.0, 'con' => 'LYR']);
    mcpObject('Tst 4', 'DS', ['mag' => 5.0, 'subr' => 6.0, 'diam1' => 20.0, 'diam2' => 0]);
    mcpObject('Tst 5', 'NONEX');
    Sanctum::actingAs(mcpObserver(), ['read']);

    expect(mcpFound(['sort' => 'name']))->toBe(['Tst 1', 'Tst 2', 'Tst 3', 'Tst 4'])
        ->and(mcpFound(['types' => ['galaxies'], 'sort' => 'magnitude']))->toBe(['Tst 1', 'Tst 2', 'Tst 3'])
        ->and(mcpFound(['constellations' => ['lyra']]))->toBe(['Tst 3'])
        ->and(mcpFound(['constellations' => ['LEO'], 'types' => ['galaxies'], 'magnitude_max' => 10]))->toBe(['Tst 1'])
        ->and(mcpFound(['magnitude_min' => 10]))->toBe(['Tst 2'])
        ->and(mcpFound(['size_min_arcmin' => 5, 'sort' => 'size']))->toBe(['Tst 3', 'Tst 1'])
        ->and(mcpFound(['size_max_arcmin' => 5]))->toBe(['Tst 2'])
        ->and(mcpFound(['separation_min' => 10, 'separation_max' => 30]))->toBe(['Tst 4'])
        ->and(mcpFound(['separation_min' => 30]))->toBe([]);

    DeepskyLogServer::tool(FindObjects::class, ['sort' => 'name', 'limit' => 1, 'offset' => 1])
        ->assertStructuredContent(fn ($json) => $json->where('total', 4)->where('returned', 1)->where('objects.0.name', 'Tst 2')->etc());
    DeepskyLogServer::tool(FindObjects::class, ['constellations' => ['Nowhere']])->assertHasErrors(['Unknown constellation: Nowhere']);
    DeepskyLogServer::tool(FindObjects::class, ['catalog' => 'Nothing'])->assertHasErrors();
});

it('finds the objects of a catalogue the observer has not seen or drawn', function () {
    foreach (['Tst 1', 'Tst 2', 'Tst 3', 'Oth 1'] as $name) {
        mcpObject($name);
    }
    $user = mcpObserver();
    mcpObservation($user, 'Tst 1', ['has_drawing' => true]);
    mcpObservation($user, 'Tst 2');
    mcpObservation($user, 'Tst 3', visibility: 7);
    // another observer's observation counts for nothing
    mcpObservation(User::factory()->create(), 'Tst 3', ['has_drawing' => true]);
    Sanctum::actingAs($user, ['read']);

    expect(mcpFound(['catalog' => 'tst', 'seen' => 'unseen']))->toBe(['Tst 3'])
        ->and(mcpFound(['catalog' => 'Tst', 'seen' => 'seen', 'sort' => 'name']))->toBe(['Tst 1', 'Tst 2'])
        ->and(mcpFound(['catalog' => 'Tst', 'seen' => 'undrawn', 'sort' => 'name']))->toBe(['Tst 2', 'Tst 3']);

    $private = ObservingList::createWithObjects(User::factory()->create(), 'Private', ['Tst 1']);
    DeepskyLogServer::tool(FindObjects::class, ['list_id' => $private->id])->assertHasErrors();
});

it('finds only what the telescope shows, as get-object calculates it', function () {
    mcpObject('Tst 1', attributes: ['mag' => 9.0, 'diam1' => 120.0, 'diam2' => 60.0]);
    mcpObject('Tst 2', attributes: ['mag' => 17.0, 'diam1' => 120.0, 'diam2' => 60.0]);
    mcpObject('Tst 3', attributes: ['mag' => 99.9]);
    mcpObject('Tst 4', attributes: ['decl' => -80.0]);
    mcpObject('Tst 5', 'DS', ['mag' => 5.0, 'subr' => 6.0, 'diam1' => 20.0, 'diam2' => 0]);
    mcpObject('Tst 6', 'DS', ['mag' => 5.0, 'subr' => 6.0, 'diam1' => 0.1, 'diam2' => 0]);
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);

    expect(mcpFound(['visible' => 'easy', 'sort' => 'contrast_reserve']))->toBe(['Tst 1', 'Tst 5']);
    $reserve = null;
    DeepskyLogServer::tool(FindObjects::class, ['visible' => 'difficult', 'types' => ['galaxies']])
        ->assertStructuredContent(function ($json) use (&$reserve) {
            $reserve = $json->toArray()['objects'][0]['contrast_reserve'];
            $json->where('total', 1)->where('note', fn ($note) => str_starts_with($note, '1 other'))->etc();
        });
    DeepskyLogServer::tool(GetObject::class, ['name' => 'Tst 1'])
        ->assertStructuredContent(fn ($json) => $json->where('visibility.contrast_reserve', $reserve)->etc());

    $other = InstrumentFactory::new()->create(['observer' => 'somebody']);
    DeepskyLogServer::tool(FindObjects::class, ['instrument_id' => $other->id])->assertHasErrors();
    Sanctum::actingAs(User::factory()->create(), ['read']);
    DeepskyLogServer::tool(FindObjects::class, ['visible' => 'easy'])->assertHasErrors();
    DeepskyLogServer::tool(FindObjects::class, [])->assertOk();
});

it('finds the objects well placed in a month', function () {
    // Leo transits at midnight in March, and is near the Sun in September
    mcpObject('Tst 1');
    mcpObject('Tst 2', attributes: ['ra' => 23.3]);
    Sanctum::actingAs(mcpObserver(), ['read']);

    expect(mcpFound(['well_placed_month' => 3]))->toBe(['Tst 1'])
        ->and(mcpFound(['well_placed_month' => 9]))->toBe(['Tst 2']);
});

it('adds and removes objects of a list and sets notes and times', function () {
    foreach (['Tst 1', 'Tst 2', 'Tst 3', 'Tst 4'] as $name) {
        mcpObject($name);
    }
    $user = mcpObserver();
    $list = ObservingList::createWithObjects($user, 'Leo', ['Tst 1', 'Tst 2', 'Tst 3'], details: ['Tst 1' => ['note' => 'Keep me']]);
    // a name DeepskyLog no longer knows can still be removed
    $list->items()->create(['object_name' => 'Gone 9', 'source_mode' => 'manual', 'added_by_user_id' => $user->id]);
    Sanctum::actingAs($user, ['read', 'write']);

    DeepskyLogServer::tool(EditObservingListObjects::class, [
        'id'      => $list->id,
        'add'     => ['tst4', 'Tst 1', 'Nothing 1'],
        'remove'  => ['TST 2', 'gone 9', 'Tst 77'],
        'changes' => [
            ['object' => 'Tst 3', 'note' => 'Near <b>Regulus</b>', 'time' => '01:30'],
            ['object' => 'Tst 1', 'note' => null, 'time' => null],
        ],
        'night' => '2026-03-14',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json->where('objects_in_list', 3)
        ->where('added', ['Tst 4'])->where('already_in_list', ['Tst 1'])->where('unknown_names', ['Nothing 1'])
        ->where('removed', ['Tst 2', 'Gone 9'])->where('not_in_list', ['Tst 77'])
        ->where('changed.0', ['object' => 'Tst 3', 'note' => 'Near Regulus', 'time' => '2026-03-15 01:30'])->etc());

    $list->refresh();
    $items = $list->items()->orderBy('sort_order')->get()->keyBy('object_name');
    expect($items->keys()->all())->toBe(['Tst 1', 'Tst 3', 'Tst 4'])
        ->and($items['Tst 1']->item_description)->toBe('Keep me')
        ->and($items['Tst 3']->planned_at->format('Y-m-d H:i'))->toBe('2026-03-15 00:30')
        ->and($list->planned_night->toDateString())->toBe('2026-03-14');

    // empty texts remove
    DeepskyLogServer::tool(EditObservingListObjects::class, ['id' => $list->id, 'changes' => [['object' => 'Tst 3', 'note' => '', 'time' => '']]])->assertOk();
    $item = $list->items()->where('object_name', 'Tst 3')->first();
    expect($item->item_description)->toBeNull()->and($item->planned_at)->toBeNull();
});

it('edits and plans no list the observer may not change', function () {
    mcpObject('Tst 1');
    $owner   = mcpObserver();
    $public  = ObservingList::createWithObjects($owner, 'Public', ['Tst 1'], public: true);
    $private = ObservingList::createWithObjects($owner, 'Private', ['Tst 1']);
    $user    = mcpObserver();
    $own     = ObservingList::createWithObjects($user, 'Own', ['Tst 1']);

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertRegistered(PlanObservingList::class)
        ->assertNotRegistered(EditObservingListObjects::class)->assertNotRegistered(SaveObservingListTimes::class);
    DeepskyLogServer::tool(EditObservingListObjects::class, ['id' => $own->id, 'remove' => ['Tst 1']])->assertHasErrors();
    DeepskyLogServer::tool(SaveObservingListTimes::class, ['id' => $own->id, 'night' => '2026-03-14'])->assertHasErrors();
    DeepskyLogServer::tool(PlanObservingList::class, ['id' => $private->id, 'night' => '2026-03-14'])->assertHasErrors();

    Sanctum::actingAs($user, ['read', 'write']);
    foreach ([$public, $private] as $list) {
        DeepskyLogServer::tool(EditObservingListObjects::class, ['id' => $list->id, 'remove' => ['Tst 1']])->assertHasErrors();
        DeepskyLogServer::tool(SaveObservingListTimes::class, ['id' => $list->id, 'night' => '2026-03-14'])->assertHasErrors();
        DeepskyLogServer::tool(SaveObservingListTimes::class, ['id' => $list->id, 'clear' => true])->assertHasErrors();
    }
    DeepskyLogServer::tool(EditObservingListObjects::class, ['id' => $own->id])->assertHasErrors();
    DeepskyLogServer::tool(PlanObservingList::class, ['id' => $own->id, 'location_id' => $owner->stdlocation])->assertHasErrors();
    expect($public->items()->count())->toBe(1)->and($own->items()->count())->toBe(1)->and($own->hasPlannedTimes())->toBeFalse();

    // the schedule of a public list of another observer as a list of one's own
    DeepskyLogServer::tool(SaveObservingListTimes::class, ['id' => $public->id, 'night' => '2026-03-14', 'as_new_list' => true, 'new_list_name' => 'Mine now'])
        ->assertOk()->assertStructuredContent(fn ($json) => $json->where('name', 'Mine now')->where('new_list', true)->etc());
    $mine = ObservingList::where('owner_user_id', $user->id)->where('name', 'Mine now')->firstOrFail();
    expect($mine->hasPlannedTimes())->toBeTrue()->and((bool) $mine->public)->toBeFalse()->and($public->hasPlannedTimes())->toBeFalse();
});

it('proposes the times of a list and saves the same ones', function () {
    mcpObject('Tst 1');
    mcpObject('Tst 2', attributes: ['ra' => 12.5]);
    mcpObject('Tst 3', attributes: ['decl' => -80.0]);
    mcpObject('Tst 4', attributes: ['ra' => 10.0]);
    $user = mcpObserver();
    mcpObservation($user, 'Tst 4');
    $list = ObservingList::createWithObjects($user, 'Leo', ['Tst 3', 'Tst 2', 'Tst 1', 'Tst 4']);
    Sanctum::actingAs($user, ['read', 'write']);
    $answers = ['id' => $list->id, 'night' => '2026-03-14', 'from' => '22:00', 'until' => '01:00', 'skip_seen' => true];

    $schedule = null;
    DeepskyLogServer::tool(PlanObservingList::class, $answers)->assertOk()
        ->assertStructuredContent(function ($json) use (&$schedule) {
            $schedule = $json->toArray()['schedule'];
            $json->where('saved', false)->where('from', '2026-03-14 22:00')->where('until', '2026-03-15 01:00')
                ->where('objects_with_time', 2)
                ->where('without_time', fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['reason'] => $row['objects']])->all()
                    === ['not high enough in these hours' => ['Tst 3'], 'already seen' => ['Tst 4']])->etc();
        });
    expect($list->hasPlannedTimes())->toBeFalse()->and(array_column($schedule, 'name'))->toEqualCanonicalizing(['Tst 1', 'Tst 2']);

    DeepskyLogServer::tool(SaveObservingListTimes::class, $answers)->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('saved', true)->where('schedule', fn ($saved) => collect($saved)->toArray() === $schedule)->etc());
    $list->refresh();
    $items = $list->items()->whereNotNull('planned_at')->orderBy('sort_order')->get();
    expect($items->map(fn ($item) => [$item->planned_at->timezone('Europe/Brussels')->format('H:i'), $item->object_name])->all())
        ->toBe(array_map(fn ($row) => [$row['time'], $row['name']], $schedule))
        ->and($list->planned_night->toDateString())->toBe('2026-03-14')
        ->and((int) $list->planned_location_id)->toBe((int) $user->stdlocation);

    DeepskyLogServer::tool(SaveObservingListTimes::class, ['id' => $list->id, 'clear' => true])
        ->assertStructuredContent(fn ($json) => $json->where('times_removed', 2)->etc());
    expect($list->hasPlannedTimes())->toBeFalse();
});

it('takes the coming night as tonight in the morning, and the running one after midnight', function (string $now, string $night) {
    mcpObject('Tst 1');
    $user = mcpObserver();
    $list = ObservingList::createWithObjects($user, 'Leo', ['Tst 1']);
    Sanctum::actingAs($user, ['read']);
    $this->travelTo(Carbon\Carbon::parse($now, 'Europe/Brussels'));

    DeepskyLogServer::tool(PlanObservingList::class, ['id' => $list->id])->assertStructuredContent(fn ($json) => $json->where('night', $night)->etc());
    DeepskyLogServer::tool(GetTonightsBest::class)->assertStructuredContent(fn ($json) => $json->where('night', $night)->etc());
})->with([['2026-03-14 10:00', '2026-03-14'], ['2026-03-14 15:00', '2026-03-14'], ['2026-03-15 02:00', '2026-03-14']]);

/** Fakes Open-Meteo: clear at latitude 50.0, overcast elsewhere. */
function mcpForecast(): void
{
    config(['services.open_meteo.enabled' => true]);
    $start = Carbon\Carbon::parse('2026-11-08 00:00', 'UTC')->getTimestamp();
    $time  = array_map(fn (int $i) => $start + 3600 * $i, range(0, 7 * 24 - 1));
    $hours = fn (int $value) => array_fill(0, count($time), $value);
    Http::fake(['api.open-meteo.com/*' => function ($request) use ($time, $hours) {
        $cover = round((float) $request['latitude'], 1) === 50.0 ? 0 : 100;

        return Http::response(['hourly' => [
            'time'             => $time, 'cloud_cover' => $hours($cover), 'cloud_cover_low' => $hours($cover), 'cloud_cover_mid' => $hours(0),
            'cloud_cover_high' => $hours(0), 'relative_humidity_2m' => $hours(70), 'wind_speed_10m' => $hours(10),
        ]]);
    }]);
}

it('ranks the observer\'s own sites for a night', function () {
    $this->travelTo(Carbon\Carbon::parse('2026-11-09 10:00', 'Europe/Brussels'));
    mcpForecast();
    $user = mcpObserver();
    $site = fn (User $owner, string $name, float $latitude) => LocationFactory::new()->create(['user_id' => $owner->id, 'observer' => $owner->username, 'name' => $name,
        'latitude'                                                                                       => $latitude, 'longitude' => 5.0, 'skyBackground' => 21.5, 'timezone' => 'Europe/Brussels', 'active' => true]);
    $dark = $site($user, 'Ardennes', 50.0);
    $site(User::factory()->create(), 'Not mine', 50.0);
    $site($user, 'Provence', 43.9);
    Sanctum::actingAs($user, ['read']);

    DeepskyLogServer::tool(FindBestSite::class)->assertOk()->assertStructuredContent(fn ($json) => $json
        ->where('night', '2026-11-09')->has('ranking', 2)->has('nights', 5)
        ->where('sites_further_away', 1)->where('ranking.0.location_id', $dark->id)->where('ranking.0.score', fn ($score) => $score > 50)
        ->where('ranking.1.name', 'Backyard')->where('ranking.1.score', 0)
        ->where('nights.1.best_site', 'Ardennes')->missing('no_forecast_yet')->etc());
    DeepskyLogServer::tool(FindBestSite::class, ['radius_km' => 20000])->assertStructuredContent(fn ($json) => $json->has('ranking', 3)->missing('sites_further_away')->etc());
    DeepskyLogServer::tool(FindBestSite::class, ['radius_km' => 20])->assertStructuredContent(fn ($json) => $json->has('ranking', 1)->where('ranking.0.name', 'Backyard')->where('nights.0.score', 0)->missing('nights.0.best_site')->etc());
    DeepskyLogServer::tool(FindBestSite::class, ['night' => '2026-12-24'])->assertHasErrors(['2026-11-09 to 2026-11-13']);

    Sanctum::actingAs(User::factory()->create(), ['read']);
    DeepskyLogServer::tool(FindBestSite::class)->assertHasErrors();
    config(['services.open_meteo.enabled' => false]);
    DeepskyLogServer::tool(FindBestSite::class)->assertHasErrors();
});

it('serves its skills to a client that loads them, naming only tools that exist', function () {
    $token = User::factory()->create()->createToken('test', ['read', 'write'])->plainTextToken;
    $call  = function (string $method, array $params = []) use ($token) {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
            'io.modelcontextprotocol/clientInfo'         => ['name' => 'test', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ];

        return $this->withToken($token)->withHeaders(array_filter(['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method, 'Mcp-Name' => $params['uri'] ?? null]))
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk()->json('result');
    };

    expect($call('server/discover')['capabilities']['extensions'])->toHaveKey('io.modelcontextprotocol/skills');
    $skills = $call('skills/list')['skills'];
    expect(array_column(array_column($skills, 'frontmatter'), 'name'))->toBe(['plan-a-night', 'log-my-notes']);

    $tools = array_column($call('tools/list')['tools'], 'name');
    foreach ($skills as $skill) {
        $text = $call('resources/read', ['uri' => $skill['uri']])['contents'][0]['text'];
        expect($skill['resources'][0]['digest'])->toBe('sha256:' . hash('sha256', $text));
        preg_match_all('/`((?:get|list|find|search|plan|save|create|update|edit)-[a-z-]+)`/', $text, $matches);
        expect($matches[1])->not->toBeEmpty()->and(array_diff($matches[1], $tools))->toBe([]);
    }
});

function mcpSolarSystem(): void
{
    DB::table('planets')->insertOrIgnore([
        ['id' => 1, 'name' => 'Sun', 'slug' => 'sun', 'body_type' => 'star'],
        ['id' => 6, 'name' => 'Jupiter', 'slug' => 'jupiter', 'body_type' => 'planet'],
        ['id' => 4, 'name' => 'Earth', 'slug' => 'earth', 'body_type' => 'planet'],
    ]);
    DB::table('moons')->insertOrIgnore([
        ['id' => 1, 'name' => 'Moon', 'slug' => 'moon', 'planet_id' => 4, 'body_type' => 'moon'],
        ['id' => 2, 'name' => 'Io', 'slug' => 'io', 'planet_id' => 6, 'body_type' => 'moon'],
    ]);
    foreach ([['Sun', 'planets', 1, 'star'], ['Jupiter', 'planets', 6, 'planet'], ['Moon', 'moons', 1, 'moon'], ['Io', 'moons', 2, 'moon'], ['Halley', 'lunar_features', 999, 'crater']] as [$name, $table, $key, $type]) {
        DB::table('search_index')->insert(['name' => $name, 'source_table' => $table, 'source_pk' => (string) $key, 'display_name' => $name, 'source_type' => $type]);
    }
}

/** The structured content of a tool's answer. */
function mcpContent(string $tool, array $arguments): array
{
    $content = [];
    DeepskyLogServer::tool($tool, $arguments)->assertOk()->assertStructuredContent(function ($json) use (&$content) {
        $content = $json->toArray();
        $json->etc();
    });

    return $content;
}

it('tells when a planet is up in a night and what its moons do', function () {
    mcpSolarSystem();
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);
    mcpObservation($user, 'Jupiter', ['target_type' => 'planet', 'target_table' => 'planets', 'target_key' => 'jupiter'], null);

    $jupiter = mcpContent(GetSolarSystemObject::class, ['name' => 'jupiter', 'night' => '2026-12-23']);
    expect($jupiter)->toMatchArray(['name' => 'Jupiter', 'kind' => 'planet', 'well_placed' => true, 'direction' => 'S'])
        ->and($jupiter['my_observations']['count'])->toBe(1)
        ->and($jupiter['magnitude'])->toBeLessThan(-1.5)
        ->and(array_column($jupiter['events'], 'event'))->toContain('The shadow of Io appears on Jupiter', 'The shadow of Ganymede appears on Jupiter');

    // the same highest moment as the page of Jupiter and Saturn
    $page = App\Services\Planets\PlanetMoonEvents::nightAt($user->standardLocation, '2026-12-23', 'Europe/Brussels')['planets']['jupiter'];
    expect(abs(Carbon\Carbon::parse($jupiter['best_time'], 'Europe/Brussels')->getTimestamp() - $page['best']))->toBeLessThanOrEqual(1200)
        ->and(abs($jupiter['altitude_deg'] - $page['best_altitude']))->toBeLessThanOrEqual(1);

    $io = mcpContent(GetSolarSystemObject::class, ['name' => 'Io', 'night' => '2026-12-23']);
    expect(array_column($io['events'], 'event'))->toBe(['The shadow of Io appears on Jupiter']);
});

it('leaves out the hours a planet is behind the local horizon', function () {
    mcpSolarSystem();
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);
    // trees of 80 degrees from the north through the east to the south
    $user->standardLocation->forceFill(['horizon' => array_map(fn (int $i) => $i * 15 <= 180 ? 80 : 0, range(0, 23))])->save();

    $jupiter = mcpContent(GetSolarSystemObject::class, ['name' => 'Jupiter', 'night' => '2026-12-23']);
    expect($jupiter['behind_local_horizon_part_of_the_time'])->toBeTrue()
        ->and($jupiter['well_placed_hours'][0]['from'])->toBeGreaterThan('2026-12-24 04:00');
});

it('gives the phase of the Moon and refuses names it does not cover', function () {
    mcpSolarSystem();
    Sanctum::actingAs(mcpObserver(), ['read']);

    $moon = mcpContent(GetSolarSystemObject::class, ['name' => 'the Moon', 'night' => '2026-12-23']);
    expect($moon)->toMatchArray(['name' => 'Moon', 'phase' => 'Full Moon', 'illuminated_percent' => 100]);

    DeepskyLogServer::tool(GetSolarSystemObject::class, ['name' => 'Sun'])->assertHasErrors(['does not cover']);
    // the comet, not the crater Halley
    DeepskyLogServer::tool(GetSolarSystemObject::class, ['name' => '1P/Halley'])->assertHasErrors(['No planet, moon, comet']);
});

it('lists the events seen from the location and calculates eclipses further ahead', function () {
    $this->travelTo('2026-12-23 12:00:00');
    Sanctum::actingAs(mcpObserver(), ['read']);
    $item = fn (string $key, array $attributes) => NewsItem::create($attributes + ['event_key' => $key, 'published_at' => now()->subDay(), 'expires_at' => now()->addMonth()]);
    $item('meteor_shower:quadrantids', ['kind' => 'meteor_shower', 'event_at' => '2027-01-04 03:34:00', 'data' => ['shower' => 'quadrantids', 'zhr' => 80, 'moon_illumination' => 0.2]]);
    // an hour in the afternoon in Belgium
    $item('double_shadow_transit:x', ['kind' => 'double_shadow_transit', 'event_at' => '2026-12-29 14:07:00', 'data' => ['moons' => ['io', 'europa'], 'planet' => 'jupiter', 'start' => strtotime('2026-12-29 14:07 UTC'), 'end' => strtotime('2026-12-29 15:07 UTC')]]);
    $item('nova:x', ['kind' => 'nova', 'event_at' => now()->subDay(), 'data' => ['name' => 'V1 Cas', 'magnitude' => 6.1, 'band' => 'Vis.']]);

    $events = mcpContent(ListSkyEvents::class, []);
    expect(array_column($events['events'], 'kind'))->toBe(['meteor_shower'])
        ->and($events['left_out_not_visible'])->toBe(1)
        ->and($events['bright_now'][0]['title'])->toContain('V1 Cas');
    expect(mcpContent(ListSkyEvents::class, ['not_visible' => true])['count'])->toBe(2);

    $eclipses = mcpContent(ListSkyEvents::class, ['until' => '2028-12-31', 'kinds' => ['solar_eclipse', 'lunar_eclipse']]);
    $byDate   = array_column($eclipses['events'], null, 'date');
    expect($byDate['2027-08-02']['here'])->toMatchArray(['eclipse_type' => 'partial'])
        // each its own circumstances, not those cached for the eclipse before
        ->and($byDate['2028-01-26']['here']['maximum'])->toStartWith('2028-01-26')
        ->and($byDate['2028-12-31']['here']['phases'])->toHaveCount(7)
        // only the end of the penumbral part is above the horizon
        ->and($byDate)->not->toHaveKey('2028-07-06');

    // an administrator hid it
    $item('solar_eclipse:2027-08-02', ['kind' => 'solar_eclipse', 'event_at' => '2027-08-02 10:07:00', 'data' => ['type' => 'total'], 'hidden' => true]);
    expect(array_column(mcpContent(ListSkyEvents::class, ['until' => '2028-12-31', 'kinds' => ['solar_eclipse']])['events'], 'date'))->not->toContain('2027-08-02');

    DeepskyLogServer::tool(ListSkyEvents::class, ['until' => '2036-01-01'])->assertHasErrors(['too long']);
});

/** An observer with a 80 mm refractor next to the 250 mm standard telescope, and two eyepieces. */
function mcpEquippedObserver(): array
{
    $user  = mcpObserver();
    $small = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Refractor', 'aperture_mm' => 80, 'focal_length_mm' => 480, 'active' => true]);
    foreach ([32, 10] as $focalLength) {
        EyepieceFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => $focalLength . ' mm', 'focal_length_mm' => $focalLength, 'apparentFOV' => 60, 'active' => true]);
    }

    return [$user, $small];
}

it('suggests unseen objects from those the same observers saw', function () {
    foreach (['Tst 1', 'Tst 2', 'Tst 3', 'Tst 4', 'Tst 5'] as $name) {
        mcpObject($name);
    }
    foreach (range(1, 3) as $i) {
        $other = User::factory()->create();
        foreach (['Tst 1', 'Tst 2', 'Tst 3', 'Tst 4', 'Tst 5'] as $name) {
            mcpObservation($other, $name);
        }
    }
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(GetNextForYou::class)->assertHasErrors();

    AlsoSeenObjects::rebuild();
    foreach (['Tst 1', 'Tst 2', 'Tst 3'] as $name) {
        mcpObservation($user, $name);
    }
    // the sync queue calculates the missing contrast reserves during the first call
    mcpContent(GetNextForYou::class, []);
    $next = mcpContent(GetNextForYou::class, ['limit' => 1]);
    expect($next)->toMatchArray(['total' => 2, 'based_on_seen' => 3])
        ->and($next['objects'])->toHaveCount(1)
        ->and($next['objects'][0]['because'])->toEqualCanonicalizing(['Tst 1', 'Tst 2', 'Tst 3']);

    // in Leo: March, not September
    expect(mcpContent(GetNextForYou::class, ['well_placed_month' => 3])['total'])->toBe(2)
        ->and(mcpContent(GetNextForYou::class, ['well_placed_month' => 9])['total'])->toBe(0);
});

it('finds the seen objects worth revisiting with a larger telescope', function () {
    [$user, $small] = mcpEquippedObserver();
    foreach (['Tst 1', 'Tst 2', 'Tst 3'] as $name) {
        mcpObject($name, 'GALXY', ['mag' => 11.0, 'diam1' => 60, 'diam2' => 60]);
    }
    mcpObservation($user, 'Tst 1', ['instrument_id' => $small->id]);
    mcpObservation($user, 'Tst 2', ['instrument_id' => $small->id, 'has_drawing' => true]);
    mcpObservation($user, 'Tst 3', ['instrument_id' => $user->stdtelescope]);
    Sanctum::actingAs($user, ['read']);

    $all = mcpContent(GetObjectsToRevisit::class, []);
    expect(array_column($all['objects'], 'name'))->toEqualCanonicalizing(['Tst 1', 'Tst 2'])
        ->and($all['objects'][0]['gain'])->toBeGreaterThan(0)
        ->and((float) $all['objects'][0]['largest_aperture_mm'])->toBe(80.0)
        ->and(array_column(mcpContent(GetObjectsToRevisit::class, ['reason' => 'never_drawn'])['objects'], 'name'))->toBe(['Tst 1'])
        ->and(mcpContent(GetObjectsToRevisit::class, ['well_placed_month' => 9])['total'])->toBe(0);

    // equipment and locations of others are refused, not replaced by the standard ones
    $other = mcpObserver();
    DeepskyLogServer::tool(GetObjectsToRevisit::class, ['instrument_id' => $other->stdtelescope])->assertHasErrors();
    DeepskyLogServer::tool(GetObjectsToRevisit::class, ['location_id' => $other->stdlocation])->assertHasErrors();
});

it('tells what equipment the observer has or thinks of buying would add', function () {
    [$user, $small] = mcpEquippedObserver();
    mcpObject('Tst 1', 'GALXY', ['mag' => 8.0, 'diam1' => 300, 'diam2' => 300]);
    mcpObject('Tst 2', 'GALXY', ['mag' => 13.6, 'diam1' => 60, 'diam2' => 60]);
    mcpObject('Tst 3', 'GALXY', ['mag' => 13.6, 'diam1' => 60, 'diam2' => 60]);
    mcpObservation($user, 'Tst 3');
    Sanctum::actingAs($user, ['read']);

    $planned = ['planned_telescope' => ['aperture_mm' => 600, 'focal_length_mm' => 2400]];
    $gain    = mcpContent(GetEquipmentGain::class, $planned);
    expect($gain)->toMatchArray(['newly_visible' => 2, 'not_seen_yet' => 1, 'by_type' => ['Galaxy' => 1]])
        ->and($gain['compared_with'])->toHaveCount(2)
        ->and(array_column($gain['objects'], 'name'))->toBe(['Tst 2'])
        ->and($gain['url'])->toContain('what-if?type=telescope&aperture=600&focal_length=2400');

    // against nothing it is everything the telescope shows
    expect(mcpContent(GetEquipmentGain::class, $planned + ['compare_instrument_ids' => []])['not_seen_yet'])->toBe(2);
    expect(mcpContent(GetEquipmentGain::class, ['instrument_id' => $small->id])['newly_visible'])->toBe(0);
    expect(mcpContent(GetEquipmentGain::class, ['planned_eyepiece' => ['focal_length_mm' => 6]]))->toHaveKeys(['used_with', 'newly_visible', 'url']);

    $other = mcpObserver();
    foreach ([
        [],
        $planned + ['instrument_id' => $small->id],
        $planned + ['compare_instrument_ids' => [$other->stdtelescope]],
        $planned + ['location_id' => $other->stdlocation],
        ['instrument_id' => $other->stdtelescope],
        ['planned_eyepiece' => ['focal_length_mm' => 6, 'instrument_id' => $other->stdtelescope]],
        ['planned_eyepiece' => ['focal_length_mm' => 6], 'compare_instrument_ids' => [$small->id]],
        ['planned_telescope' => ['focal_length_mm' => 2400]],
    ] as $arguments) {
        DeepskyLogServer::tool(GetEquipmentGain::class, $arguments)->assertHasErrors();
    }
});

it('finds the eyepieces a telescope is missing', function () {
    [$user, $small] = mcpEquippedObserver();
    mcpObject('Tst 1', 'GALXY', ['mag' => 8.0, 'diam1' => 300, 'diam2' => 300]);
    Sanctum::actingAs($user, ['read']);

    // 480 mm f/6 with 32 and 10 mm: 15x (4.0 degrees, a wide 2" eyepiece gives 5.1) and 48x
    $gaps = mcpContent(GetEyepieceGaps::class, ['instrument_id' => $small->id]);
    expect(array_column($gaps['ladder'], 'magnification'))->toBe([15, 48])
        ->and($gaps['ladder'][0]['given_by'])->toBe(['32 mm'])
        ->and(array_column($gaps['gaps'], 'kind'))->toBe(['low', 'between', 'between', 'high'])
        ->and($gaps['gaps'][0])->toMatchArray(['widest_field_deg' => 4.0, 'lowest_magnification' => 15])
        ->and($gaps['gaps'][1])->toMatchArray(['from_magnification' => 15, 'to_magnification' => 48])
        ->and($gaps['highest_useful_magnification'])->toBe(114)
        ->and($gaps)->not->toHaveKey('note');
    foreach ($gaps['gaps'] as $gap) {
        foreach ($gap['suggested_eyepieces'] as $eyepiece) {
            expect($eyepiece)->toHaveKeys(['focal_length_mm', 'magnification', 'exit_pupil_mm', 'true_field_deg', 'new_objects'])
                ->and($eyepiece['url'])->toContain('what-if-eyepiece?focal_length=');
        }
    }

    // only the eyepieces of a set
    $set = InstrumentSetFactory::new()->create(['user_id' => $user->id, 'name' => 'Travel kit']);
    $set->eyepieces()->attach(App\Models\Eyepiece::where('user_id', $user->id)->where('focal_length_mm', 32)->value('id'));
    $travel = mcpContent(GetEyepieceGaps::class, ['instrument_id' => $small->id, 'instrument_set_id' => $set->id]);
    expect($travel['instrument_set'])->toBe('Travel kit')
        ->and(array_column($travel['ladder'], 'magnification'))->toBe([15]);

    $other    = mcpObserver();
    $otherSet = InstrumentSetFactory::new()->create(['user_id' => $other->id, 'name' => 'Not mine']);
    $small->forceFill(['fixedMagnification' => 10])->save();
    foreach ([
        ['instrument_id' => $small->id],
        ['instrument_id' => $other->stdtelescope],
        ['instrument_set_id' => $otherSet->id],
        ['location_id' => $other->stdlocation],
    ] as $arguments) {
        DeepskyLogServer::tool(GetEyepieceGaps::class, $arguments)->assertHasErrors();
    }
});

it('gives the eyepiece gaps while their objects are still being counted', function () {
    [$user, $small] = mcpEquippedObserver();
    Sanctum::actingAs($user, ['read']);
    // no calculations left this hour: the gaps come without numbers
    foreach (range(1, App\Mcp\Support\McpSuggestions::MAX_PER_HOUR) as $i) {
        RateLimiter::hit('mcp-calculations:' . $user->id, 3600);
    }
    $gaps = mcpContent(GetEyepieceGaps::class, ['instrument_id' => $small->id]);
    expect($gaps['gaps'])->not->toBeEmpty()
        ->and($gaps['gaps'][0]['suggested_eyepieces'][0])->not->toHaveKey('new_objects')
        ->and($gaps['note'])->toContain('could not be counted');
});

it('says when a result is still being calculated, and limits the calculations', function () {
    [$user] = mcpEquippedObserver();
    Sanctum::actingAs($user, ['read']);
    Queue::fake();
    // the wait for the worker is not worth its seconds here
    $gain = App\Services\EquipmentGain::for($user, 'planned', 0, null, null, ['aperture' => 600]);
    expect(App\Mcp\Support\McpSuggestions::result($gain, $user, 0.0))->toBeInstanceOf(Laravel\Mcp\ResponseFactory::class);
    App\Mcp\Support\McpSuggestions::result($gain, $user, 0.0);
    Queue::assertPushed(App\Jobs\ComputeEquipmentGain::class, 1);

    foreach (range(1, App\Mcp\Support\McpSuggestions::MAX_PER_HOUR) as $i) {
        RateLimiter::hit('mcp-calculations:' . $user->id, 3600);
    }
    DeepskyLogServer::tool(GetEquipmentGain::class, ['planned_telescope' => ['aperture_mm' => 500]])->assertHasErrors();
});

it('reads how other observers saw an object', function () {
    mcpObject('Tst 1');
    $user  = mcpObserver();
    $anna  = mcpObserver();
    $bert  = mcpObserver();
    $small = InstrumentFactory::new()->create(['user_id' => $bert->id, 'observer' => $bert->username, 'name' => 'Refractor', 'aperture_mm' => 80, 'focal_length_mm' => 480]);
    DB::table('locations')->where('id', $anna->stdlocation)->update(['name' => 'Secret site', 'country' => 'Belgium', 'hidden' => false]);
    DB::table('locations')->where('id', $bert->stdlocation)->update(['name' => 'Secret site', 'country' => 'Belgium', 'hidden' => true]);
    $with = fn (User $observer, array $more = []) => $more + ['instrument_id' => $observer->stdtelescope, 'location_id' => $observer->stdlocation, 'language' => 'en'];

    mcpObservation($user, 'Tst 1', $with($user));
    mcpObservation($anna, 'Tst 1', $with($anna, ['observed_on' => '2025-01-01', 'description' => str_repeat('A long look at the arms. ', 100)]));
    mcpObservation($anna, 'Tst 1', $with($anna, ['language' => 'nl', 'has_drawing' => true, 'description' => '<p>Bright core, &amp; a dust lane &lt; 1\', mail anna.b@example.org</p>']));
    mcpObservation($bert, 'Tst 1', $with($bert, ['observed_on' => '2025-06-01', 'instrument_id' => $small->id]), 7);
    mcpObservation($bert, 'Tst 1', $with($bert, ['observed_on' => '2026-06-01', 'description' => '']));
    Sanctum::actingAs($user, ['read']);

    // one per observer, the newest with a description, never the observer's own
    $others = mcpContent(ListObjectObservations::class, ['object' => 'tst 1']);
    expect($others)->toMatchArray(['object' => 'Tst 1', 'total_observations' => 4, 'observers' => 2, 'drawings' => 1, 'matching' => 2, 'by_language' => ['en' => 3, 'nl' => 1]])
        ->and(array_column($others['by_aperture'], 'observations'))->toBe([1, 3])
        ->and(array_column($others['observations'], 'date'))->toBe(['2026-03-01', '2025-06-01'])
        ->and($others['observations'][0])->toMatchArray([
            'observer' => $anna->name, 'country' => 'Belgium', 'drawing' => true, 'description' => 'Bright core, & a dust lane < 1\', mail [e-mail address]',
        ])
        ->and($others['observations'][0]['url'])->toContain($anna->slug)
        ->and((float) $others['observations'][0]['aperture_mm'])->toBe(250.0)
        ->and((float) $others['observations'][0]['magnification'])->toBe(120.0)
        ->and((float) $others['observations'][0]['sqm'])->toBe(21.0)
        // nothing of where a hidden location is, and of no location its name
        ->and($others['observations'][1])->not->toHaveKey('country')
        ->and(json_encode($others))->not->toContain('Secret site');

    $matching = fn (array $arguments) => array_column(mcpContent(ListObjectObservations::class, ['object' => 'Tst 1'] + $arguments)['observations'], 'date');
    expect($matching(['one_per_observer' => false]))->toBe(['2026-03-01', '2025-06-01', '2025-01-01'])
        ->and($matching(['one_per_observer' => false, 'include_without_description' => true]))->toHaveCount(4)
        ->and($matching(['one_per_observer' => false, 'limit' => 1, 'offset' => 1]))->toBe(['2025-06-01'])
        ->and($matching(['sort' => 'longest_description']))->toBe(['2025-01-01', '2025-06-01'])
        ->and($matching(['max_aperture_mm' => 100]))->toBe(['2025-06-01'])
        ->and($matching(['min_aperture_mm' => 200, 'language' => 'nl']))->toBe(['2026-03-01'])
        ->and($matching(['seen' => false]))->toBe(['2025-06-01'])
        ->and($matching(['with_drawing' => true]))->toBe(['2026-03-01'])
        ->and(mb_strlen(mcpContent(ListObjectObservations::class, ['object' => 'Tst 1', 'sort' => 'longest_description'])['observations'][0]['description']))->toBeLessThanOrEqual(1500);

    DeepskyLogServer::tool(ListObjectObservations::class, ['object' => 'Nothing 1'])->assertHasErrors();
    DeepskyLogServer::tool(ListObjectObservations::class, [])->assertHasErrors();
});

it('gives the object of the month', function () {
    $this->travelTo('2026-10-31 12:00');
    mcpObject('Tst 1');
    mcpObject('Tst 2');
    $user  = mcpObserver();
    $other = mcpObserver();
    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(GetObjectOfTheMonth::class)->assertHasErrors();

    $thread = fn (int $id, string $month, string $object, array $more = []) => App\Models\ObjectOfTheMonth::create($more + [
        'thread_id'  => $id, 'url' => 'https://www.astroforum.nl/threads/' . $id . '/', 'title' => 'Object van de Maand: ' . $object,
        'starts_on'  => $month . '-01', 'ends_on' => Carbon\Carbon::parse($month . '-01')->endOfMonth()->toDateString(),
        'candidates' => [], 'unresolved' => [], 'hidden' => false, 'confirmed_at' => now(),
        'objects'    => [['name' => $object, 'table' => 'objects', 'slug' => Str::slug($object), 'type' => 'deepsky', 'key' => $object, 'object_type' => 'GALXY']],
    ]);
    $thread(1, '2026-08', 'Tst 2');
    $thread(2, '2026-09', 'Tst 1');
    // not confirmed, hidden and to come: none of them is shown
    $thread(3, '2026-10', 'Tst 2', ['confirmed_at' => null]);
    $thread(4, '2026-10', 'Tst 2', ['hidden' => true]);
    $thread(5, '2026-11', 'Tst 2');
    mcpObservation($user, 'Tst 1', ['observed_on' => '2026-09-10']);
    mcpObservation($user, 'Tst 1', ['observed_on' => '2020-09-10']);
    mcpObservation($other, 'Tst 1', ['observed_on' => '2026-09-12', 'has_drawing' => true]);

    $latest = mcpContent(GetObjectOfTheMonth::class, []);
    expect($latest['object_of_the_month'])->toMatchArray(['title' => 'Tst 1', 'period' => 'September 2026', 'observers' => 2, 'discussion' => 'https://www.astroforum.nl/threads/2/'])
        ->and($latest['object_of_the_month']['objects'][0])->toMatchArray(['name' => 'Tst 1', 'observations' => 2, 'drawings' => 1, 'my_observations_in_time' => 1, 'my_observations_ever' => 2])
        ->and($latest)->toHaveKey('note')->not->toHaveKey('previous')
        ->and(mcpContent(GetObjectOfTheMonth::class, ['previous' => 5])['previous'])->toHaveCount(1)
        // on the 31st, a month of 30 days
        ->and(mcpContent(GetObjectOfTheMonth::class, ['month' => '2026-09'])['object_of_the_month']['title'])->toBe('Tst 1')
        ->and(mcpContent(GetObjectOfTheMonth::class, ['month' => '2026-08'])['object_of_the_month']['title'])->toBe('Tst 2');
    foreach (['2026-10', '2026-07', 'September'] as $month) {
        DeepskyLogServer::tool(GetObjectOfTheMonth::class, ['month' => $month])->assertHasErrors();
    }
});

it('makes a list with a time per object', function () {
    foreach (['Tst 1', 'Tst 2', 'Tst 3'] as $name) {
        mcpObject($name);
    }
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $list = ['name' => 'Tuesday', 'objects' => ['Tst 1', 'Tst 2', 'Tst 3'], 'night' => '2026-12-29'];

    $made = mcpContent(CreateObservingList::class, $list + ['times' => [
        ['object' => 'tst 1', 'time' => '22:15'], ['object' => 'Tst 2', 'time' => '01:30'], ['object' => 'Tst 9', 'time' => '02:00'],
    ]]);
    expect($made)->toMatchArray(['objects_added' => 3, 'objects_with_time' => 2, 'times_not_in_list' => ['Tst 9']])
        ->and($made['at_the_eyepiece'])->toContain('/eyepiece');
    $saved = App\Models\ObservingList::find($made['id']);
    // Brussels, in winter: an hour ahead of UT; after midnight is the morning after
    expect($saved->items()->orderBy('id')->get()->map(fn ($item) => $item->planned_at?->format('Y-m-d H:i'))->all())->toBe(['2026-12-29 21:15', '2026-12-30 00:30', null])
        ->and($saved->planned_night->toDateString())->toBe('2026-12-29')
        ->and((int) $saved->planned_location_id)->toBe((int) $user->stdlocation);

    // times need their night, and a location of the observer
    $times = ['times' => [['object' => 'Tst 1', 'time' => '22:15']]];
    DeepskyLogServer::tool(CreateObservingList::class, array_diff_key($list, ['night' => 1]) + $times)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservingList::class, $list + $times + ['location_id' => mcpObserver()->stdlocation])->assertHasErrors();
    expect($user->observingLists()->count())->toBe(1);
});

it('gives tonight\'s best for any of the observer\'s instruments and locations', function () {
    mcpObject('Tst 1', 'GALXY', ['mag' => 8.0, 'diam1' => 600, 'diam2' => 600]);
    [$user, $small] = mcpEquippedObserver();
    $away           = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Away', 'latitude' => 44.0, 'longitude' => 5.0, 'skyBackground' => 21.8, 'timezone' => 'Europe/Paris']);
    Sanctum::actingAs($user, ['read']);

    $best = mcpContent(GetTonightsBest::class, ['night' => '2026-03-14', 'instrument_id' => $small->id]);
    expect($best)->toMatchArray(['mode' => 'personal', 'instrument' => 'Refractor'])->not->toHaveKey('note')
        ->and(collect($best['objects'])->firstWhere('name', 'Tst 1')['contrast_reserve'])->toBeGreaterThan(0.1);
    // the standard telescope from another site
    expect(mcpContent(GetTonightsBest::class, ['night' => '2026-03-14', 'location_id' => $away->id]))->toMatchArray(['mode' => 'personal', 'instrument' => 'Dob', 'location' => 'Away']);

    DeepskyLogServer::tool(GetTonightsBest::class, ['instrument_id' => mcpObserver()->stdtelescope])->assertHasErrors();
    $user->forceFill(['stdtelescope' => null])->save();
    Sanctum::actingAs($user->fresh(), ['read']);
    expect(mcpContent(GetTonightsBest::class, ['night' => '2026-03-14']))->toHaveKey('note')->toMatchArray(['mode' => 'popular']);
});

it('looks up a list of names in one call', function () {
    mcpObject('M 65');
    mcpObject('Sh 2-245');
    Sanctum::actingAs(mcpObserver(), ['read']);

    $found = mcpContent(SearchObjects::class, ['names' => ['Sh2-245', 'm65', 'Nonsense 12']]);
    expect(array_column($found['results'], 'name'))->toBe(['Sh 2-245', 'M 65'])
        ->and($found['results'][0]['matched_name'])->toBe('Sh2-245')
        ->and($found['unknown_names'])->toBe(['Nonsense 12']);
    DeepskyLogServer::tool(SearchObjects::class, [])->assertHasErrors();
    DeepskyLogServer::tool(SearchObjects::class, ['names' => array_fill(0, SearchObjects::MAX_NAMES + 1, 'M 65')])->assertHasErrors();
});

it('tells the assistant what to do when it makes too many calls', function () {
    Sanctum::actingAs(mcpObserver(), ['read']);
    $call = fn () => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
    for ($i = 0; $i < 60; $i++) {
        $call();
    }
    $refused = $call()->assertStatus(429)->assertHeader('Retry-After');
    expect($refused->json('message'))->toContain('create-observing-list')->toContain('seconds');
});

function mcpExpert(string $team = 'Database Experts'): User
{
    $user = mcpObserver();
    $user->teams()->attach(test()->getTeamFromString($team));
    $user->switchTeam(test()->getTeamFromString($team));

    return $user->fresh();
}

it('offers adding objects only to administrators and database experts with a token that may write', function () {
    $object = ['objects' => [['name' => 'Tst 5', 'type' => 'GALXY', 'ra' => '01h00m00s', 'dec' => '10']], 'source' => 'test', 'apply' => true];
    mcpObject('M 65');

    foreach (['Administrators', 'Database Experts'] as $team) {
        $expert = mcpExpert($team);
        Sanctum::actingAs($expert, ['read', 'write']);
        DeepskyLogServer::tools()->assertRegistered(AddObjects::class);
        Sanctum::actingAs($expert, ['read']);
        DeepskyLogServer::tools()->assertNotRegistered(AddObjects::class);
        DeepskyLogServer::tool(AddObjects::class, $object)->assertHasErrors();
        // working as observer they have an observer's rights
        $expert->switchTeam(test()->getTeamFromString('Observers'));
        Sanctum::actingAs($expert->fresh(), ['read', 'write']);
        DeepskyLogServer::tools()->assertRegistered(AddObjects::class);
        DeepskyLogServer::tool(AddObjects::class, $object)->assertHasErrors()->assertSee('switch');
    }
    Sanctum::actingAs(mcpObserver(), ['read', 'write']);
    DeepskyLogServer::tools()->assertNotRegistered(AddObjects::class);
    DeepskyLogServer::tool(AddObjects::class, $object)->assertHasErrors();
    expect(DB::table('objects')->where('name', 'Tst 5')->exists())->toBeFalse();
});

it('checks objects before it adds them', function () {
    mcpObject('M 65');
    mcpObject('Sh 2-245', 'EMINB', ['ra' => 4.0, 'decl' => 3.0]);
    $before = DB::table('objects')->count();
    $m65    = ['type' => 'GALXY', 'ra' => '11h18m55.8s', 'dec' => '+13d05m32s'];
    $call   = ['source' => 'My PDF', 'objects' => [
        ['name' => 'Eridanus Loop', 'type' => 'EMINB', 'ra' => '04h00m00s', 'dec' => '-05 30 00', 'major_axis_arcmin' => 90],
        ['name' => 'Sh2-245', 'type' => 'EMINB', 'ra' => '04h00m00s', 'dec' => '3', 'alternative_names' => ['LBN 999']],
        ['name' => 'Copy 1'] + $m65,
        ['name' => 'Sh-2 245', 'type' => 'EMINB', 'ra' => '04h00m00s', 'dec' => '3'],
        ['name' => 'Tst DS', 'type' => 'DS', 'ra' => '05h00m00s', 'dec' => '10', 'magnitude' => 6, 'separation_arcsec' => 5.4, 'companion_magnitude' => 8.1, 'new_catalog' => true],
        ['name' => 'No Type', 'type' => 'WHAT', 'ra' => '05h00m00s', 'dec' => '10'],
    ]];
    DB::table('deepskytypes')->insertOrIgnore(['code' => 'EMINB', 'name' => 'Emission nebula']);
    Sanctum::actingAs(mcpExpert(), ['read', 'write']);

    $check = mcpContent(AddObjects::class, $call);
    expect($check['applied'])->toBeFalse()
        ->and(array_column($check['results'], 'status'))->toBe(['new', 'already_in_deepskylog', 'possible_duplicate', 'invalid', 'new', 'invalid'])
        ->and($check['results'][2]['possible_duplicate_of'])->toBe('M 65')
        ->and($check['without_a_catalogue'])->toContain('Eridanus Loop')->not->toContain('Tst DS')
        ->and(DB::table('objects')->count())->toBe($before);

    $added = mcpContent(AddObjects::class, ['apply' => true] + $call);
    expect($added)->toMatchArray(['applied' => true, 'objects_added' => 2])
        ->and($added['results'][0]['url'])->toContain('eridanus-loop')
        ->and(DB::table('objects')->count())->toBe($before + 2);
    $loop = DB::table('objects')->where('name', 'Eridanus Loop')->first();
    expect($loop->review_status)->toBe('new')->and($loop->review_note)->toContain('My PDF')
        ->and((float) $loop->ra)->toEqualWithDelta(4.0, 1e-6)->and((float) $loop->decl)->toEqualWithDelta(-5.5, 1e-6)
        ->and((float) $loop->diam1)->toEqualWithDelta(5400.0, 0.1)
        ->and(DB::table('objectnames')->where('altname', 'Eridanus Loop')->value('catalog'))->toBe('')
        ->and(DB::table('objectnames')->where('altname', 'Tst DS')->value('catalog'))->toBe('Tst')
        // the existing object got the name it lacked
        ->and(DB::table('objectnames')->where('altname', 'LBN 999')->value('objectname'))->toBe('Sh 2-245');
    $double = DB::table('objects')->where('name', 'Tst DS')->first();
    expect((float) $double->diam1)->toEqualWithDelta(5.4, 0.001)->and((float) $double->subr)->toEqualWithDelta(8.1, 0.001);

    // not added twice, and known to the list tools
    expect(app(App\Services\ObservingListItemNameResolver::class)->resolve('eridanus loop'))->toBe('Eridanus Loop');
    expect(mcpContent(AddObjects::class, ['apply' => true] + $call)['objects_added'])->toBe(0);

    // the choice for a possible duplicate
    mcpContent(AddObjects::class, ['source' => 'My PDF', 'apply' => true, 'objects' => [['name' => 'Copy 1', 'if_duplicate' => 'add_as_name'] + $m65]]);
    expect(DB::table('objectnames')->where('altname', 'Copy 1')->value('objectname'))->toBe('M 65');

    // a decimal right ascension may be hours or degrees
    DeepskyLogServer::tool(AddObjects::class, ['source' => 'x', 'objects' => [['name' => 'Tst 9', 'type' => 'GALXY', 'ra' => '10.68', 'dec' => '41']]])->assertHasErrors();
});

it('adds names and part-of links to objects, only for experts and only after a check', function () {
    DB::table('deepskytypes')->insertOrIgnore([['code' => 'EMINB', 'name' => 'Emission nebula'], ['code' => 'DRKNB', 'name' => 'Dark nebula']]);
    mcpObject('NGC 2024', 'EMINB', ['ra' => 5.695, 'decl' => -1.85667]);
    mcpObject('LDN 1630', 'DRKNB', ['ra' => 5.68306, 'decl' => -2.45833]);
    mcpObject('B 33', 'DRKNB', ['ra' => 5.68167, 'decl' => -2.46667]);
    mcpObject('M 65');
    DB::table('objectnames')->insert([
        ['objectname' => 'NGC 2024', 'altname' => 'Orion B', 'catalog' => '', 'catindex' => 'Orion B', 'slug' => 'orion-b', 'timestamp' => now()],
        ['objectname' => 'Gone 1', 'altname' => 'Old Cloud', 'catalog' => '', 'catindex' => 'Old Cloud', 'slug' => 'old-cloud', 'timestamp' => now()],
    ]);
    $call = ['source' => 'SIMBAD', 'objects' => [
        ['name'  => 'ldn1630', 'add_names' => ['Orion B', 'Lynds Cloud', 'LDN1630', 'Old Cloud', 'NGC 1630', 'a, b', '--'],
            'contains' => ['B 33', 'NGC 2024', 'M 65', 'Nothing 1', 'LDN 1630']],
        // the other way round, already asked for, and a name this call gave to another object
        ['name' => 'B 33', 'contains' => ['LDN 1630'], 'part_of' => ['LDN 1630'], 'add_names' => ['Lynds Cloud']],
        ['name' => 'Nothing 2', 'add_names' => ['X 1']],
    ]];

    $expert = mcpExpert();
    Sanctum::actingAs($expert, ['read']);
    DeepskyLogServer::tools()->assertNotRegistered(AddNamesAndParts::class);
    DeepskyLogServer::tool(AddNamesAndParts::class, $call)->assertHasErrors();
    Sanctum::actingAs(mcpObserver(), ['read', 'write']);
    DeepskyLogServer::tools()->assertNotRegistered(AddNamesAndParts::class);
    DeepskyLogServer::tool(AddNamesAndParts::class, $call)->assertHasErrors();
    $expert->switchTeam(test()->getTeamFromString('Observers'));
    Sanctum::actingAs($expert->fresh(), ['read', 'write']);
    DeepskyLogServer::tool(AddNamesAndParts::class, $call)->assertHasErrors()->assertSee('switch');
    $expert->switchTeam(test()->getTeamFromString('Database Experts'));
    Sanctum::actingAs($expert->fresh(), ['read', 'write']);
    DeepskyLogServer::tools()->assertRegistered(AddNamesAndParts::class);

    $names = DB::table('objectnames')->orderBy('id')->get()->toArray();
    $check = mcpContent(AddNamesAndParts::class, $call);
    expect($check)->toMatchArray(['applied' => false, 'names_that_can_be_added' => 3, 'links_that_can_be_added' => 3])
        ->and(DB::table('objectnames')->orderBy('id')->get()->toArray())->toEqual($names)
        ->and(DB::table('objectpartof')->count())->toBe(0);
    [$cloud, $horsehead, $unknown] = $check['results'];
    expect(array_column($cloud['names'], 'status'))->toBe(['refused', 'can_be_added', 'already_there', 'can_be_added', 'can_be_added', 'refused', 'refused'])
        ->and($cloud['names'][0]['reason'])->toContain('NGC 2024 already has this name')
        ->and($cloud['names'][1]['warning'])->toContain('plain name')
        ->and(array_column($cloud['contains'], 'status'))->toBe(['can_be_added', 'can_be_added', 'can_be_added', 'refused', 'refused'])
        ->and($cloud['contains'][0]['distance_arcmin'])->toBeLessThan(5)
        ->and($cloud['contains'][0])->not->toHaveKey('warning')
        ->and($cloud['contains'][2]['warning'])->toContain('far apart')
        ->and($cloud['edit_url'])->toContain('ldn-1630')
        ->and($horsehead['contains'][0]['status'])->toBe('refused')
        ->and($horsehead['part_of'][0]['status'])->toBe('already_there')
        ->and($horsehead['names'][0]['status'])->toBe('refused')
        ->and($unknown)->toHaveKey('error');

    expect(mcpContent(AddNamesAndParts::class, ['apply' => true] + $call))->toMatchArray(['applied' => true, 'names_added' => 3, 'links_added' => 3])
        ->and(DB::table('objectnames')->where('altname', 'Lynds Cloud')->first())->objectname->toBe('LDN 1630')->catalog->toBe('')
        ->and(DB::table('objectnames')->where('altname', 'NGC 1630')->first())->catalog->toBe('NGC')->catindex->toBe('1630')
        ->and(DB::table('objectnames')->where('altname', 'Orion B')->value('objectname'))->toBe('NGC 2024')
        ->and(DB::table('objectpartof')->where('partofname', 'LDN 1630')->pluck('objectname')->sort()->values()->all())->toBe(['B 33', 'M 65', 'NGC 2024'])
        ->and(app(App\Services\ObservingListItemNameResolver::class)->resolve('lynds cloud'))->toBe('LDN 1630');
    // nothing twice
    expect(mcpContent(AddNamesAndParts::class, ['apply' => true] + $call))->toMatchArray(['names_added' => 0, 'links_added' => 0]);

    expect(mcpContent(GetObject::class, ['name' => 'Lynds Cloud'])['contains'])->toBe(['B 33', 'M 65', 'NGC 2024'])
        ->and(mcpContent(GetObject::class, ['name' => 'B 33'])['part_of'])->toBe(['LDN 1630']);
});

it('corrects objects, only for experts and only after a check with the old and new values', function () {
    DB::table('deepskytypes')->insertOrIgnore([['code' => 'DRKNB', 'name' => 'Dark nebula']]);
    mcpObject('LDN 1630', 'DRKNB', ['ra' => 5.68306, 'decl' => -2.45833, 'mag' => 16.5, 'diam1' => 4, 'diam2' => 0, 'pa' => 999, 'subr' => 99.9]);
    mcpObject('B 33', 'DRKNB', ['ra' => 5.76, 'decl' => -0.97]);
    mcpObject('STF 1', 'DS', ['mag' => 6.0, 'subr' => 8.0, 'diam1' => 5.0, 'diam2' => 0, 'pa' => 200]);
    mcpObject('M 65');
    $cloud = ['name' => 'ldn1630', 'ra' => '05h45m33s', 'dec' => '-00d58m51s', 'major_axis_arcmin' => 146.7, 'clear' => ['magnitude']];
    $call  = ['source' => 'VizieR VII/7A', 'objects' => [$cloud, ['name' => 'STF 1', 'separation_arcsec' => 5.4, 'position_angle' => 210], ['name' => 'M 65', 'magnitude' => 9.3]]];

    $expert = mcpExpert();
    foreach ([[$expert, ['read']], [mcpObserver(), ['read', 'write']]] as [$user, $abilities]) {
        Sanctum::actingAs($user, $abilities);
        DeepskyLogServer::tools()->assertNotRegistered(CorrectObject::class);
        DeepskyLogServer::tool(CorrectObject::class, ['apply' => true] + $call)->assertHasErrors();
    }
    $expert->switchTeam(test()->getTeamFromString('Observers'));
    Sanctum::actingAs($expert->fresh(), ['read', 'write']);
    DeepskyLogServer::tool(CorrectObject::class, ['apply' => true] + $call)->assertHasErrors()->assertSee('switch');
    $expert->switchTeam(test()->getTeamFromString('Database Experts'));
    Sanctum::actingAs($expert->fresh(), ['read', 'write']);
    DeepskyLogServer::tools()->assertRegistered(CorrectObject::class);

    foreach (['LDN 1630', 'M 65'] as $name) {
        DB::table('user_object_metrics')->insert(['user_id' => $expert->id, 'instrument_id' => 1, 'location_id' => 1, 'object_name' => $name, 'contrast_reserve' => 0.3]);
    }
    $objects = fn () => DB::table('objects')->orderBy('name')->get()->toArray();
    $before  = $objects();
    $check   = mcpContent(CorrectObject::class, $call);
    [$ldn, $star, $m65] = $check['results'];
    expect($check['applied'])->toBeFalse()
        ->and($objects())->toEqual($before)
        ->and($ldn['changes']['magnitude'])->toEqual(['old' => 16.5, 'new' => 'unknown'])
        ->and($ldn['changes']['major_axis_arcmin'])->toEqual(['old' => 0.07, 'new' => 146.7])
        ->and($ldn['changes'])->toHaveKey('position')->not->toHaveKey('type')->not->toHaveKey('position_angle')
        ->and($ldn['moves_arcmin'])->toBeGreaterThan(100)
        ->and($ldn['warnings'])->toHaveCount(2)
        ->and($ldn['near_new_position'][0]['name'])->toBe('B 33')
        ->and($star['changes'])->toEqual(['separation_arcsec' => ['old' => 5.0, 'new' => 5.4], 'position_angle' => ['old' => 200, 'new' => 210]])
        ->and($m65)->toHaveKey('status')->not->toHaveKey('changes');

    // one that is wrong stops them all
    $wrong = [
        ['name' => 'Nothing 1', 'magnitude' => 9], ['name' => 'M 65', 'type' => 'WHAT'], ['name' => 'M 65', 'type' => 'DS'],
        ['name' => 'M 65', 'ra' => '10.68', 'dec' => '41'], ['name' => 'M 65', 'minor_axis_arcmin' => 60], ['name' => 'M 65', 'separation_arcsec' => 3],
        ['name' => 'STF 1', 'major_axis_arcmin' => 3], ['name' => 'M 65', 'magnitude' => 9, 'clear' => ['magnitude']],
    ];
    foreach ($wrong as $object) {
        $result = mcpContent(CorrectObject::class, ['source' => 'x', 'apply' => true, 'objects' => [$cloud, $object]]);
        expect($result['applied'])->toBeFalse()->and($result['results'][1])->toHaveKey('errors');
    }
    DeepskyLogServer::tool(CorrectObject::class, ['source' => 'x', 'apply' => true, 'objects' => [$cloud, $cloud]])->assertHasErrors();
    DeepskyLogServer::tool(CorrectObject::class, ['source' => 'x', 'apply' => true, 'objects' => [['name' => 'M 65', 'dec' => '12']]])->assertHasErrors();
    expect($objects())->toEqual($before);

    expect(mcpContent(CorrectObject::class, ['apply' => true] + $call))->toMatchArray(['applied' => true, 'objects_corrected' => 2]);
    $ldn = DB::table('objects')->where('name', 'LDN 1630')->first();
    expect((float) $ldn->ra)->toEqualWithDelta(5.7592, 1e-3)->and((float) $ldn->decl)->toEqualWithDelta(-0.9808, 1e-3)
        ->and((float) $ldn->mag)->toEqualWithDelta(99.9, 1e-3)->and((float) $ldn->diam1)->toEqualWithDelta(8802.0, 0.1)
        ->and($ldn->con)->toBe('ORI')->and((float) $ldn->SBObj)->toBe(-999.0)
        ->and($ldn->review_status)->toBeNull()->and($ldn->review_note)->toContain('magnitude 16.5 -> unknown')->toContain('VizieR VII/7A')
        ->and((float) DB::table('objects')->where('name', 'STF 1')->value('subr'))->toBe(8.0)
        ->and(DB::table('objects')->where('name', 'M 65')->value('review_note'))->toBeNull()
        // only the contrast reserves of what changed are forgotten
        ->and(DB::table('user_object_metrics')->where('object_name', 'LDN 1630')->exists())->toBeFalse()
        ->and(DB::table('user_object_metrics')->where('object_name', 'M 65')->exists())->toBeTrue();
    expect(mcpContent(CorrectObject::class, ['apply' => true] + $call)['objects_corrected'])->toBe(0);
});

/** The trip to Namibia of three nights in June, and objects that are new there for an observer at 51° north. */
function mcpTrip(): array
{
    DB::table('deepskytypes')->insertOrIgnore([['code' => 'GLOCL', 'name' => 'Globular cluster']]);
    // never above 30° at home
    mcpObject('Tst 1', 'GALXY', ['ra' => 16.0, 'decl' => -50.0, 'mag' => 9.0, 'diam1' => 300, 'diam2' => 300]);
    mcpObject('Tst 2', 'GLOCL', ['ra' => 16.5, 'decl' => -55.0, 'mag' => 8.0, 'diam1' => 300, 'diam2' => 300]);
    mcpObject('Tst 3', 'GALXY', ['ra' => 16.5, 'decl' => -52.0, 'mag' => 9.0, 'diam1' => 300, 'diam2' => 300]);
    // seen from home too
    mcpObject('Tst 4', 'GALXY', ['ra' => 16.0, 'decl' => 10.0, 'mag' => 8.0, 'diam1' => 300, 'diam2' => 300]);

    return ['latitude' => -23.3, 'longitude' => 16.4, 'place' => 'Namibia', 'timezone' => 'Africa/Windhoek', 'sqm' => 21.8, 'from' => '2026-06-10', 'until' => '2026-06-12'];
}

it('plans a trip to a place that is not one of the observer\'s locations', function () {
    $trip           = mcpTrip();
    [$user, $small] = mcpEquippedObserver();
    mcpObservation($user, 'Tst 3');
    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertRegistered(PlanTrip::class)->assertNotRegistered(CreateTripLists::class);

    $plan = mcpContent(PlanTrip::class, $trip + ['times' => true]);
    expect($plan)->toMatchArray(['place' => 'Namibia', 'home' => 'Backyard', 'total' => 2, 'timezone' => 'Africa/Windhoek'])
        ->not->toHaveKey('sky_sqm_estimated')
        ->and(array_column($plan['objects'], 'name'))->toEqualCanonicalizing(['Tst 1', 'Tst 2'])
        ->and($plan['objects'][0]['new_because'])->toBe('too_low_at_home')
        ->and($plan['nights'])->toHaveCount(3)
        ->and($plan['nights'][0]['dark_hours'])->toHaveKeys(['from', 'until'])
        ->and(collect($plan['schedule'])->flatten(1)->pluck('object')->all())->toEqualCanonicalizing(['Tst 1', 'Tst 2'])
        ->and($plan['url'])->toContain('lat=-23.3');
    expect(array_column(mcpContent(PlanTrip::class, $trip + ['types' => ['globular_clusters'], 'instrument_id' => $small->id])['objects'], 'name'))->toBe(['Tst 2'])
        ->and(mcpContent(PlanTrip::class, $trip + ['reason' => 'too_faint_at_home'])['total'])->toBe(0)
        ->and(mcpContent(PlanTrip::class, array_diff_key($trip, ['sqm' => 1])))->toMatchArray(['sky_sqm' => 21.5, 'sky_sqm_estimated' => true]);

    $other = mcpObserver();
    foreach ([['instrument_id' => $other->stdtelescope], ['home_location_id' => $other->stdlocation], ['until' => '2026-07-10'], ['night' => '2026-06-20'], ['latitude' => 95]] as $wrong) {
        DeepskyLogServer::tool(PlanTrip::class, $wrong + $trip)->assertHasErrors();
    }
    DeepskyLogServer::tool(CreateTripLists::class, $trip)->assertHasErrors();
    expect(ObservingList::where('owner_user_id', $user->id)->count())->toBe(0);
});

it('saves a trip as observing lists with times', function () {
    $trip   = mcpTrip();
    [$user] = mcpEquippedObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    $made = mcpContent(CreateTripLists::class, $trip + ['objects' => ['tst 1', 'Tst 2', 'Tst 4'], 'name' => 'South']);
    expect($made['not_in_this_trip'])->toBe(['Tst 4'])->and($made['public'])->toBeFalse()
        ->and(array_sum(array_column($made['lists'], 'objects')))->toBe(2);
    foreach ($made['lists'] as $row) {
        $list = ObservingList::find($row['id']);
        expect($list->planned_timezone)->toBe('Africa/Windhoek')->and($list->items()->whereNull('planned_at')->count())->toBe(0)
            ->and($row['name'])->toStartWith('South')->and($row['night'])->toBeIn(['2026-06-10', '2026-06-11', '2026-06-12']);
    }

    $one = mcpContent(CreateTripLists::class, $trip + ['night' => '2026-06-11']);
    expect($one['lists'])->toHaveCount(1)->and($one['lists'][0])->toMatchArray(['night' => '2026-06-11', 'objects' => 3]);
    DeepskyLogServer::tool(CreateTripLists::class, $trip + ['objects' => ['Tst 4']])->assertHasErrors();
});

it('saves a session that holds the observations of its night', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    // the evening, after midnight local time, and the next evening
    foreach ([['2026-03-14', '21:30:00'], ['2026-03-15', '01:30:00'], ['2026-03-15', '21:30:00'], ['2026-03-20', '21:30:00']] as [$date, $time]) {
        mcpObservation($user, 'M 65', ['observed_on' => $date, 'observed_time' => $time, 'location_id' => $user->stdlocation]);
    }
    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertRegistered(ListMySessions::class)->assertNotRegistered(CreateSession::class)->assertNotRegistered(UpdateSession::class);
    DeepskyLogServer::tool(CreateSession::class, ['name' => 'No way', 'night' => '2026-03-14'])->assertHasErrors();

    Sanctum::actingAs($user, ['read', 'write']);
    $made    = mcpContent(CreateSession::class, ['name' => 'Galaxies', 'night' => '2026-03-14', 'start_time' => '21:00', 'end_time' => '03:00', 'comments' => "Cold <b>& clear</b>\n\nOwls"]);
    $session = ObservationSession::findOrFail($made['id']);
    expect($made)->toMatchArray(['night' => '2026-03-14', 'begin' => '2026-03-14 21:00', 'end' => '2026-03-15 03:00', 'location' => 'Backyard', 'observations' => 3])
        ->and($made['warnings'][0])->toContain('evening before or after')
        ->and((int) $session->active)->toBe(1)->and($session->observerid)->toBe($user->username)
        ->and(substr_count($session->comments, '<p>'))->toBe(2)->and($session->comments)->not->toContain('<b>');

    // not a second one for the same night, unless wanted
    DeepskyLogServer::tool(CreateSession::class, ['name' => 'Again', 'night' => '2026-03-14'])->assertHasErrors();
    expect(mcpContent(CreateSession::class, ['name' => 'Next night', 'night' => '2026-03-15']))->toMatchArray(['night' => '2026-03-15'])->not->toHaveKey('begin');

    $list = mcpContent(ListMySessions::class, ['to' => '2026-03-14']);
    expect($list['total'])->toBe(1)->and($list['sessions'][0])->toMatchArray(['name' => 'Galaxies', 'observations' => 3]);
    $full = mcpContent(ListMySessions::class, ['id' => $made['id']]);
    expect($full['my_observations'][1])->toMatchArray(['object' => 'M 65', 'night' => '2026-03-14', 'time' => '02:30']);

    // only the fields given change; the observations follow the night, the times stay
    $changed = mcpContent(UpdateSession::class, ['id' => $made['id'], 'night' => '2026-03-20', 'append_comments' => 'Later', 'weather' => 'Clear']);
    expect($changed)->toMatchArray(['name' => 'Galaxies', 'begin' => '2026-03-20 21:00', 'end' => '2026-03-21 03:00', 'observations' => 1, 'weather' => 'Clear'])
        ->and($changed['comments'])->toEndWith('Owls Later')
        ->and($changed['previous']['night'])->toBe('2026-03-14')
        ->and(mcpContent(UpdateSession::class, ['id' => $made['id'], 'weather' => '']))->not->toHaveKey('weather')->toHaveKey('comments');
    DeepskyLogServer::tool(UpdateSession::class, ['id' => $made['id'], 'night' => '2026-03-15'])->assertHasErrors();
    DeepskyLogServer::tool(UpdateSession::class, ['id' => $made['id']])->assertHasErrors();

    $other = mcpObserver();
    DeepskyLogServer::tool(CreateSession::class, ['name' => 'Elsewhere', 'night' => '2026-04-14', 'location_id' => $other->stdlocation])->assertHasErrors();
    DeepskyLogServer::tool(CreateSession::class, ['name' => 'Backwards', 'night' => '2026-04-14', 'start_time' => '03:00', 'end_time' => '22:00'])->assertHasErrors();
    Sanctum::actingAs($other, ['read', 'write']);
    DeepskyLogServer::tool(ListMySessions::class, ['id' => $made['id']])->assertHasErrors();
    DeepskyLogServer::tool(UpdateSession::class, ['id' => $made['id'], 'name' => 'Mine now'])->assertHasErrors();
    expect($session->fresh()->name)->toBe('Galaxies');
});

it('keeps the whole night in a session where the evening is another UT date', function () {
    mcpObject('M 65');
    $user = mcpObserver();
    $user->standardLocation?->update(['timezone' => 'America/Denver']);
    DB::table('locations')->where('id', $user->stdlocation)->update(['timezone' => 'America/Denver', 'longitude' => -105]);
    // 21:30 local on the 14th
    mcpObservation($user, 'M 65', ['observed_on' => '2026-03-15', 'observed_time' => '03:30:00', 'location_id' => $user->stdlocation]);
    Sanctum::actingAs($user->fresh(), ['read', 'write']);

    $made = mcpContent(CreateSession::class, ['name' => 'Rockies', 'night' => '2026-03-14', 'start_time' => '20:00', 'end_time' => '23:00']);
    expect($made)->toMatchArray(['observations' => 1, 'night' => '2026-03-14'])->not->toHaveKey('begin')
        ->and($made['warnings'][0])->toContain('UT date');
});

it('publishes a draft of a session', function () {
    $user = mcpObserver();
    $id   = ObservationSession::create(['name' => 'Shared night', 'observerid' => $user->username, 'locationid' => $user->stdlocation, 'begindate' => '2026-03-14 00:00:00', 'enddate' => '2026-03-15 23:59:59', 'weather' => '', 'equipment' => '', 'active' => 0])->id;
    Sanctum::actingAs($user, ['read', 'write']);

    expect(mcpContent(ListMySessions::class, ['drafts_only' => true])['sessions'][0]['draft'])->toBeTrue()
        ->and(mcpContent(UpdateSession::class, ['id' => $id, 'publish' => true]))->not->toHaveKey('draft')
        ->and((int) ObservationSession::find($id)->active)->toBe(1);
});

it('logs, changes and lists the event of an observation, and refuses one the object can not have', function () {
    DB::table('planets')->updateOrInsert(['slug' => 'sun'], ['name' => 'Sun']);
    mcpObject('M 65');
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);

    $sun = ['object' => 'Sun', 'night' => '2026-08-12', 'time' => '20:10', 'description' => 'A thin crescent.', 'below_horizon_ok' => true];
    DeepskyLogServer::tool(CreateObservation::class, ['event' => 'lunar_eclipse'] + $sun)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, ['object' => 'M 65', 'night' => '2026-03-01', 'time' => '22:00', 'description' => 'Seen.', 'event' => 'solar_eclipse'])->assertHasErrors();
    expect(Observation::count())->toBe(0);

    DeepskyLogServer::tool(CreateObservation::class, ['event' => 'solar_eclipse'] + $sun)->assertOk();
    $observation = Observation::sole();
    expect($observation->observed_event)->toBe('solar_eclipse')
        ->and(array_column(mcpContent(ListMyObservations::class, ['event' => 'solar_eclipse'])['observations'], 'event'))->toBe(['solar_eclipse'])
        ->and(mcpContent(ListMyObservations::class, ['event' => 'venus_transit'])['observations'])->toBe([]);

    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'event' => 'moon_transit'])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'clear' => ['event']])->assertOk();
    expect($observation->fresh()->observed_event)->toBeNull();
});

function mcpPlaceLookups(): void
{
    Http::fake([
        'api.opentopodata.org/*'  => Http::response(['results' => [['elevation' => 2390.4]]]),
        'api.bigdatacloud.net/*'  => Http::response(['countryName' => 'Spain']),
        'api-bdc.net/*'           => Http::response(['ianaTimeId' => 'Atlantic/Canary']),
    ]);
}

it('adds a location and looks up what is not given', function () {
    mcpPlaceLookups();
    $user  = mcpObserver();
    $place = ['name' => 'Teide', 'latitude' => 28.3, 'longitude' => -16.51];

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tools()->assertNotRegistered(CreateLocation::class)->assertNotRegistered(UpdateLocation::class);
    DeepskyLogServer::tool(CreateLocation::class, $place)->assertHasErrors();
    expect(Location::count())->toBe(1);

    Sanctum::actingAs($user, ['read', 'write']);
    $user->forceFill(['fstOffset' => 0.3])->save();
    $row = mcpContent(CreateLocation::class, $place + ['sqm' => 21.5, 'hidden' => true, 'standard' => true, 'description' => "Above the clouds.\n\n<b>Cold</b>"]);
    $new = Location::where('name', 'Teide')->sole();
    expect($row)->toMatchArray(['id' => $new->id, 'elevation' => 2390, 'country' => 'Spain', 'timezone' => 'Atlantic/Canary', 'sqm' => 21.5, 'standard' => true, 'hidden' => true])
        ->and($row)->not->toHaveKey('warnings')
        ->and($new->user_id)->toBe($user->id)
        ->and($new->observer)->toBe($user->username)
        ->and((float) $new->limitingMagnitude)->toEqualWithDelta($row['nelm'] + 0.3, 0.01)
        ->and($new->description)->not->toContain('<b>')
        ->and($user->fresh()->stdlocation)->toBe($new->id);

    // The same name or place again only after asking
    DeepskyLogServer::tool(CreateLocation::class, ['name' => 'teide', 'latitude' => 10, 'longitude' => 10])->assertHasErrors();
    DeepskyLogServer::tool(CreateLocation::class, ['name' => 'Izana', 'latitude' => 28.303, 'longitude' => -16.51])->assertHasErrors();
    DeepskyLogServer::tool(CreateLocation::class, ['name' => 'Izana', 'latitude' => 28.303, 'longitude' => -16.51, 'another_ok' => true])->assertOk();

    foreach ([['latitude' => 91], ['sqm' => 25], ['timezone' => 'Mars/Base'], ['country' => 'Atlantis'], ['sqm' => 21, 'bortle' => 3], ['name' => '<br>']] as $wrong) {
        DeepskyLogServer::tool(CreateLocation::class, $wrong + ['name' => 'Wrong', 'latitude' => 1, 'longitude' => 1])->assertHasErrors();
    }
    expect(Location::where('user_id', $user->id)->count())->toBe(3);
});

it('adds a location with a warning when nothing can be looked up', function () {
    Http::fake(fn () => Http::response('down', 503));
    Sanctum::actingAs(mcpObserver(), ['read', 'write']);

    $row = mcpContent(CreateLocation::class, ['name' => 'Far', 'latitude' => -23.0, 'longitude' => 135.0]);
    expect($row)->toMatchArray(['elevation' => 0, 'country' => 'Unknown', 'timezone' => 'Etc/GMT-9', 'sqm' => null, 'nelm' => null])
        ->and($row['warnings'])->toHaveCount(4);

    // What is given is not looked up
    $row = mcpContent(CreateLocation::class, ['name' => 'Given', 'latitude' => -24.0, 'longitude' => 133.0, 'elevation' => 500, 'country' => 'AU', 'timezone' => 'Australia/Darwin', 'bortle' => 1]);
    expect($row)->toMatchArray(['elevation' => 500, 'country' => 'Australia', 'timezone' => 'Australia/Darwin', 'bortle' => 1])->not->toHaveKey('warnings');
});

it('changes only the fields given of an own location', function () {
    mcpPlaceLookups();
    $user  = mcpObserver();
    $home  = Location::where('user_id', $user->id)->sole();
    $other = LocationFactory::new()->create(['user_id' => User::factory()->create()->id, 'observer' => 'someone', 'name' => 'Theirs']);
    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(UpdateLocation::class, ['id' => $home->id, 'sqm' => 20])->assertHasErrors();

    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tool(UpdateLocation::class, ['id' => $other->id, 'name' => 'Mine'])->assertHasErrors();
    DeepskyLogServer::tool(UpdateLocation::class, ['id' => $home->id])->assertHasErrors();
    DeepskyLogServer::tool(UpdateLocation::class, ['id' => $home->id, 'latitude' => 52])->assertHasErrors();

    $row = mcpContent(UpdateLocation::class, ['id' => $home->id, 'sqm' => 20.25]);
    expect($row['sqm'])->toBe(20.25)
        ->and($row['previous']['sqm'])->toEqual(21)
        ->and($home->fresh()->only(['name', 'timezone', 'country', 'elevation', 'latitude']))->toBe($home->only(['name', 'timezone', 'country', 'elevation', 'latitude']));
    Http::assertNothingSent();

    // A location with observations moves far only when asked for
    mcpObject('M 65');
    mcpObservation($user, 'M 65', ['location_id' => $home->id]);
    $far = ['id' => $home->id, 'latitude' => 28.3, 'longitude' => -16.51];
    DeepskyLogServer::tool(UpdateLocation::class, $far)->assertHasErrors()->assertSee('1 observation');
    expect((float) $home->fresh()->latitude)->toBe(51.0);
    $row = mcpContent(UpdateLocation::class, $far + ['move_ok' => true]);
    expect($row)->toMatchArray(['country' => 'Spain', 'timezone' => 'Atlantic/Canary', 'elevation' => 2390, 'name' => 'Backyard']);

    $row = mcpContent(UpdateLocation::class, ['id' => $home->id, 'clear' => ['sky'], 'active' => false, 'hidden' => true]);
    expect($row)->toMatchArray(['sqm' => null, 'nelm' => null, 'active' => false, 'hidden' => true])
        ->and($other->fresh()->name)->toBe('Theirs');
});

it('takes the date of the Sun and a calendar date as the day itself', function () {
    foreach (['Sun', 'Venus'] as $name) {
        DB::table('planets')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name]);
    }
    $user = mcpObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $common = ['description' => 'Seen.', 'below_horizon_ok' => true];

    // 09:30 in Brussels in July is 07:30 UT of the same day
    $row = mcpContent(CreateObservation::class, ['object' => 'Sun', 'night' => '2009-07-22', 'time' => '09:30'] + $common);
    expect($row)->toMatchArray(['night' => '2009-07-22', 'local_date' => '2009-07-22', 'date_ut' => '2009-07-22', 'time_ut' => '07:30:00']);
    $sun = Observation::find($row['id']);

    // A new time, also before noon, and a new location stay on the day
    expect(mcpContent(UpdateObservation::class, ['id' => $sun->id, 'time' => '14:00', 'below_horizon_ok' => true]))->toMatchArray(['night' => '2009-07-22', 'date_ut' => '2009-07-22']);
    expect(mcpContent(UpdateObservation::class, ['id' => $sun->id, 'time' => '08:15', 'below_horizon_ok' => true]))->toMatchArray(['night' => '2009-07-22', 'date_ut' => '2009-07-22', 'local_time' => '08:15']);
    expect((new App\Services\ObserverBlog($user))->night($sun->fresh(), Location::find($sun->location_id)))->toBe('2009-07-22')
        ->and((new App\Services\ObserverActivity($user))->nights())->toHaveKey('2009-07-22')->not->toHaveKey('2009-07-21');

    // Another object: the morning after the evening, or the calendar date
    $venus = ['object' => 'Venus', 'time' => '10:00'] + $common;
    expect(mcpContent(CreateObservation::class, $venus + ['night' => '2026-05-03']))->toMatchArray(['night' => '2026-05-03', 'local_date' => '2026-05-04', 'date_ut' => '2026-05-04']);
    $row = mcpContent(CreateObservation::class, $venus + ['date' => '2026-05-03']);
    expect($row)->toMatchArray(['night' => '2026-05-02', 'local_date' => '2026-05-03', 'date_ut' => '2026-05-03']);
    expect(mcpContent(UpdateObservation::class, ['id' => $row['id'], 'date' => '2026-05-10', 'below_horizon_ok' => true]))->toMatchArray(['local_date' => '2026-05-10', 'local_time' => '10:00', 'date_ut' => '2026-05-10']);

    // One of the two, not both or none
    DeepskyLogServer::tool(CreateObservation::class, $venus)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, $venus + ['night' => '2026-05-03', 'date' => '2026-05-03'])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $row['id'], 'night' => '2026-05-03', 'date' => '2026-05-03'])->assertHasErrors();
});

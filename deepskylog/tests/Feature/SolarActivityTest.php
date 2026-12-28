<?php

use App\Livewire\ObservationSearchTable;
use App\Mcp\Servers\DeepskyLogServer;
use App\Mcp\Tools\CreateObservation;
use App\Mcp\Tools\UpdateObservation;
use App\Models\Observation;
use App\Models\SolarActivity;
use App\Models\User;
use App\Services\Import\CsvObservationImporter;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

// The sunspots counted and the activity numbers (Wolf, Beck, CV, SN, IS) of
// an observation of the Sun: the form, the pages, the CSV files, the API and
// the MCP server.

beforeEach(function () {
    foreach (['Sun', 'Venus'] as $name) {
        DB::table('planets')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name]);
    }
});

function solarObserver(): User
{
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location   = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Leuven', 'latitude' => 50.85, 'longitude' => 4.35, 'timezone' => 'Europe/Brussels', 'active' => true]);
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);
    $user->forceFill(['stdlocation' => $location->id, 'stdtelescope' => $instrument->id])->save();

    return $user->fresh();
}

function solarPost(User $user, array $extra = [], string $slug = 'sun'): array
{
    return array_merge([
        'target_table'  => 'planets', 'target_slug' => $slug, 'observed_on' => '2026-06-21', 'observed_time' => '14:00',
        'instrument_id' => $user->stdtelescope, 'location_id' => $user->stdlocation, 'description' => '<p>Seen.</p>',
    ], $extra);
}

function solarValues(Observation $observation): ?array
{
    $activity = SolarActivity::find($observation->id);

    return $activity ? array_filter($activity->values(), fn ($value) => $value !== null) : null;
}

it('calculates the Wolf number from the counts, shows the numbers and prefills them when editing', function () {
    $user = solarObserver();
    $this->actingAs($user)->get(route('observation.create', ['slug' => 'sun']))->assertOk()->assertSee('name="wolf_number"', false);
    $this->actingAs($user)->get(route('observation.create', ['slug' => 'venus']))->assertOk()->assertDontSee('name="wolf_number"', false);

    $this->actingAs($user)->post(route('observation.store'), solarPost($user, ['sunspot_groups' => 3, 'sunspots' => 15, 'beck_number' => '312.5']))->assertSessionHasNoErrors();
    $observation = Observation::sole();
    expect(solarValues($observation))->toBe(['sunspot_groups' => 3, 'sunspots' => 15, 'wolf_number' => 45.0, 'beck_number' => 312.5]);

    $url = $observation->detailUrl($user->slug);
    $this->get($url)->assertOk()->assertSee('Solar activity')->assertSee('312.5')->assertDontSee('Pettis number');
    $this->get(route('observations.show', ['observer' => $user->slug]))->assertOk()->assertSee('Wolf 45 · Beck 312.5');
    $this->get(route('observations.show', ['observer' => $user->slug, 'view' => 'list']))->assertOk()->assertSee('Wolf 45 · Beck 312.5');
    $this->get("/observation/{$user->slug}/2026-06-21/sun/1/edit")->assertSessionHasInput('sunspots', 15)->assertSessionHasInput('beck_number', 312.5);

    // Emptying the fields removes the numbers
    $this->post(route('observation.store'), solarPost($user, ['edit_unified_id' => $observation->id]))->assertSessionHasNoErrors();
    expect(SolarActivity::count())->toBe(0);
});

it('keeps a spotless Sun apart from one that was not counted, and a Wolf number without counts', function () {
    $user = solarObserver();
    $this->actingAs($user)->post(route('observation.store'), solarPost($user, ['sunspot_groups' => '0', 'sunspots' => '0']))->assertSessionHasNoErrors();
    $spotless = Observation::sole();
    expect(solarValues($spotless))->toBe(['sunspot_groups' => 0, 'sunspots' => 0, 'wolf_number' => 0.0]);
    $this->get("/observation/{$user->slug}/2026-06-21/sun/1/edit")->assertSessionHasInput('sunspots', 0);
    $this->get(route('observations.show', ['observer' => $user->slug]))->assertOk()->assertSee('Wolf 0');

    $this->post(route('observation.store'), solarPost($user, ['observed_on' => '2026-06-22', 'wolf_number' => '87']))->assertSessionHasNoErrors();
    expect(solarValues(Observation::latest('id')->first()))->toBe(['wolf_number' => 87.0]);
});

it('refuses counts that contradict each other and ignores the numbers for another object', function () {
    $user = solarObserver();
    $this->actingAs($user);
    $this->post(route('observation.store'), solarPost($user, ['sunspot_groups' => 3, 'sunspots' => 2]))->assertSessionHasErrors('sunspots');
    $this->post(route('observation.store'), solarPost($user, ['sunspot_groups' => 0, 'sunspots' => 2]))->assertSessionHasErrors('sunspots');
    $this->post(route('observation.store'), solarPost($user, ['sunspot_groups' => 3, 'sunspots' => 15, 'wolf_number' => 50]))->assertSessionHasErrors('wolf_number');
    $this->post(route('observation.store'), solarPost($user, ['beck_number' => -1]))->assertSessionHasErrors('beck_number');
    expect(Observation::count())->toBe(0);

    $this->post(route('observation.store'), solarPost($user, ['wolf_number' => 45], 'venus'))->assertSessionHasNoErrors();
    expect(Observation::count())->toBe(1)->and(SolarActivity::count())->toBe(0);
});

it('reads the 19th to 25th columns of a CSV file and writes them in the export', function () {
    $user       = solarObserver();
    $instrument = DB::table('instruments')->where('id', $user->stdtelescope)->value('name');
    $row        = fn (string $object, string $date, string $solar) => "{$object};;{$date};12:00;;{$instrument};;;;;;;;en;Seen;;;;{$solar}";
    $import     = fn (array $rows) => (new CsvObservationImporter($user))->import(implode("\n", $rows));

    $import([
        $row('Sun', '12-06-2026', '3;15;;312,5;40;80;60'),
        $row('Sun', '13-06-2026', ';;87;;;;'),
        $row('Sun', '14-06-2026', '3;15;50;312;;;'),
        $row('Sun', '15-06-2026', ';;many;;;;'),
        $row('Venus', '16-06-2026', ';;87;;;;'),
    ]);
    $all = fn () => Observation::orderBy('observed_on')->get()->map(fn (Observation $observation) => solarValues($observation))->all();
    $expected = [
        ['sunspot_groups' => 3, 'sunspots' => 15, 'wolf_number' => 45.0, 'beck_number' => 312.5, 'cv_number' => 40.0, 'sn_number' => 80.0, 'is_number' => 60.0],
        ['wolf_number' => 87.0],
        ['beck_number' => 312.0],
        null,
        null,
    ];
    expect($all())->toBe($expected);

    // A row without the columns keeps the numbers of the observation
    $import([$row('Sun', '13-06-2026', '')]);
    expect($all())->toBe($expected)->and(Observation::count())->toBe(5);

    // What is exported is imported again as it was
    $export = Livewire::actingAs($user)->test(ObservationSearchTable::class, ['objectName' => 'Sun'])->call('exportToCsv');
    $csv    = preg_replace('/^\xEF\xBB\xBF/', '', base64_decode($export->effects['download']['content']));
    expect($csv)->toContain(';3;15;45;312.5;40;80;60');
    SolarActivity::query()->delete();
    (new CsvObservationImporter($user))->import($csv);
    expect($all())->toBe($expected)->and(Observation::count())->toBe(5);
});

it('gives the numbers in the API', function () {
    $user = solarObserver();
    $this->actingAs($user)->post(route('observation.store'), solarPost($user, ['sunspot_groups' => 3, 'sunspots' => 15]))->assertSessionHasNoErrors();
    $this->post(route('observation.store'), solarPost($user, [], 'venus'))->assertSessionHasNoErrors();
    Sanctum::actingAs($user, ['read']);

    $rows = collect($this->getJson('/api/v1/me/observations')->assertOk()->json('data'))->keyBy('object');
    expect($rows['Sun']['solar_activity'])->toMatchArray(['sunspot_groups' => 3, 'sunspots' => 15, 'wolf_number' => 45, 'beck_number' => null])
        ->and($rows['Venus']['solar_activity'])->toBeNull();
});

it('logs and changes the numbers through the MCP server', function () {
    $user = solarObserver();
    Sanctum::actingAs($user, ['read', 'write']);
    $sun = ['object' => 'Sun', 'night' => '2026-06-21', 'time' => '14:00', 'description' => 'Two groups.'];

    DeepskyLogServer::tool(CreateObservation::class, ['sunspot_groups' => 2, 'sunspots' => 1] + $sun)->assertHasErrors();
    DeepskyLogServer::tool(CreateObservation::class, ['sunspot_groups' => 2, 'sunspots' => 9, 'beck_number' => 80] + $sun)->assertOk();
    $observation = Observation::sole();
    expect(solarValues($observation))->toBe(['sunspot_groups' => 2, 'sunspots' => 9, 'wolf_number' => 29.0, 'beck_number' => 80.0]);

    // The Wolf number follows the counts, the others stay
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'sunspots' => 12])->assertOk();
    expect(solarValues($observation))->toBe(['sunspot_groups' => 2, 'sunspots' => 12, 'wolf_number' => 32.0, 'beck_number' => 80.0]);
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'wolf_number' => 50])->assertHasErrors();
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'seeing' => 2])->assertOk();
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'clear' => ['sunspot_groups']])->assertOk();
    expect(solarValues($observation))->toBe(['sunspots' => 12, 'beck_number' => 80.0]);

    // No longer of the Sun
    DeepskyLogServer::tool(UpdateObservation::class, ['id' => $observation->id, 'object' => 'Venus'])->assertOk();
    expect(SolarActivity::count())->toBe(0);
});

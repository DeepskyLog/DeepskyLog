<?php

use App\Livewire\ObservationSearchTable;
use App\Mcp\Servers\DeepskyLogServer;
use App\Mcp\Support\McpObservations;
use App\Mcp\Tools\CreateObservations;
use App\Models\Observation;
use App\Models\SolarActivity;
use App\Models\User;
use App\Services\Import\CsvObservationImporter;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// create-observations: several observations in one call of the MCP server,
// and the CSV format it gives for larger numbers.

beforeEach(function () {
    foreach (['Sun', 'Venus', 'Jupiter'] as $name) {
        DB::table('planets')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name]);
    }
});

function bulkObserver(): User
{
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location   = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Backyard', 'latitude' => 51.0, 'longitude' => 4.5, 'timezone' => 'Europe/Brussels']);
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Dob']);
    $user->forceFill(['stdlocation' => $location->id, 'stdtelescope' => $instrument->id])->save();

    return $user->fresh();
}

function bulkResult(array $arguments): array
{
    $content = [];
    DeepskyLogServer::tool(CreateObservations::class, $arguments)->assertOk()->assertStructuredContent(function ($json) use (&$content) {
        $content = $json->toArray();
        $json->etc();
    });

    return $content;
}

it('saves each observation on its own, with the shared values, and nothing twice', function () {
    $user  = bulkObserver();
    $other = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Refractor']);
    Sanctum::actingAs($user, ['read', 'write']);

    $arguments = [
        'shared'       => ['night' => '1997-06-21', 'seeing' => 2, 'language' => 'nl'],
        'observations' => [
            ['object' => 'Sun', 'time' => '09:30', 'description' => 'Drie groepen.', 'sunspot_groups' => 3, 'sunspots' => 15],
            ['object' => 'Sun', 'date' => '1997-06-22', 'time' => '14:00', 'description' => 'Geen vlekken.', 'seeing' => 4, 'instrument_id' => $other->id, 'wolf_number' => 0],
            ['object' => 'Nowhere 99', 'description' => 'Iets.'],
            ['object' => 'Sun', 'time' => '02:00', 'description' => 'Onder de horizon.'],
            ['object' => 'Sun', 'time' => '10:00'],
            ['object' => 'Sun', 'time' => '11:00', 'description' => 'Een typefout.', 'wolf' => 45],
            ['object' => 'Sun', 'time' => '09:30', 'description' => 'Nog eens.'],
        ],
    ];
    $result = bulkResult($arguments);

    expect($result['saved'])->toBe(2)->and($result['refused'])->toBe(5)
        ->and(array_column($result['results'], 'number'))->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($result['results'][0])->toMatchArray(['object' => 'Sun', 'local_date' => '1997-06-21', 'local_time' => '09:30'])
        ->and($result['results'][2]['refused'])->toContain('Nowhere 99')
        ->and($result['results'][3]['refused'])->toContain('below the horizon')
        ->and($result['results'][4]['refused'])->toContain('description')
        ->and($result['results'][5]['refused'])->toContain('wolf')
        ->and($result['results'][6]['refused'])->toContain('already has an observation');

    [$first, $second] = Observation::orderBy('id')->get()->all();
    expect($first->only(['seeing', 'language', 'instrument_id', 'observed_time']))->toEqual(['seeing' => 2, 'language' => 'nl', 'instrument_id' => $user->stdtelescope, 'observed_time' => '07:30:00'])
        ->and($first->observed_on->toDateString())->toBe('1997-06-21')
        ->and(SolarActivity::find($first->id)->wolf_number)->toBe(45.0)
        ->and($second->only(['seeing', 'instrument_id']))->toEqual(['seeing' => 4, 'instrument_id' => $other->id])
        ->and($second->observed_on->toDateString())->toBe('1997-06-22')
        ->and(SolarActivity::find($second->id)->wolf_number)->toBe(0.0);

    expect(bulkResult($arguments)['saved'])->toBe(0)->and(Observation::count())->toBe(2);
});

it('refuses too many observations, a shared description and a token that may only read', function () {
    $user = bulkObserver();
    $one  = ['object' => 'Sun', 'night' => '1997-06-21', 'description' => 'Seen.'];
    Sanctum::actingAs($user, ['read', 'write']);
    DeepskyLogServer::tool(CreateObservations::class, ['observations' => array_fill(0, CreateObservations::MAX_OBSERVATIONS + 1, $one)])->assertHasErrors();
    DeepskyLogServer::tool(CreateObservations::class, ['observations' => []])->assertHasErrors();
    DeepskyLogServer::tool(CreateObservations::class, ['shared' => ['description' => 'Seen.'], 'observations' => [$one]])->assertHasErrors();

    Sanctum::actingAs($user, ['read']);
    DeepskyLogServer::tool(CreateObservations::class, ['observations' => [$one]])->assertHasErrors();
    expect(Observation::count())->toBe(0);
});

it('describes the csv format the import reads', function () {
    // Every column has its number, in step with the export
    $columns = count((new ReflectionClassConstant(ObservationSearchTable::class, 'IMPORT_EXPORT_HEADERS'))->getValue());
    expect(McpObservations::CSV_FORMAT)->toContain("with {$columns} columns");
    foreach (range(1, $columns) as $number) {
        expect(McpObservations::CSV_FORMAT)->toMatch("/\\b{$number} [A-Za-z]/");
    }

    $user = bulkObserver();
    (new CsvObservationImporter($user))->import('Sun;;21-06-1997;07:30;Backyard;Dob;;;;2;;;;nl;"Drie groepen; ""mooi"".<br>Rustig.";;B;;3;15;;312;;;');
    $observation = Observation::sole();
    expect($observation->description)->toContain('Drie groepen; "mooi".')
        ->and($observation->observer_class)->toBe('B')
        ->and(SolarActivity::find($observation->id)->only(['wolf_number', 'beck_number']))->toBe(['wolf_number' => 45.0, 'beck_number' => 312.0]);
});

it('names every csv column on the import page, in the short line and in the table', function () {
    $columns = count((new ReflectionClassConstant(ObservationSearchTable::class, 'IMPORT_EXPORT_HEADERS'))->getValue());
    $html    = $this->actingAs(bulkObserver())->get(route('observation.import'))->assertOk()->getContent();

    expect(preg_match('~<code[^>]*>(Object; Observer;[^<]*)</code>~', $html, $match))->toBe(1)
        ->and(explode(';', $match[1]))->toHaveCount($columns)
        ->and($match[1])->toContain('Sunspot groups; Sunspots; Wolf; Beck; CV; SN; IS')
        ->and($html)->toContain('<td class="py-1 pr-4">' . $columns . '</td>')
        ->and($html)->not->toContain('<td class="py-1 pr-4">' . ($columns + 1) . '</td>');
});

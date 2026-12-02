<?php

use App\Livewire\NearbyObjectsTable;
use App\Services\PiFinderList;
use Livewire\Livewire;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The PiFinder exports (`.pifinder`, App\Services\PiFinderList) of search
 * results and nearby objects, and the Stellarium export of nearby objects
 * (App\Services\StellariumList); the exports of an observing list are in
 * ObservingListFileImportTest.
 */

function pifinderObject(string $name, float $ra, float $decl, string $type = 'GALXY', array $extra = []): void
{
    DB::table('objects')->insert(array_merge([
        'name' => $name, 'slug' => Str::slug($name), 'type' => $type, 'con' => 'AND', 'ra' => $ra, 'decl' => $decl,
        'mag' => 9.5, 'subr' => 13.5, 'pa' => 999, 'urano' => 0, 'urano_new' => 0, 'sky' => 0, 'millenium' => '',
        'diam1' => 120.0, 'diam2' => 0.0, 'datasource' => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '',
        'psa' => '', 'torresB' => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP' => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0', 'DeepskyHunter' => '0',
        'Interstellarum' => '0', 'timestamp' => now(),
    ], $extra));
    DB::table('search_index')->insert([
        'name' => $name, 'name_normalized' => strtolower($name), 'source_table' => 'objects',
        'source_pk' => Str::slug($name), 'display_name' => $name, 'source_type' => $type,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** The MariaDB functions of the nearby query, which SQLite does not have. */
function pifinderNearbyFunctions(): void
{
    $pdo = DB::connection()->getPdo();
    $pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));
    $pdo->sqliteCreateFunction('LEAST', fn (...$values) => min($values));
}

it('writes the objects as coordinate entries with PiFinder type codes', function () {
    $list = new PiFinderList();

    expect($list->addDeepsky('Cr 399', 'ASTER', 19.44, 20.18, 3.6, 3600.0, 0.0, 999))->toBeTrue()
        ->and($list->addDeepsky('Cr 399', 'ASTER', 19.44, 20.18))->toBeFalse()
        ->and($list->addDeepsky('NGC 6992', 'SNREM', 20.94, 31.72, 99.9, 3600.0, 480.0, 999))->toBeTrue()
        ->and($list->addDeepsky('STF 2382', 'DS', 18.74, 39.67, 5.0, 208.0, 0.0, 351))->toBeTrue()
        ->and($list->addDeepsky('Odd', 'XXXXX', 23.9999999, 0.0))->toBeTrue()
        ->and($list->addDeepsky('No position', 'GALXY', null, 10.0))->toBeFalse()
        ->and($list->addBody('planets', 'Jupiter'))->toBeTrue()
        ->and($list->addBody('cometobjects', '12P/Pons-Brooks', '<p>Tail &amp; coma</p>'))->toBeTrue()
        ->and($list->addBody('lunar_features', 'Copernicus'))->toBeFalse()
        ->and($list->addBody('asteroids', '(4) Vesta'))->toBeFalse();

    $data = json_decode($list->toJson('Summer &amp; more'), true, 512, JSON_THROW_ON_ERROR);
    expect($data)->toMatchArray(['version' => 1, 'name' => 'Summer & more', 'epoch' => 'J2000'])
        ->and($data['objects'])->toBe([
            ['name' => 'Cr 399', 'obj_type' => 'Ast', 'ra' => 291.6, 'dec' => 20.18, 'mag' => 3.6, 'extents' => ['shape' => [3600.0]]],
            ['name' => 'NGC 6992', 'obj_type' => 'Nb', 'ra' => 314.1, 'dec' => 31.72, 'extents' => ['shape' => [3600.0, 480.0]]],
            ['name' => 'STF 2382', 'obj_type' => 'D*', 'ra' => 281.1, 'dec' => 39.67, 'mag' => 5.0],
            ['name' => 'Odd', 'obj_type' => '?', 'ra' => 0.0, 'dec' => 0.0],
            ['name' => 'Jupiter', 'obj_type' => 'Pla', 'ra' => 0.0, 'dec' => 0.0],
            ['name' => '12P/Pons-Brooks', 'obj_type' => 'CM', 'ra' => 0.0, 'dec' => 0.0, 'notes' => 'Tail & coma'],
        ]);
});

it('exports the search results for the PiFinder', function () {
    pifinderObject('NGC 2392', 7.4855, 20.9117, 'PLNNB', ['mag' => 9.1, 'diam1' => 47.0, 'diam2' => 43.0, 'pa' => 10]);

    $response = $this->get(route('search.pifinder', ['name_text' => '2392']))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');
    expect($response->headers->get('content-disposition'))->toContain('.pifinder');

    $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($data['version'])->toBe(1)
        ->and($data['objects'])->toBe([[
            'name' => 'NGC 2392', 'obj_type' => 'PN', 'ra' => 112.2825, 'dec' => 20.9117, 'mag' => 9.1,
            'extents' => ['shape' => [47.0, 43.0], 'position_angle' => 10.0],
        ]]);
});

it('exports the objects near an object for the PiFinder', function () {
    pifinderObject('Cr 399', 19.4433, 20.1833, 'ASTER', ['mag' => 3.6, 'diam1' => 3600.0]);
    pifinderObject('NGC 6802', 19.5083, 20.2667, 'OPNCL', ['mag' => 8.8]);
    pifinderObject('M 31', 0.7123, 41.2692);
    pifinderNearbyFunctions();

    $response = $this->get(route('object.nearby.pifinder', ['slug' => 'cr-399', 'radius' => 120]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');
    $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($data['name'])->toBe('Near Cr 399')
        ->and(collect($data['objects'])->pluck('name')->sort()->values()->all())->toBe(['Cr 399', 'NGC 6802'])
        ->and(collect($data['objects'])->firstWhere('name', 'NGC 6802'))->toMatchArray(['obj_type' => 'OC', 'mag' => 8.8]);
});

it('exports the objects near an object as a Stellarium observing list', function () {
    pifinderObject('Cr 399', 19.4433, 20.1833, 'ASTER', ['mag' => 3.6, 'con' => 'VUL']);
    pifinderObject('NGC 6802', 19.5083, 20.2667, 'OPNCL', ['mag' => 8.8, 'con' => 'VUL']);
    pifinderObject('STF 2521', 19.4414, 19.8914, 'DS', ['mag' => 5.8, 'con' => 'VUL']);
    pifinderObject('M 31', 0.7123, 41.2692);
    DB::table('deepskytypes')->insert([['code' => 'OPNCL', 'name' => 'Open cluster']]);
    pifinderNearbyFunctions();

    $response = $this->get(route('object.nearby.stellarium', ['slug' => 'cr-399', 'radius' => 120]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');
    expect($response->headers->get('content-disposition'))->toContain('.sol');
    $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($data)->toMatchArray(['shortName' => 'Observing list for Stellarium', 'version' => '2.1'])
        ->and($data['observingLists'])->toHaveCount(1);
    $list = array_values($data['observingLists'])[0];
    $objects = collect($list['objects'])->keyBy('designation');

    expect($list['name'])->toBe('Near Cr 399')
        ->and($objects->keys()->sort()->values()->all())->toBe(['Cr 399', 'NGC 6802', 'STF 2521'])
        ->and($objects['NGC 6802'])->toMatchArray([
            'type' => 'Nebula', 'objtype' => 'Open cluster', 'ra' => '19h30m29.9s', 'dec' => "+20°16'00\"",
            'magnitude' => '8.80', 'constellation' => 'Vul',
        ])
        ->and($objects['STF 2521']['type'])->toBe('Star');
});

it('offers every export format in the export button of the nearby table', function () {
    pifinderObject('Cr 399', 19.4433, 20.1833, 'ASTER', ['mag' => 3.6, 'con' => 'VUL']);
    pifinderObject('NGC 6802', 19.5083, 20.2667, 'OPNCL', ['mag' => 8.8, 'con' => 'VUL']);
    pifinderNearbyFunctions();
    Livewire::withoutLazyLoading();

    $table = Livewire::test(NearbyObjectsTable::class, ['objectName' => 'Cr 399', 'ra' => 19.4433, 'decl' => 20.1833, 'radiusArcMin' => 120]);

    foreach (['exportToXLS', 'exportToCsv', 'exportToArgo', 'exportToSkylist', 'exportToStxt', 'exportToApd', 'exportToPifinder', 'exportToStellarium'] as $method) {
        $table->assertSeeHtml('wire:click.prevent="'.$method.'"');
    }
    $table->assertSee('PiFinder')->assertSee('Stellarium')->assertSee('AstroPlanner');

    $table->call('exportToPifinder')->assertFileDownloaded();
    $table->call('exportToStellarium')->assertFileDownloaded();
});

it('keeps the export button of the other tables as PowerGrid draws it', function () {
    $html = view('powergrid-plugins::Export.themes.index', [
        'element' => [], 'tableName' => 't', 'types' => ['xlsx', 'csv'], 'total' => 3, 'enabledFiltersCount' => 0, 'checkbox' => false,
    ])->render();

    expect($html)->toContain('exportToXLS')->toContain('exportToCsv')
        ->not->toContain('exportToPifinder')->not->toContain('w-24');
});

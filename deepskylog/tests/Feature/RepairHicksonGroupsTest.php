<?php

use App\Console\Commands\ImportHicksonMembers;
use App\Services\DeepskyObjectCreator;
use Illuminate\Support\Facades\DB;

// objects:repair-hickson-groups corrects the Hickson groups and their galaxies
// with Hickson's catalogue (database/hickson_galaxies.csv).

/** Sizes in arcseconds, as they are stored. */
function hcgObject(string $name, string $type, float $ra, float $decl, array $fields = [], array $names = []): void
{
    app(DeepskyObjectCreator::class)->create(['name' => $name, 'type' => $type, 'ra' => $ra, 'decl' => $decl]);
    DB::table('objects')->where('name', $name)->update($fields + ['mag' => 15.0, 'diam1' => 60, 'diam2' => 18]);
    foreach ($names as $altname) {
        hcgName($name, $altname);
    }
}

function hcgName(string $object, string $altname, ?string $slug = null): void
{
    [$catalog, $index] = App\Models\ObjectName::splitCatalogDesignation($altname);
    DB::table('objectnames')->insert([
        'objectname' => $object, 'catalog' => $catalog, 'catindex' => $index, 'altname' => $altname,
        'slug'       => $slug ?? Illuminate\Support\Str::slug($altname), 'timestamp' => now(),
    ]);
}

function hcg(string $name): ?object
{
    return DB::table('objects')->where('name', $name)->first();
}

it('moves a group and a member with the wrong sign, only with --apply', function () {
    hcgObject('Hickson 90', 'GALCL', 22.0339, -31.8697, ['mag' => 99.9, 'diam1' => 444, 'diam2' => 444]);
    hcgObject('PGC 29666', 'GALXY', 10.1869, 0.0872, [], ['Hickson 43D']);

    $this->artisan('objects:repair-hickson-groups')->expectsOutputToContain('2 repairs.')->assertSuccessful();
    expect((float) hcg('PGC 29666')->decl)->toEqualWithDelta(0.0872, 0.0001);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('2 repairs. Written.')->assertSuccessful();
    expect((float) hcg('PGC 29666')->decl)->toEqualWithDelta(-0.0872, 0.0001)
        ->and((float) hcg('PGC 29666')->mag)->toBe(15.0)
        ->and((float) hcg('Hickson 90')->decl)->toEqualWithDelta(-31.9322, 0.0001)
        ->and((float) hcg('Hickson 90')->mag)->toBe(10.1)
        ->and((float) hcg('Hickson 90')->diam1)->toBe(444.0);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

it('doubles the semi-axes that were stored as diameters, but not a size someone corrected', function () {
    hcgObject('Hickson 92B', 'GALXY', 22.6, 33.966, ['datasource' => ImportHicksonMembers::DATASOURCE, 'diam1' => 66.6, 'diam2' => 32.9]);
    hcgObject('Hickson 92E', 'GALXY', 22.59, 33.945, ['datasource' => ImportHicksonMembers::DATASOURCE, 'diam1' => 50, 'diam2' => 40]);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('1 repairs. Written.')->assertSuccessful();

    expect((float) hcg('Hickson 92B')->diam1)->toEqualWithDelta(133.2, 0.01)
        ->and((float) hcg('Hickson 92B')->diam2)->toEqualWithDelta(65.8, 0.01)
        ->and((float) hcg('Hickson 92E')->diam1)->toBe(50.0);

    $this->artisan('objects:repair-hickson-groups')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

it('merges a double member into its galaxy, which gets the values of the catalogue', function () {
    hcgObject('Arp 150', 'GALXY', 23.325, 9.50833, ['mag' => 14.7], ['Hickson 95']);
    hcgObject('MCG +01-59-048', 'GALXY', 23.325, 9.5083, ['mag' => 16]);
    hcgObject('Hickson 95B', 'GALXY', 23.32606, 9.4949, ['datasource' => ImportHicksonMembers::DATASOURCE, 'diam1' => 20.7, 'diam2' => 8.9]);
    DB::table('objectpartof')->insert([
        ['objectname' => 'MCG +01-59-048', 'partofname' => 'Arp 150', 'timestamp' => now()],
        ['objectname' => 'MCG +01-59-048', 'partofname' => 'Hickson 95', 'timestamp' => now()],
        ['objectname' => 'Hickson 95B', 'partofname' => 'Arp 150', 'timestamp' => now()],
    ]);

    $this->artisan('objects:repair-hickson-groups --apply')->assertSuccessful();

    $galaxy = hcg('MCG +01-59-048');
    expect(hcg('Hickson 95B'))->toBeNull()
        ->and(DB::table('objectnames')->where('slug', 'hickson-95b')->value('objectname'))->toBe('MCG +01-59-048')
        ->and((float) $galaxy->mag)->toBe(15.93)
        ->and((float) $galaxy->diam1)->toEqualWithDelta(41.4, 0.01)
        ->and((float) $galaxy->decl)->toEqualWithDelta(9.4949, 0.001)
        ->and(DB::table('objectpartof')->pluck('partofname')->all())->toBe(['Arp 150'])
        ->and(hcg('Arp 150')->type)->toBe('GALCL');

    $this->artisan('objects:repair-hickson-groups')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

it('names every group once in the catalog and keeps links to a group that is an object', function () {
    hcgObject('Hickson 1', 'GALCL', 0.433389, 25.7181);
    hcgName('Hickson 1', 'Hickson 1', 'hickson-1-1');
    hcgObject('Hickson 12', 'GALCL', 1.45944, -4.67056);
    DB::table('objectnames')->where('objectname', 'Hickson 12')->delete();
    hcgObject('MCG -04-02-019', 'GALXY', 0.570556, -21.4697);
    DB::table('objectpartof')->insert([
        ['objectname' => 'MCG -04-02-019', 'partofname' => 'Hickson 15', 'timestamp' => now()],
        ['objectname' => 'MCG -04-02-019', 'partofname' => 'Hickson 1', 'timestamp' => now()],
    ]);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('3 repairs. Written.')->assertSuccessful();

    expect(DB::table('objectnames')->where('catalog', 'Hickson')->orderBy('catindex')->pluck('slug', 'catindex')->all())
        ->toEqual(['1' => 'hickson-1', '12' => 'hickson-12'])
        ->and(DB::table('objectpartof')->pluck('partofname')->all())->toBe(['Hickson 1']);
});

it('takes the name of another galaxy away, so the import gives the right one', function () {
    hcgObject('Hickson 17', 'GALCL', 2.23508, 13.3133, ['diam1' => 60, 'diam2' => 60]);
    hcgObject('Hickson 71', 'GALCL', 14.1846, 25.485);
    hcgObject('Hickson 71C', 'GALXY', 14.1848, 25.4827);
    hcgObject('PGC 8560', 'GALXY', 2.23475, 13.3175);
    hcgName('PGC 8560', 'Hickson 71c', 'hickson-71c-1');
    DB::table('objectpartof')->insert(['objectname' => 'PGC 8560', 'partofname' => 'Hickson 71', 'timestamp' => now()]);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('2 repairs. Written.')->assertSuccessful();
    $this->artisan('objects:import-hickson-members --apply')->assertSuccessful();

    expect(DB::table('objectnames')->where('objectname', 'PGC 8560')->pluck('altname')->sort()->values()->all())->toBe(['Hickson 17C', 'PGC 8560'])
        ->and(DB::table('objectnames')->where('altname', 'Hickson 71C')->pluck('objectname')->all())->toBe(['Hickson 71C'])
        ->and(DB::table('objectpartof')->where('objectname', 'PGC 8560')->pluck('partofname')->all())->toBe(['Hickson 17']);
});

it('uses the PGC galaxy that is there for a member close to another one', function () {
    hcgObject('Hickson 17', 'GALCL', 2.23508, 13.3133, ['diam1' => 60, 'diam2' => 60]);
    hcgObject('PGC 8558', 'GALXY', 2.23436, 13.3133);
    hcgObject('Hickson 17B', 'GALXY', 2.234369, 13.31319);

    $this->artisan('objects:repair-hickson-groups --apply')->expectsOutputToContain('1 repairs. Written.')->assertSuccessful();
    expect(hcg('Hickson 17B'))->toBeNull()
        ->and(DB::table('objectnames')->where('altname', 'Hickson 17B')->value('objectname'))->toBe('PGC 8558');

    DB::table('objectnames')->where('altname', 'Hickson 17B')->delete();
    $this->artisan('objects:import-hickson-members --apply')->assertSuccessful();
    expect(hcg('Hickson 17B'))->toBeNull()
        ->and(DB::table('objectnames')->where('altname', 'Hickson 17B')->value('objectname'))->toBe('PGC 8558');
});

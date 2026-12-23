<?php

use App\Models\User;
use App\Services\ObjectMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function identityObject(string $name, string $type = 'GALXY'): void
{
    DB::table('objects')->insert([
        'name'          => $name, 'slug' => Str::slug($name), 'type' => $type, 'con' => 'DRA',
        'ra'            => 15.26, 'decl' => 56.33, 'mag' => 10.3, 'subr' => 99.9, 'pa' => 999, 'urano' => 0,
        'urano_new'     => 0, 'sky' => 0, 'millenium' => '', 'diam1' => 756.0, 'diam2' => 84.0,
        'datasource'    => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '', 'psa' => '',
        'torresB'       => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP'         => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0',
        'DeepskyHunter' => '0', 'Interstellarum' => '0', 'timestamp' => now(),
    ]);
    [$catalog, $index] = explode(' ', $name, 2);
    DB::table('objectnames')->insert(['objectname' => $name, 'catalog' => $catalog, 'catindex' => $index, 'altname' => $name, 'slug' => Str::slug($name), 'timestamp' => now()]);
}

function identityList(string ...$objects): int
{
    $owner = User::factory()->create();
    $list  = DB::table('observing_lists')->insertGetId(['name' => 'List '.Str::random(6), 'slug' => Str::random(10), 'owner_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($objects as $i => $object) {
        DB::table('observing_list_items')->insert(['observing_list_id' => $list, 'object_name' => $object, 'added_by_user_id' => $owner->id, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $list;
}

it('merges a duplicate into the object it is', function () {
    identityObject('NGC 5907');
    identityObject('NGC 5906');
    DB::table('objectnames')->insert(['objectname' => 'NGC 5907', 'catalog' => 'NGC', 'catindex' => '5906', 'altname' => 'NGC 5906', 'slug' => 'ngc-5906-1', 'timestamp' => now()]);
    DB::table('objectpartof')->insert(['objectname' => 'NGC 5906', 'partofname' => 'NGC 5907', 'timestamp' => now()]);
    $both        = identityList('NGC 5906', 'NGC 5907');
    $one         = identityList('NGC 5906');
    $observation = DB::table('observations')->insertGetId([
        'observer_username' => 'someone', 'target_type' => 'deepsky', 'target_table' => 'objects',
        'target_key'        => 'NGC 5906', 'target_name' => 'NGC 5906', 'observed_on' => '2013-07-08',
    ]);

    expect(ObjectMerger::merge('NGC 5906', 'NGC 5907'))->toBeTrue();

    expect(DB::table('objects')->where('name', 'NGC 5906')->exists())->toBeFalse()
        ->and(DB::table('observations')->find($observation)->target_key)->toBe('NGC 5907')
        // the duplicate's name row, with the slug of the old links
        ->and(DB::table('objectnames')->where('altname', 'NGC 5906')->get(['objectname', 'slug'])->all())
        ->toEqual([(object) ['objectname' => 'NGC 5907', 'slug' => 'ngc-5906']])
        ->and(DB::table('objectpartof')->count())->toBe(0)
        ->and(DB::table('observing_list_items')->where('observing_list_id', $both)->pluck('object_name')->all())->toBe(['NGC 5907'])
        ->and(DB::table('observing_list_items')->where('observing_list_id', $one)->pluck('object_name')->all())->toBe(['NGC 5907']);
});

it('repairs the identities only with --apply, and deletes objects without observations', function () {
    identityObject('UGC 12889');
    identityObject('MCG +08-01-018');
    identityObject('MCG +01-48-001');
    identityObject('KAZ 50');
    identityList('KAZ 50');

    $this->artisan('objects:repair-identities')->expectsOutputToContain('3 repairs.')->assertSuccessful();
    expect(DB::table('objects')->count())->toBe(4);

    $this->artisan('objects:repair-identities', ['--apply' => true])->assertSuccessful();

    expect(DB::table('objects')->orderBy('name')->pluck('name')->all())->toBe(['MCG +01-48-001', 'UGC 12889'])
        ->and(DB::table('objects')->where('name', 'MCG +01-48-001')->value('type'))->toBe('BRTNB')
        ->and(DB::table('objectnames')->where('altname', 'MCG +08-01-018')->value('objectname'))->toBe('UGC 12889')
        ->and(DB::table('objectnames')->where('altname', 'KAZ 50')->exists())->toBeFalse()
        ->and(DB::table('observing_list_items')->count())->toBe(0);

    $this->artisan('objects:repair-identities')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

it('merges the LDN dark nebulae that are a Barnard object and removes the wrong names', function () {
    foreach (['B 59', 'B 62', 'B 67', 'B 33', 'LDN 100', 'LDN 1630', 'LDN 1773'] as $name) {
        identityObject($name, 'DRKNB');
    }
    // the Barnard object has the name already, with the slug of the link to the LDN object
    foreach ([['LDN 100', 'B 62'], ['LDN 1773', 'B 59']] as [$ldn, $barnard]) {
        DB::table('objectnames')->where('altname', $ldn)->update(['slug' => Str::slug($ldn) . '-1']);
        DB::table('objectnames')->insert(['objectname' => $barnard, 'catalog' => 'LDN', 'catindex' => substr($ldn, 4), 'altname' => $ldn, 'slug' => Str::slug($ldn), 'timestamp' => now()]);
    }

    $this->artisan('objects:repair-identities', ['--apply' => true])->expectsOutputToContain('3 repairs. Written.')->assertSuccessful();

    expect(DB::table('objects')->orderBy('name')->pluck('name')->all())->toBe(['B 33', 'B 59', 'B 62', 'B 67', 'LDN 1630'])
        ->and(DB::table('objectnames')->where('altname', 'LDN 100')->get(['objectname', 'slug'])->all())->toEqual([(object) ['objectname' => 'B 62', 'slug' => 'ldn-100']])
        ->and(DB::table('objectnames')->where('altname', 'LDN 1773')->get(['objectname', 'slug'])->all())->toEqual([(object) ['objectname' => 'B 67', 'slug' => 'ldn-1773']])
        ->and(app(App\Services\ObservingListItemNameResolver::class)->resolve('LDN 1773'))->toBe('B 67');
    $this->artisan('objects:repair-identities')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

it('links the parts of a dark nebula instead of giving it their name', function () {
    foreach (['B 63', 'LDN 99', 'B 47', 'LDN 1791', 'LDN 1792'] as $name) {
        identityObject($name, 'DRKNB');
    }
    DB::table('objectnames')->where('altname', 'LDN 99')->update(['slug' => 'ldn-99-1']);
    DB::table('objectnames')->insert(['objectname' => 'B 63', 'catalog' => 'LDN', 'catindex' => '99', 'altname' => 'LDN 99', 'slug' => 'ldn-99', 'timestamp' => now()]);

    $this->artisan('objects:repair-identities', ['--apply' => true])->expectsOutputToContain('4 repairs. Written.')->assertSuccessful();

    expect(DB::table('objects')->orderBy('name')->pluck('name')->all())->toBe(['B 47', 'B 63', 'LDN 99'])
        ->and(DB::table('objectnames')->where('altname', 'LDN 99')->pluck('objectname')->all())->toBe(['LDN 99'])
        ->and(DB::table('objectnames')->where('objectname', 'B 47')->orderBy('altname')->pluck('altname')->all())->toBe(['B 47', 'LDN 1791', 'LDN 1792'])
        ->and(DB::table('objectpartof')->get(['objectname', 'partofname'])->all())->toEqual([(object) ['objectname' => 'LDN 99', 'partofname' => 'B 63']]);
    $this->artisan('objects:repair-identities')->expectsOutputToContain('0 repairs.')->assertSuccessful();
});

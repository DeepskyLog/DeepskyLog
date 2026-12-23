<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function darkNebula(string $name, float $ra, float $decl, float $mag, float $diam1): void
{
    DB::table('objects')->insert([
        'name'          => $name, 'slug' => Str::slug($name), 'type' => 'DRKNB', 'con' => 'ORI',
        'ra'            => $ra, 'decl' => $decl, 'mag' => $mag, 'subr' => 99.9, 'pa' => 999, 'urano' => 0,
        'urano_new'     => 0, 'sky' => 0, 'millenium' => '', 'diam1' => $diam1, 'diam2' => 0,
        'datasource'    => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '', 'psa' => '',
        'torresB'       => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP'         => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0',
        'DeepskyHunter' => '0', 'Interstellarum' => '0', 'timestamp' => now(),
    ]);
}

function darkNebulae(): array
{
    return DB::table('objects')->orderBy('name')->get(['name', 'ra', 'decl', 'mag', 'diam1'])
        ->mapWithKeys(fn ($o) => [$o->name => [round((float) $o->ra, 2), round((float) $o->decl, 1), (float) $o->mag, (float) $o->diam1]])->all();
}

beforeEach(function () {
    darkNebula('LDN 1', 16.4817, -16.1167, 15.6, 13.9);
    // a placeholder
    darkNebula('LDN 55', 17.3833, -23.8833, 14.0, 0.1);
    // entered in arcseconds
    darkNebula('LDN 935', 20.9467, 43.8667, 99.9, 9000.0);
    // the size and position of the Horsehead Nebula
    darkNebula('LDN 1630', 5.68306, -2.45833, 16.5, 4.0);
    darkNebula('B 33', 5.68167, -2.46667, 99.9, 60.0);
});

it('changes nothing without --apply', function () {
    $before = darkNebulae();
    $this->artisan('objects:repair-dark-nebulae', ['--drop-magnitudes' => true, '--move' => 'all'])
        ->expectsOutputToContain('3 sizes to repair.')
        ->assertSuccessful();
    expect(darkNebulae())->toBe($before);
});

it('repairs the sizes, and the magnitudes and positions only when asked', function () {
    $user = User::factory()->create();
    foreach (['LDN 1', 'LDN 935'] as $name) {
        DB::table('user_object_metrics')->insert(['user_id' => $user->id, 'instrument_id' => 1, 'location_id' => 1, 'object_name' => $name, 'contrast_reserve' => 0.3]);
    }

    $this->artisan('objects:repair-dark-nebulae', ['--apply' => true])->assertSuccessful();
    $repaired = darkNebulae();
    expect($repaired['LDN 1'])->toBe([16.48, -16.1, 15.6, 836.6])
        ->and($repaired['LDN 55'][3])->toBeGreaterThan(150.0)
        ->and($repaired['LDN 935'])->toBe([20.95, 43.9, 99.9, 9000.0])
        ->and($repaired['LDN 1630'])->toBe([5.68, -2.5, 16.5, 8803.5])
        ->and($repaired['B 33'][3])->toBe(60.0)
        ->and(DB::table('user_object_metrics')->pluck('object_name')->all())->toBe(['LDN 935']);

    $this->artisan('objects:repair-dark-nebulae', ['--apply' => true])->expectsOutputToContain('0 sizes to repair.')->assertSuccessful();
    expect(darkNebulae())->toBe($repaired);

    $this->artisan('objects:repair-dark-nebulae', ['--apply' => true, '--drop-magnitudes' => true, '--move' => 'LDN 1630'])->assertSuccessful();
    $moved = darkNebulae();
    expect($moved['LDN 1'][2])->toBe(99.9)
        ->and((float) DB::table('objects')->where('name', 'LDN 1')->value('SBObj'))->toBe(-999.0)
        ->and($moved['LDN 1630'])->toBe([5.76, -1.0, 99.9, 8803.5]);
});

it('moves the clouds with the wrong sign of the declination', function () {
    darkNebula('LDN 591', 18.61, 0.783, 99.9, 2000.0);
    $this->artisan('objects:repair-dark-nebulae', ['--apply' => true, '--move' => 'sign'])->expectsOutputToContain('1 objects to move.')->assertSuccessful();
    expect(darkNebulae()['LDN 591'])->toBe([18.61, -0.8, 99.9, 2000.0])
        ->and(darkNebulae()['LDN 1630'][1])->toBe(-2.5);
});

it('does not move an object that is not at a doubtful position', function () {
    $before = darkNebulae();
    $this->artisan('objects:repair-dark-nebulae', ['--apply' => true, '--move' => 'LDN 1'])->expectsOutputToContain('Not moved')->assertSuccessful();
    expect(darkNebulae()['LDN 1'][1])->toBe($before['LDN 1'][1]);
});

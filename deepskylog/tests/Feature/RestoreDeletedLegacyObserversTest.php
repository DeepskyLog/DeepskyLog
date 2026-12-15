<?php

use App\Models\User;
use App\Support\OAuthEmail;
use App\Support\TakenUsernames;
use Database\Seeders\GroupSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

// The old site deleted four observers without their observations; the
// command gives them an account with their equipment from the old database.

beforeEach(function () {
    $this->seed(GroupSeeder::class);
    config(['database.connections.legacy_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $old = Schema::connection('legacy_test');
    $old->create('instruments', function (Blueprint $t) {
        $t->integer('id'); $t->string('name'); $t->float('diameter'); $t->float('fd'); $t->integer('type');
        $t->integer('fixedMagnification'); $t->string('observer'); $t->integer('instrumentactive'); $t->string('timestamp');
    });
    $old->create('locations', function (Blueprint $t) {
        $t->integer('id'); $t->string('name'); $t->float('longitude'); $t->float('latitude'); $t->string('country');
        $t->string('timezone'); $t->float('limitingMagnitude'); $t->float('skyBackground'); $t->string('observer');
        $t->integer('locationactive'); $t->string('timestamp'); $t->integer('elevation');
    });
    $old->create('eyepieces', function (Blueprint $t) {
        $t->integer('id'); $t->string('name'); $t->float('focalLength'); $t->float('apparentFOV'); $t->string('observer');
        $t->float('maxFocalLength'); $t->integer('eyepieceactive'); $t->string('timestamp');
    });
    $old->create('filters', function (Blueprint $t) {
        $t->integer('id'); $t->string('name'); $t->integer('type'); $t->integer('color'); $t->string('wratten');
        $t->string('schott'); $t->string('observer'); $t->integer('filteractive'); $t->string('timestamp');
    });
    $o = DB::connection('legacy_test');
    $o->table('instruments')->insert([
        ['id' => 1519, 'name' => 'Zelfbouw Dobson ', 'diameter' => 203, 'fd' => 6.00493, 'type' => 3, 'fixedMagnification' => 0, 'observer' => 'vvs03065', 'instrumentactive' => 1, 'timestamp' => '20140412145500'],
        ['id' => 1520, 'name' => '7x50 verrekijker', 'diameter' => 50, 'fd' => 0, 'type' => 1, 'fixedMagnification' => 7, 'observer' => 'vvs03065', 'instrumentactive' => 1, 'timestamp' => '20140412145500'],
    ]);
    $o->table('locations')->insert(['id' => 1455, 'name' => 'Gr&egrave;zes', 'longitude' => 1.81667, 'latitude' => 44.6167, 'country' => 'France',
        'timezone' => 'Europe/Paris', 'limitingMagnitude' => -999, 'skyBackground' => -999, 'observer' => 'vvs03065', 'locationactive' => 1, 'timestamp' => '20140412145500', 'elevation' => 288]);
    $o->table('eyepieces')->insert(['id' => 111, 'name' => 'Televue 15mm Pl&ouml;ssl', 'focalLength' => 15, 'apparentFOV' => 52, 'observer' => 'vvs03065', 'maxFocalLength' => -1, 'eyepieceactive' => 1, 'timestamp' => '20140412145500']);
    $o->table('filters')->insert(['id' => 43, 'name' => 'Lumicon O-III', 'type' => 3, 'color' => 0, 'wratten' => '', 'schott' => '', 'observer' => 'vvs03065', 'filteractive' => 1, 'timestamp' => '20140412145500']);

    foreach ([1519, 1519, 1520] as $instrument) {
        DB::table('observations')->insert([
            'observer_username' => 'vvs03065', 'observed_on' => '2008-07-25', 'instrument_id' => $instrument, 'location_id' => 1455,
            'eyepiece_id' => $instrument === 1519 ? 111 : null, 'filter_id' => null,
            'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => 'M 31', 'target_name' => 'M 31',
            'has_drawing' => false, 'language' => 'nl', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
});

it('only lists what it would restore without --apply', function () {
    $this->artisan('users:restore-deleted-legacy-observers', ['--connection' => 'legacy_test'])
        ->expectsOutputToContain('vvs03065: 3 observations, 2 instruments, 1 locations, 1 eyepieces, 1 filters')
        ->assertSuccessful();

    expect(User::where('username', 'vvs03065')->exists())->toBeFalse();
});

it('restores the account with its equipment under the old ids', function () {
    $this->artisan('users:restore-deleted-legacy-observers', ['--connection' => 'legacy_test', '--apply' => true])->assertSuccessful();

    $user = User::where('username', 'vvs03065')->firstOrFail();
    expect(OAuthEmail::isGenerated($user->email))->toBeTrue()
        ->and(Hash::check('vvs03065', $user->password))->toBeFalse()
        ->and($user->sendMail)->toBeFalsy()
        ->and($user->isObserver())->toBeTrue()
        ->and($user->created_at->toDateString())->toBe('2008-07-25');

    $dobson = DB::table('instruments')->find(1519);
    expect($dobson->user_id)->toBe($user->id)
        ->and($dobson->name)->toBe('Zelfbouw Dobson')
        ->and((int) $dobson->aperture_mm)->toBe(203)
        ->and((float) $dobson->focal_length_mm)->toBe(1219.0)
        ->and((int) $dobson->observations)->toBe(2)
        ->and($dobson->slug)->not->toBe('');
    $binoculars = DB::table('instruments')->find(1520);
    expect($binoculars->focal_length_mm)->toBeNull()
        ->and((int) $binoculars->fixedMagnification)->toBe(7)
        ->and((int) $binoculars->instrument_type_id)->toBe(2);

    $location = DB::table('locations')->find(1455);
    expect($location->name)->toBe('Grèzes')->and($location->user_id)->toBe($user->id)->and((int) $location->observations)->toBe(3);
    expect(DB::table('eyepieces')->find(111)->name)->toBe('Televue 15mm Plössl')
        ->and((int) DB::table('eyepieces')->find(111)->observations)->toBe(2)
        ->and((int) DB::table('filters')->find(43)->type_id)->toBe(4);
    expect(DB::table('observations')->where('observer_username', 'vvs03065')->pluck('observer_user_id')->unique()->all())->toBe([$user->id]);
    expect(TakenUsernames::isTaken('vvs03065'))->toBeTrue();

    // A second run leaves the account alone.
    $this->artisan('users:restore-deleted-legacy-observers', ['--connection' => 'legacy_test', '--apply' => true])
        ->expectsOutputToContain('vvs03065: has an account, skipped.');
    expect(User::where('username', 'vvs03065')->count())->toBe(1);
});

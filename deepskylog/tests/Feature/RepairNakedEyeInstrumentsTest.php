<?php

use App\Livewire\CreateInstrument;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\MountType;
use App\Models\User;
use Database\Factories\InstrumentFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// A "naked eye" with an aperture above Instrument::NAKED_EYE_MAX_APERTURE_MM is
// binoculars or a finder with the wrong type (instruments:repair-naked-eye).

function nakedEyeTypes(): array
{
    return [
        'eye' => InstrumentType::firstOrCreate(['name' => Instrument::NAKED_EYE_TYPE], ['flip_image' => 0, 'flop_image' => 0])->id,
        'binoculars' => InstrumentType::firstOrCreate(['name' => Instrument::BINOCULARS_TYPE], ['flip_image' => 0, 'flop_image' => 0])->id,
        'finder' => InstrumentType::firstOrCreate(['name' => 'Finderscope'], ['flip_image' => 1, 'flop_image' => 0])->id,
    ];
}

function nakedEyeInstrument(User $user, string $name, int $apertureMm, int $typeId): Instrument
{
    return InstrumentFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'name' => $name, 'aperture_mm' => $apertureMm,
        'fixedMagnification' => 1, 'instrument_type_id' => $typeId, 'flip_image' => false, 'flop_image' => false,
        'mount_type_id' => MountType::firstOrCreate(['name' => 'Alt/Azimuth'])->id,
    ]);
}

it('gives naked-eye instruments above 10 mm the type Binoculars or Finderscope', function () {
    $types = nakedEyeTypes();
    $user = User::factory()->create();
    $eye = nakedEyeInstrument($user, 'Naked eye', 7, $types['eye']);
    $binoculars = nakedEyeInstrument($user, 'Omegon 20x80 Nightstar', 80, $types['eye']);
    $finder = nakedEyeInstrument($user, '8x50 finder', 50, $types['eye']);
    DB::table('user_object_metrics')->insert([
        'user_id' => $user->id, 'instrument_id' => $binoculars->id, 'location_id' => 1, 'object_name' => 'M 1', 'contrast_reserve' => 0.5,
    ]);

    // A dry run changes nothing
    $this->artisan('instruments:repair-naked-eye')->assertSuccessful();
    expect($binoculars->fresh()->instrument_type_id)->toBe($types['eye']);

    $this->artisan('instruments:repair-naked-eye --apply')->assertSuccessful();

    expect($eye->fresh()->instrument_type_id)->toBe($types['eye'])
        ->and($binoculars->fresh()->instrument_type_id)->toBe($types['binoculars'])
        ->and($finder->fresh()->instrument_type_id)->toBe($types['finder'])
        ->and((bool) $finder->fresh()->flip_image)->toBeTrue()
        ->and(DB::table('user_object_metrics')->where('instrument_id', $binoculars->id)->exists())->toBeFalse()
        ->and($eye->fresh()->isNakedEye())->toBeTrue();
});

it('refuses a naked eye with an aperture above 10 mm on the instrument form', function () {
    $types = nakedEyeTypes();
    $user = User::factory()->create(['showInches' => false]);
    $this->actingAs($user);

    Livewire::test(CreateInstrument::class)
        ->set('name', 'Omegon 20x80')
        ->set('instrument_type_id', $types['eye'])
        ->set('aperture_mm', 80)
        ->set('fixedMagnification', 20)
        ->set('mount_type_id', MountType::firstOrCreate(['name' => 'Alt/Azimuth'])->id)
        ->call('save')
        ->assertHasErrors(['aperture_mm']);

    expect(Instrument::where('user_id', $user->id)->exists())->toBeFalse();
});

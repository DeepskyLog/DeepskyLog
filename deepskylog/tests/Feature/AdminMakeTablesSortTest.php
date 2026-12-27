<?php

use App\Livewire\AdminEyepieceTable;
use App\Livewire\AdminEyepieceTypeTable;
use App\Livewire\AdminFilterTable;
use App\Livewire\AdminInstrumentTable;
use App\Livewire\AdminLensTable;
use App\Models\EyepieceMake;
use App\Models\EyepieceType;
use App\Models\FilterMake;
use App\Models\InstrumentMake;
use App\Models\LensMake;
use App\Models\User;
use Database\Factories\EyepieceFactory;
use Database\Factories\InstrumentFactory;
use Livewire\Livewire;

test('the instrument makes can be sorted on their number of instruments', function () {
    test()->actingAs(User::factory()->create());

    $few = InstrumentMake::firstOrCreate(['name' => 'Few Optics']);
    $many = InstrumentMake::firstOrCreate(['name' => 'Many Optics']);
    InstrumentFactory::new()->create(['make_id' => $few->id, 'observer' => '']);
    InstrumentFactory::new()->count(3)->create(['make_id' => $many->id, 'observer' => '']);

    Livewire::test(AdminInstrumentTable::class)
        ->set('search', 'Optics')
        ->call('sortBy', 'number_of_instruments')
        ->assertOk()
        ->assertSeeInOrder(['Few Optics', 'Many Optics'])
        ->call('sortBy', 'number_of_instruments')
        ->assertSeeInOrder(['Many Optics', 'Few Optics']);
});

test('the eyepiece makes can be sorted on their number of eyepieces', function () {
    test()->actingAs(User::factory()->create());

    $few = EyepieceMake::firstOrCreate(['name' => 'Few Oculars']);
    $many = EyepieceMake::firstOrCreate(['name' => 'Many Oculars']);
    EyepieceFactory::new()->create(['make_id' => $few->id, 'observer' => '']);
    EyepieceFactory::new()->count(3)->create(['make_id' => $many->id, 'observer' => '']);

    Livewire::test(AdminEyepieceTable::class)
        ->set('search', 'Oculars')
        ->call('sortBy', 'number_of_eyepieces')
        ->assertOk()
        ->assertSeeInOrder(['Few Oculars', 'Many Oculars'])
        ->call('sortBy', 'number_of_eyepieces')
        ->assertSeeInOrder(['Many Oculars', 'Few Oculars']);
});

test('the admin tables of makes and types show the creation date and sort on id', function (string $table, string $model) {
    test()->actingAs(User::factory()->create());

    $attributes = $model === EyepieceType::class
        ? ['eyepiece_makes_id' => EyepieceMake::firstOrCreate(['name' => 'Some make'])->id]
        : [];
    test()->travelTo('2026-03-04 12:00:00');
    $model::create(['name' => 'Zz Sorttest'] + $attributes);
    test()->travelTo('2026-05-06 12:00:00');
    $model::create(['name' => 'Aa Sorttest'] + $attributes);

    $component = Livewire::test($table)
        ->set('search', 'Sorttest')
        ->assertSee('2026-03-04')
        ->assertSee('2026-05-06')
        ->set('sortField', 'name')
        ->assertSeeInOrder(['Aa Sorttest', 'Zz Sorttest'])
        ->call('sortBy', 'id')
        ->assertOk();

    expect($component->instance()->columns()[0]->sortable)->toBeTrue();
    $component->set('sortDirection', 'asc')->assertSeeInOrder(['Zz Sorttest', 'Aa Sorttest'])
        ->set('sortDirection', 'desc')->assertSeeInOrder(['Aa Sorttest', 'Zz Sorttest']);
})->with([
    [AdminInstrumentTable::class, InstrumentMake::class],
    [AdminEyepieceTable::class, EyepieceMake::class],
    [AdminEyepieceTypeTable::class, EyepieceType::class],
    [AdminLensTable::class, LensMake::class],
    [AdminFilterTable::class, FilterMake::class],
]);

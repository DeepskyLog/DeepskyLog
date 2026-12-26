<?php

use App\Livewire\EyepieceTable;
use App\Livewire\FilterTable;
use App\Livewire\InstrumentTable;
use App\Livewire\LensTable;
use App\Livewire\LocationTable;
use App\Models\User;
use Database\Factories\EyepieceFactory;
use Database\Factories\FilterFactory;
use Database\Factories\InstrumentFactory;
use Database\Factories\LensFactory;
use Database\Factories\LocationFactory;
use Livewire\Livewire;

/** The "Show" select (all, active, inactive) above the equipment and location tables. */
beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create(['username' => 'tester']);
    $this->actingAs($this->user);

    // The table as the page shows it after a choice, which loads the page again
    $this->choose = function (string $table, string $value) {
        Livewire::withoutLazyLoading(); // holds for one component
        Livewire::test($table)->call('filterActive', $value)->assertOk();
        Livewire::withoutLazyLoading();

        return Livewire::test($table);
    };
});

it('shows only the active or inactive rows, and remembers the choice', function (string $table, string $factory) {
    foreach (['Used item' => 1, 'Shelved item' => 0] as $name => $active) {
        $factory::new()->create(['user_id' => $this->user->id, 'observer' => $this->user->username, 'name' => $name, 'active' => $active]);
    }

    Livewire::withoutLazyLoading();
    Livewire::test($table)->assertSee('Used item')->assertSee('Shelved item')->assertSeeHtml('active-filter-');

    ($this->choose)($table, 'active')->assertSet('activeFilter', 'active')->assertSee('Used item')->assertDontSee('Shelved item');
    ($this->choose)($table, 'inactive')->assertSee('Shelved item')->assertDontSee('Used item');
    ($this->choose)($table, 'nonsense')->assertSet('activeFilter', '')->assertSee('Used item')->assertSee('Shelved item');
})->with([
    'instruments' => [InstrumentTable::class, InstrumentFactory::class],
    'eyepieces' => [EyepieceTable::class, EyepieceFactory::class],
    'lenses' => [LensTable::class, LensFactory::class],
    'filters' => [FilterTable::class, FilterFactory::class],
    'locations' => [LocationTable::class, LocationFactory::class],
]);

it('keeps the groups when few rows are active', function () {
    foreach (range(1, 5) as $i) {
        LocationFactory::new()->create(['user_id' => $this->user->id, 'observer' => $this->user->username, 'name' => "Site $i", 'country' => 'Belgium', 'active' => $i === 1]);
    }

    Livewire::withoutLazyLoading();
    Livewire::test(LocationTable::class)->call('groupRows', 'country');

    ($this->choose)(LocationTable::class, 'active')
        ->assertSet('groupBy', 'country')
        ->assertSee('Site 1')->assertDontSee('Site 2')
        ->assertSeeHtml('group-rows-location-table');
});

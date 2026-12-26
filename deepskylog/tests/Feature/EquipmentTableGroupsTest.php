<?php

use App\Livewire\InstrumentTable;
use App\Livewire\LocationTable;
use App\Livewire\ObservationSearchTable;
use App\Models\Instrument;
use App\Models\InstrumentMake;
use App\Models\InstrumentType;
use App\Models\User;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** The table after a choice in its "Group by" select, which loads the page again. */
function groupedTable(string $table, string $field)
{
    Livewire::withoutLazyLoading(); // holds for one component
    Livewire::test($table)->call('groupRows', $field)->assertOk();
    Livewire::withoutLazyLoading();

    return Livewire::test($table);
}

/** Grouping the rows of the equipment tables, and asking before a row is deleted. */
beforeEach(function () {
    $this->user = User::factory()->withPersonalTeam()->create(['username' => 'tester']);
    $this->actingAs($this->user);
    Livewire::withoutLazyLoading();

    $this->instrument = fn (string $name, string $type, string $make = '') => InstrumentFactory::new()->create([
        'user_id' => $this->user->id,
        'observer' => $this->user->username,
        'name' => $name,
        'observations' => 0,
        'instrument_type_id' => InstrumentType::firstOrCreate(['name' => $type])->id,
        'make_id' => InstrumentMake::firstOrCreate(['name' => $make])->id,
    ]);
});

it('groups the instruments per type or make, and remembers the choice', function () {
    foreach (['D one' => 'Reflector', 'A two' => 'Refractor', 'C three' => 'Reflector', 'B four' => 'Refractor', 'E five' => 'Reflector'] as $name => $type) {
        ($this->instrument)($name, $type, $type === 'Reflector' ? 'Smith & Sons' : '');
    }

    Livewire::test(InstrumentTable::class)
        ->assertSee(__('Group by'))
        ->assertDontSeeHtml('data-pg-group');

    groupedTable(InstrumentTable::class, 'instrument_type_name')
        ->assertSet('groupBy', 'instrument_type_name')
        ->assertSeeInOrder(['data-pg-group', 'Reflector', 'C three', 'D one', 'E five', 'data-pg-group', 'Refractor', 'A two', 'B four'], false)
        ->call('sortBy', 'name')->call('sortBy', 'name')
        ->assertSeeInOrder(['E five', 'D one', 'C three', 'B four', 'A two']);

    groupedTable(InstrumentTable::class, 'makestr')
        ->assertSeeHtml('Smith &amp; Sons')
        ->assertDontSeeHtml('Smith &amp;amp; Sons');

    groupedTable(InstrumentTable::class, 'user_id')
        ->assertSet('groupBy', '')
        ->assertDontSeeHtml('data-pg-group');

    expect(DB::table('user_preferences')->where('user_id', $this->user->id)->where('key', 'group_rows:instrument-table')->pluck('value')->all())
        ->toBe(['']);
});

it('exports a grouped table', function () {
    foreach (range(1, 5) as $i) {
        ($this->instrument)("Scope $i", $i % 2 ? 'Reflector' : 'Refractor');
    }

    groupedTable(InstrumentTable::class, 'instrument_type_name')
        ->call('exportToCsv')
        ->assertOk()
        ->assertFileDownloaded();
});

it('does not offer groups for a few rows', function () {
    ($this->instrument)('Only one', 'Reflector');

    Livewire::test(InstrumentTable::class)->assertDontSeeHtml('group-rows-instrument-table');
});

it('groups the locations per country', function () {
    foreach (['Belgium', 'France', 'Belgium', 'France', 'Belgium'] as $i => $country) {
        LocationFactory::new()->create(['user_id' => $this->user->id, 'observer' => $this->user->username, 'name' => "Site $i", 'country' => $country]);
    }

    groupedTable(LocationTable::class, 'country')
        ->assertSeeInOrder(['data-pg-group', 'Site 0', 'Site 2', 'Site 4', 'data-pg-group', 'Site 1', 'Site 3'], false);
});

it('asks before it deletes an instrument, naming it', function () {
    $instrument = ($this->instrument)('Bob"s 8" <b>', 'Reflector');

    $html = Livewire::test(InstrumentTable::class)->html();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $link = (new DOMXPath($dom))->query('//a[contains(@*[name()="wire:click.prevent"], "clickToDelete")]')->item(0);

    expect($link)->not->toBeNull()
        ->and($link->getAttribute('wire:confirm'))->toBe('Are you sure you want to delete Bob"s 8" <b>? This cannot be undone.')
        ->and($link->hasAttribute('data-pg-confirm-danger'))->toBeTrue()
        ->and(Instrument::find($instrument->id))->not->toBeNull();
});

it('keeps the object in view and counts without the unused joins in the observation search', function () {
    $table = new ObservationSearchTable;
    $table->boot();

    expect(collect($table->columns())->firstWhere('field', 'target_name_link')->sticky)->toBe('left')
        ->and(collect($table->setUp())->contains(fn ($part) => ($part->countWithoutUnusedJoins ?? false) === true))->toBeTrue();
});

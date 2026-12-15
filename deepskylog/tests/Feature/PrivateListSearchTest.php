<?php

use App\Livewire\AdvancedObjectSearchTable;
use App\Livewire\ObservationSearchTable;
use App\Models\ObservingList;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

// The search tables take the observing lists to search in from the query
// string (?observing_lists[]=) and the browser: a private list's objects and
// times are its owner's only (ObservingListPolicy::view()).

function plsObject(string $name, float $ra): void
{
    DB::table('objects')->insert([
        'name'          => $name, 'slug' => Str::slug($name), 'type' => 'GALXY', 'con' => 'AND',
        'ra'            => $ra, 'decl' => 40.0, 'mag' => 8.0, 'subr' => 13.0, 'pa' => 0, 'urano' => 0,
        'urano_new'     => 0, 'sky' => 0, 'millenium' => '', 'diam1' => 300.0, 'diam2' => 200.0,
        'datasource'    => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '', 'psa' => '',
        'torresB'       => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP'         => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0',
        'DeepskyHunter' => '0', 'Interstellarum' => '0', 'timestamp' => now(),
    ]);
    DB::table('search_index')->insert([
        'name'         => $name, 'name_normalized' => mb_strtolower($name), 'source_table' => 'objects', 'source_pk' => Str::slug($name),
        'display_name' => $name, 'source_type' => 'GALXY', 'ra' => $ra, 'decl' => 40.0, 'name_unique' => true,
        'created_at'   => now(), 'updated_at' => now(),
    ]);
}

function plsTable(string $class, array $listIds, string $mode = 'in')
{
    return Livewire::withoutLazyLoading()->test($class, ['filters' => [
        'observing_lists' => array_map('strval', $listIds), 'observing_lists_mode' => $mode,
    ]]);
}

beforeEach(function () {
    plsObject('NGC 7001', 21.0);
    plsObject('NGC 7002', 21.1);
    $this->owner   = User::factory()->create();
    $this->private = ObservingList::createWithObjects($this->owner, 'Secret targets', ['NGC 7001']);
    $this->public  = ObservingList::createWithObjects($this->owner, 'Shared targets', ['NGC 7002'], public: true);
});

it('gives only the lists the viewer may see', function () {
    $other = User::factory()->create();
    $ids   = [$this->private->id, $this->public->id, 999999, 'x'];

    expect(ObservingList::viewableIds($ids, null))->toBe([$this->public->id])
        ->and(ObservingList::viewableIds($ids, $other))->toBe([$this->public->id])
        ->and(ObservingList::viewableIds($ids, $this->owner))->toBe([$this->private->id, $this->public->id])
        ->and(ObservingList::viewableIds([], $this->owner))->toBe([]);
});

it('does not show the objects of a private list to a guest or another observer', function () {
    $html = plsTable(AdvancedObjectSearchTable::class, [$this->private->id])->html();
    expect($html)->not->toContain('NGC 7001');

    $this->actingAs(User::factory()->create());
    $html = plsTable(AdvancedObjectSearchTable::class, [$this->private->id])->html();
    expect($html)->not->toContain('NGC 7001');

    // Nor through a property changed in the browser after the table was made
    $html = plsTable(AdvancedObjectSearchTable::class, [$this->public->id])
        ->set('observingLists', [(string) $this->private->id])
        ->html();
    expect($html)->not->toContain('NGC 7001');
});

it('shows the objects of a public list, and of a private list to its owner', function () {
    expect(plsTable(AdvancedObjectSearchTable::class, [$this->public->id])->html())->toContain('NGC 7002');

    $this->actingAs($this->owner);
    expect(plsTable(AdvancedObjectSearchTable::class, [$this->private->id])->html())->toContain('NGC 7001');
});

it('does not reveal a private list through the search page', function () {
    $this->get('/search/advanced/results?observing_lists[]='.$this->private->id)
        ->assertOk()
        ->assertDontSee('NGC 7001');
});

it('does not filter observations on a private list of someone else', function () {
    foreach (['NGC 7001', 'NGC 7002'] as $name) {
        DB::table('observations')->insert([
            'observer_username' => $this->owner->username, 'observed_on' => '2024-01-01',
            'target_type'       => 'deepsky', 'target_table' => 'objects', 'target_key' => $name, 'target_name' => $name,
            'has_drawing'       => false, 'language' => 'en', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // "Not in" a private list must not show which observations are in it
    $this->actingAs(User::factory()->create());
    $html = plsTable(ObservationSearchTable::class, [$this->private->id], 'not_in')->html();
    expect($html)->not->toContain('NGC 7002')
        ->and($html)->not->toContain('NGC 7001');

    $this->actingAs($this->owner);
    $html = plsTable(ObservationSearchTable::class, [$this->private->id], 'not_in')->html();
    expect($html)->toContain('NGC 7002')
        ->and($html)->not->toContain('NGC 7001');
});

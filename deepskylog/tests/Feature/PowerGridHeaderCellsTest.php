<?php

use App\Livewire\InstrumentTable;
use App\Models\User;
use Database\Factories\InstrumentFactory;
use Livewire\Livewire;

// The responsive script of PowerGrid pairs the header and row cells by
// position, so the header has to leave out the ->hidden() columns as the rows
// do, and may not force "max-content", which keeps columns from collapsing
// (resources/views/vendor/livewire-powergrid/components/structure/table/cols.blade.php).
test('the header of a table has the columns of its rows', function () {
    $user = User::factory()->withPersonalTeam()->create(['username' => 'tester']);
    $this->actingAs($user);
    InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => 'tester', 'name' => 'My telescope']);

    expect(theme_view('table.cols'))->toBe('livewire-powergrid::components.structure.table.cols');

    $table = Livewire::withoutLazyLoading()->test(InstrumentTable::class);

    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$table->html());
    $xpath = new DOMXPath($dom);
    $headers = $xpath->query('//thead//th[@data-column]');
    $row = $xpath->query('//tbody//tr[contains(., "My telescope")]')->item(0);

    $fields = collect($headers)->map(fn ($th) => $th->getAttribute('data-column'));
    // The table has a hidden Name column for the exports next to the visible one.
    expect($fields->filter(fn ($field) => $field === 'name'))->toHaveCount(1);

    expect($xpath->query('ancestor::table[1]//thead//tr[1]/th', $row)->length)
        ->toBe($xpath->query('./td', $row)->length);

    foreach ($headers as $th) {
        expect($th->getAttribute('style'))->not->toContain('max-content');
    }
});

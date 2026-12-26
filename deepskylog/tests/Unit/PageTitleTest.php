<?php

use App\Support\PageTitle;

beforeEach(fn () => config(['app.name' => 'DeepskyLog']));

it('takes only the heading of a header that also holds controls', function () {
    $header = '<div><h2 class="text-xl">Popular <span>objects</span></h2>'
        .'<form><label>Observers from</label><select><option>Belgium</option></select></form></div>';

    expect(PageTitle::for('', $header, '<h1>Other</h1>'))->toBe('Popular objects · DeepskyLog');
});

it('takes the whole text of a header without a heading', function () {
    expect(PageTitle::for('', ' New &amp; old ', ''))->toBe('New & old · DeepskyLog');
});

it('prefers the title slot, and falls back on the first heading of the page', function () {
    expect(PageTitle::for('Title', '<h2>Header</h2>', '<h1>Page</h1>'))->toBe('Title · DeepskyLog')
        ->and(PageTitle::for('', '', '<h2>Section</h2><h1>Page</h1>'))->toBe('Page · DeepskyLog')
        ->and(PageTitle::for('', '', ''))->toBe('DeepskyLog');
});

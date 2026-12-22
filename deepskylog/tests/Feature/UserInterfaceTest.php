<?php

use App\Models\DeepskyType;
use App\Models\User;
use App\Support\PageTitle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('names the page in the title of the browser tab', function () {
    config(['app.name' => 'DeepskyLog']);

    expect(PageTitle::for('M 31', '<h1>Other</h1>', ''))->toBe('M 31 · DeepskyLog')
        ->and(PageTitle::for('', '<h2>My  <b>lists</b></h2>', '<h1>Other</h1>'))->toBe('My lists · DeepskyLog')
        ->and(PageTitle::for('', '', '<h2>Second</h2><h1 class="x">Tom &amp; Jerry</h1>'))->toBe('Tom & Jerry · DeepskyLog')
        ->and(PageTitle::for('', '', '<p>No heading</p>'))->toBe('DeepskyLog')
        ->and(PageTitle::for('DeepskyLog', '', ''))->toBe('DeepskyLog');
});

it('gives a page one title', function () {
    $html = $this->get('/popular-objects')->assertOk()->getContent();
    $head = substr($html, 0, strpos($html, '</head>'));

    expect(preg_match_all('/<title>(.*?)<\/title>/s', $head, $titles))->toBe(1)
        ->and(trim($titles[1][0]))->toEndWith(' · '.config('app.name'));
});

it('translates the names of the object types', function () {
    app()->setLocale('en');
    expect(DeepskyType::label('GALAXY'))->toBe(__('GALAXY'))->and(DeepskyType::label(null))->toBe('');

    app()->setLocale('nl');
    expect(DeepskyType::label('Open cluster'))->toBe('Open sterrenhoop');
});

it('writes dates in the date pickers day first, except for observers who use inches', function () {
    expect((new User)->forceFill(['showInches' => false])->datePickerFormat())->toBe('DD/MM/YYYY')
        ->and((new User)->forceFill(['showInches' => true])->datePickerFormat())->toBe('MM/DD/YYYY');
});

it('offers guests to log in and choose a language in the menu of a phone', function () {
    $html = $this->get('/popular-objects')->assertOk()->getContent();
    $menu = substr($html, strpos($html, 'Responsive Navigation Menu'));

    expect($menu)->toContain('href="'.route('login').'"')
        ->and($menu)->toContain('href="/language/nl"')
        ->and($menu)->not->toContain('My quick links');
});

it('translates the headers of the equipment tables', function (string $table) {
    app()->setLocale('nl');
    $this->actingAs(User::factory()->create());

    $titles = collect(app($table)->columns())->pluck('title');

    expect($titles)->toContain(__('Name'))->and($titles)->not->toContain('Name')->and($titles)->not->toContain('Created at');
})->with([
    App\Livewire\EyepieceTable::class,
    App\Livewire\FilterTable::class,
    App\Livewire\InstrumentTable::class,
    App\Livewire\LensTable::class,
    App\Livewire\LocationTable::class,
]);

it('has a text for the previous and next page in every language', function (string $language) {
    app()->setLocale($language);

    foreach (['pagination.next', 'pagination.previous'] as $key) {
        expect(__($key))->not->toBe('')->not->toBe($key)->not->toContain('&');
    }
})->with(['en', 'nl', 'fr', 'de', 'es', 'sv']);

it('names the log in and register pages', function () {
    $this->get('/login')->assertSee('<title>'.__('Log in').' · ', false);
    $this->get('/register')->assertSee('<title>'.__('Register').' · ', false);
});

it('gives a page one main heading, also when its header slot has a heading', function (string $uri) {
    $html = $this->actingAs(User::factory()->create()->fresh())->get($uri)->assertOk()->getContent();

    expect(preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/s', $html, $headings))->toBe(1)
        ->and(trim(strip_tags($headings[1][0])))->not->toBe('')
        ->and($headings[1][0])->not->toMatch('/<h[1-6]\b/');
})->with(['/', '/observations', '/observing-lists/trip', '/instrument', '/eyepiece/create', '/user/profile', '/sessions', '/search/advanced']);

it('gives the script that names the controls of the packages its texts', function () {
    app()->setLocale('en');
    $html = $this->get('/popular-objects')->assertOk()->getContent();
    preg_match('/<script type="application\/json" id="dsl-control-labels">(.*?)<\/script>/s', $html, $match);
    $texts = json_decode($match[1] ?? '', true);

    preg_match_all('/texts\.(\w+)/', file_get_contents(resource_path('js/control-labels.js')), $used);
    expect(array_diff($used[1], array_keys($texts)))->toBe([]);
});

it('gives the pages of the administrators one main heading', function (string $uri) {
    $html = $this->actingAs($this->createUserAndAssignToTeam('Administrators'))->get($uri)->assertOk()->getContent();

    expect(preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/s', $html))->toBe(1);
})->with([
    '/observers/admin', '/admin/check-objects', '/admin/complete-catalogs', '/admin/news', '/admin/news/create',
    '/admin/objects-of-the-month', '/admin/great-red-spot', '/admin/challenges', '/admin/challenges/create',
    '/admin/object-reviews', '/admin/objects/import', '/admin/suspect-observations', '/sketch-of-the-week/create',
    '/sketch-of-the-month/create', '/admin/instrument', '/admin/eyepiece', '/admin/eyepiece-types', '/admin/lens', '/admin/filter',
]);

it('translates the headers of the tables of makes and types', function (string $table) {
    app()->setLocale('nl');
    $titles = array_map(fn ($column) => (string) $column->title, (new $table)->columns());

    expect($titles)->toContain('Naam')->toContain('Actie')
        ->and(implode(' ', $titles))->toContain('Aantal')->not->toContain('Number of');
})->with([
    App\Livewire\AdminInstrumentTable::class, App\Livewire\AdminEyepieceTable::class, App\Livewire\AdminEyepieceTypeTable::class,
    App\Livewire\AdminLensTable::class, App\Livewire\AdminFilterTable::class,
]);

it('shows a page that does not exist in the layout and the language of the visitor', function (string $uri) {
    $user = User::factory()->create(['language' => 'nl']);

    $html = $this->actingAs($user)->get($uri)->assertNotFound()->getContent();

    expect($html)->toContain('Pagina niet gevonden')->toContain('name="q"')->toContain('<html lang="nl">')
        ->and($html)->not->toContain('id="dsl-aside"')
        ->and(substr_count($html, '<h1'))->toBe(1);
})->with([
    'no route'    => '/this-page-does-not-exist/at-all',
    'no model'    => '/news/999999',
    'abort(404)'  => '/object/this-object-does-not-exist-404',
]);

it('gives a missing file a page without a session', function (string $uri) {
    $response = $this->get($uri)->assertNotFound()->assertSee('Page not found');

    expect($response->headers->getCookies())->toBe([])
        ->and($response->getContent())->not->toContain('name="q"');
})->with(['/wp-login.php', '/images/missing.png', '/.env', '/.git/config']);

it('answers a missing page with JSON when that is asked', function () {
    $this->getJson('/this-page-does-not-exist')->assertNotFound()->assertJsonStructure(['message']);
});

it('shows the error pages in the style and language of the site', function (int $code, string $title) {
    Route::middleware('web')->get('/error-test', fn () => abort($code));
    config(['app.debug' => false]);

    $html = $this->actingAs(User::factory()->create(['language' => 'nl']))->get('/error-test')->assertStatus($code)->getContent();

    expect($html)->toContain($title)->toContain('>'.$code.'</text>')
        ->and(substr_count($html, '<h1'))->toBe(1);
})->with([
    [401, 'Je moet inloggen'], [403, 'Geen toegang'], [404, 'Pagina niet gevonden'], [418, 'Deze aanvraag is niet mogelijk'],
    [419, 'Deze pagina is verlopen'], [429, 'Te veel aanvragen'], [500, 'Er ging iets mis'], [502, 'Er ging iets mis'],
    [503, 'DeepskyLog wordt bijgewerkt'],
]);

it('shows the page of a server error without the database', function () {
    Route::get('/error-test', fn () => throw new RuntimeException('secret detail'));
    config(['app.debug' => false]);
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    $this->get('/error-test')->assertStatus(500)->assertSee('Something went wrong')->assertDontSee('secret detail');

    expect($queries)->toBe(0);
});

it('links an expired form to the page it was on, never to another site', function () {
    Route::middleware('web')->get('/error-test', fn () => abort(419));

    $this->get('/error-test', ['Referer' => url('/messages/create')])->assertSee('href="'.url('/messages/create').'"', false);
    $this->get('/error-test', ['Referer' => 'https://evil.example/x'])->assertDontSee('evil.example');
});

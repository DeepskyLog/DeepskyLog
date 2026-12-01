<?php

use App\Models\Observation;
use App\Models\User;

function searchDrawingObservation(User $user, string $object, string $date, string $language, bool $drawing): void
{
    Observation::query()->create([
        'observer_username' => $user->username,
        'observer_user_id' => $user->id,
        'observed_on' => $date,
        'target_type' => 'deepsky',
        'target_table' => 'objects',
        'target_key' => $object,
        'target_name' => $object,
        'language' => $language,
        'has_drawing' => $drawing,
        'drawing_filename' => $drawing ? 'observations/'.str($object)->slug().'-'.$date.'.jpg' : null,
        'legacy_source' => null,
    ]);
}

it('links to the drawings from both observation search result pages', function () {
    $this->get(route('search.observations.advanced.results', ['languages' => ['en']]))
        ->assertOk()
        ->assertSee('Show all drawings')
        ->assertSee(route('observations.search.drawings', ['languages' => ['en']]), false);

    $this->get(route('observations.search', ['q' => 'NGC 2392']))
        ->assertOk()
        ->assertSee(route('observations.search.drawings', ['q' => 'NGC 2392']), false);
});

it('shows only the drawings of the observations the advanced search finds', function () {
    $user = User::factory()->create(['username' => 'drawer', 'slug' => 'drawer']);
    searchDrawingObservation($user, 'NGC 2392', '2026-05-03', 'en', true);
    searchDrawingObservation($user, 'NGC 7662', '2026-05-04', 'en', false);
    searchDrawingObservation($user, 'M 45', '2026-05-05', 'nl', true);

    $response = $this->get(route('observations.search.drawings', ['languages' => ['en']]));

    $response->assertOk();
    $response->assertViewIs('observations.search-drawings');
    expect($response->viewData('drawings')->pluck('target_name')->all())->toBe(['NGC 2392']);
    $response->assertSee('ngc-2392-2026-05-03.jpg', false);
    $response->assertSee(route('search.observations.advanced.results', ['languages' => ['en']]), false);
});

it('shows the drawings of the simple observation search', function () {
    $user = User::factory()->create(['username' => 'drawer', 'slug' => 'drawer']);
    searchDrawingObservation($user, 'NGC 2392', '2026-05-03', 'en', true);
    searchDrawingObservation($user, 'M 45', '2026-05-05', 'en', true);

    $response = $this->get(route('observations.search.drawings', ['q' => 'NGC 2392']));

    $response->assertOk();
    expect($response->viewData('drawings')->pluck('target_name')->all())->toBe(['NGC 2392']);
});

it('says so when none of the observations has a drawing', function () {
    $user = User::factory()->create(['username' => 'drawer', 'slug' => 'drawer']);
    searchDrawingObservation($user, 'NGC 7662', '2026-05-04', 'en', false);

    $this->get(route('observations.search.drawings', ['languages' => ['en']]))
        ->assertOk()
        ->assertSee('None of the observations found has a drawing.');
});

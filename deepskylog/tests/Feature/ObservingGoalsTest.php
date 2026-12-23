<?php

use App\Livewire\ObservingGoals;
use App\Models\Instrument;
use App\Models\Observation;
use App\Models\ObservingGoal;
use App\Models\ObservingList;
use App\Models\User;
use App\Services\ObserverBlog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function goalCatalog(string $catalog, int $count): void
{
    foreach (range(1, $count) as $index) {
        DB::table('objectnames')->insert([
            'objectname' => $catalog . ' ' . $index,
            'catalog' => $catalog,
            'catindex' => (string) $index,
            'altname' => $catalog . ' ' . $index,
            'slug' => strtolower($catalog) . '-' . $index,
            'timestamp' => now(),
        ]);
    }
}

function goalObservation(User $observer, string $object, string $date, array $attributes = []): Observation
{
    return Observation::query()->create(array_merge([
        'observer_username' => $observer->username,
        'observer_user_id' => $observer->id,
        'observed_on' => $date,
        'observed_time' => '22:00:00',
        'language' => 'en',
        'description' => '',
        'target_type' => 'deepsky',
        'target_table' => 'objects',
        'target_key' => $object,
        'target_name' => $object,
        'has_drawing' => false,
    ], $attributes));
}

function goalFor(User $observer, array $attributes = []): ObservingGoal
{
    return ObservingGoal::query()->create(array_merge([
        'user_id' => $observer->id,
        'catalog' => 'TG',
        'source_label' => 'TG',
        'target_count' => 3,
        'mode' => 'observed',
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
    ], $attributes));
}

beforeEach(function () {
    Carbon::setTestNow('2026-10-26 12:00:00');
    $this->observer = User::factory()->create(['name' => 'Goal Setter', 'username' => 'goalsetter', 'slug' => 'goal-setter']);
    goalCatalog('TG', 5);
});

afterEach(fn () => Carbon::setTestNow());

it('counts the different objects seen in the period and the day the target was reached', function () {
    goalObservation($this->observer, 'TG 1', '2025-12-30');
    goalObservation($this->observer, 'TG 2', '2026-02-01');
    goalObservation($this->observer, 'TG 2', '2026-02-03');
    goalObservation($this->observer, 'TG 3', '2026-03-10');
    goalObservation($this->observer, 'NGC 7000', '2026-03-11');
    $notSeen = goalObservation($this->observer, 'TG 4', '2026-04-01');
    DB::table('deepsky_observation_details')->insert(['observation_id' => $notSeen->id, 'visibility' => Observation::VISIBILITY_NOT_SEEN]);

    $goal = goalFor($this->observer);
    expect($goal->progress())->toMatchArray(['count' => 2, 'target' => 3, 'total' => 5, 'status' => 'active', 'reached_on' => null, 'days_left' => 67]);

    goalObservation($this->observer, 'TG 5', '2026-05-20');
    goalObservation($this->observer, 'TG 1', '2026-06-01');
    $goal = $goal->fresh();
    expect($goal->progress()['status'])->toBe('reached')
        ->and($goal->progress()['count'])->toBe(4)
        ->and($goal->progress()['reached_on']->toDateString())->toBe('2026-05-20');
});

it('counts all objects, only drawings or only new objects when asked', function () {
    goalObservation($this->observer, 'TG 1', '2025-12-30');
    goalObservation($this->observer, 'TG 1', '2026-01-10');
    goalObservation($this->observer, 'TG 2', '2026-01-11', ['has_drawing' => true]);

    expect(goalFor($this->observer, ['target_count' => null])->progress())->toMatchArray(['count' => 2, 'target' => 5]);
    expect(goalFor($this->observer, ['target_count' => null, 'mode' => 'drawn'])->progress())->toMatchArray(['count' => 1, 'target' => 5]);
    // TG 1 was seen before the start: 4 objects left, of which TG 2 is seen
    expect(goalFor($this->observer, ['target_count' => null, 'new_only' => true])->progress())->toMatchArray(['count' => 1, 'target' => 4, 'total' => 4]);
    // A target above the number of objects is all of them
    expect(goalFor($this->observer, ['target_count' => 200])->progress()['target'])->toBe(5);
});

it('counts the objects of an observing list and tells when the period is over or still to come', function () {
    $list = ObservingList::query()->create(['owner_user_id' => $this->observer->id, 'name' => 'Autumn favourites', 'public' => true]);
    foreach (['TG 1', 'NGC 7000'] as $order => $name) {
        DB::table('observing_list_items')->insert(['observing_list_id' => $list->id, 'object_name' => $name, 'sort_order' => $order, 'added_by_user_id' => $this->observer->id, 'created_at' => now(), 'updated_at' => now()]);
    }
    goalObservation($this->observer, 'NGC 7000', '2025-08-01');

    $ended = goalFor($this->observer, ['catalog' => null, 'observing_list_id' => $list->id, 'source_label' => 'Autumn favourites', 'target_count' => null, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    expect($ended->progress())->toMatchArray(['count' => 1, 'target' => 2, 'status' => 'ended']);

    $upcoming = goalFor($this->observer, ['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
    expect($upcoming->progress()['status'])->toBe('upcoming');

    $list->delete();
    expect($ended->fresh()->progress())->toMatchArray(['count' => 0, 'target' => 0, 'status' => 'ended']);
});

it('shows the public goals on the observer page and the private ones only to the observer', function () {
    goalFor($this->observer, ['name' => 'Two hundred Herschels']);
    goalFor($this->observer, ['name' => 'Secret Messier run', 'public' => false]);

    $this->get(route('observer.show', ['observer' => 'goal-setter']))
        ->assertOk()
        ->assertSee('Observing goals')
        ->assertSee('Two hundred Herschels')
        ->assertDontSee('Secret Messier run');

    $this->actingAs($this->observer)->get(route('observer.show', ['observer' => 'goal-setter']))
        ->assertOk()
        ->assertSee('Secret Messier run');
});

it('lets the observer add, edit and remove their goals', function () {
    Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('create')
        ->assertSet('startsOn', '2026-01-01')
        ->assertSet('endsOn', '2026-12-31')
        ->set('source', 'catalog:tg')
        ->set('target', '3')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('See 3 objects of TG');

    $goal = ObservingGoal::sole();
    expect($goal->catalog)->toBe('TG')->and($goal->target_count)->toBe(3)->and($goal->public)->toBeTrue();

    Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('edit', $goal->id)
        ->assertSet('target', '3')
        ->set('target', '')
        ->set('endsOn', '2025-01-01')
        ->call('save')
        ->assertHasErrors(['endsOn'])
        ->set('endsOn', '2027-03-31')
        ->set('source', 'catalog:unknown')
        ->call('save')
        ->assertHasErrors(['source'])
        ->set('source', 'catalog:tg')
        ->call('save')
        ->assertHasNoErrors();

    expect($goal->fresh()->target_count)->toBeNull()->and($goal->fresh()->ends_on->toDateString())->toBe('2027-03-31');

    Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('delete', $goal->id);
    expect(ObservingGoal::count())->toBe(0);
});

it('does not let others change the goals of an observer', function () {
    $goal  = goalFor($this->observer);
    $other = User::factory()->create();

    Livewire::actingAs($other)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('delete', $goal->id)
        ->assertForbidden();

    expect(ObservingGoal::count())->toBe(1);
});

it('limits the number of goals', function () {
    foreach (range(1, ObservingGoal::MAX_PER_USER) as $_) {
        goalFor($this->observer);
    }

    Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('create')
        ->call('save')
        ->assertHasErrors(['name']);
});

it('shows the running goals and the reached ones in the blog and its feed', function () {
    goalObservation($this->observer, 'TG 1', '2026-02-01');
    goalObservation($this->observer, 'TG 2', '2026-02-02');
    goalFor($this->observer, ['name' => 'Two Messiers', 'target_count' => 2]);
    goalFor($this->observer, ['name' => 'All the Messiers', 'target_count' => null]);
    goalFor($this->observer, ['name' => 'Hidden goal', 'target_count' => 1, 'public' => false]);

    $entries = (new ObserverBlog($this->observer))->page()['entries'];
    $goal    = $entries->firstWhere('kind', 'goal');
    expect($entries->where('kind', 'goal'))->toHaveCount(1)
        ->and($goal['goal']->name)->toBe('Two Messiers')
        ->and($goal['date']->toDateString())->toBe('2026-02-02');

    $this->get(route('observer.blog', ['observer' => 'goal-setter']))
        ->assertOk()
        ->assertSee('Observing goal reached')
        ->assertSee('Two Messiers')
        ->assertSee('All the Messiers')
        ->assertSee('2 of 5 objects')
        ->assertDontSee('Hidden goal');

    // Older pages leave out the running goals
    $this->get(route('observer.blog', ['observer' => 'goal-setter', 'before' => '2026-01-01']))
        ->assertOk()
        ->assertDontSee('All the Messiers')
        ->assertDontSee('Two Messiers');

    $this->get(route('feed.observer', ['observer' => 'goal-setter']))
        ->assertOk()
        ->assertSee('reached the observing goal', false)
        ->assertDontSee('Hidden goal');
});

it('shows the observer their own goals that have not ended on the home page', function () {
    goalFor($this->observer, ['name' => 'Running Hickson hunt']);
    goalFor($this->observer, ['name' => 'Secret Messier run', 'public' => false]);
    goalFor($this->observer, ['name' => 'Old Caldwell year', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    goalFor($this->observer, ['name' => 'My beginner path', 'beginner_path' => true]);
    $other = User::factory()->create();
    goalFor($other, ['name' => 'Someone else entirely']);

    expect(ObservingGoal::forHomePage($this->observer)->pluck('name')->all())
        ->toEqualCanonicalizing(['Running Hickson hunt', 'Secret Messier run']);

    $this->actingAs($this->observer)->get('/')
        ->assertOk()
        ->assertSee('Running Hickson hunt')
        ->assertSee('Secret Messier run')
        ->assertSee('All my observing goals')
        ->assertDontSee('Old Caldwell year')
        ->assertDontSee('Someone else entirely');

    auth()->logout();
    $this->get('/')->assertOk()->assertDontSee('Running Hickson hunt');
});

function goalInstrument(User $observer, string $name): Instrument
{
    return Instrument::forceCreate(['user_id' => $observer->id, 'name' => $name, 'aperture_mm' => 100, 'make_id' => 1, 'instrument_type_id' => 1, 'mount_type_id' => 1, 'observer' => '']);
}

it('counts only the observations with the instrument of the goal', function () {
    $binoculars = goalInstrument($this->observer, 'Old Binoculars');
    $dobson     = goalInstrument($this->observer, 'Big Dobson');
    goalObservation($this->observer, 'TG 1', '2025-12-30', ['instrument_id' => $dobson->id]);
    goalObservation($this->observer, 'TG 2', '2025-12-30', ['instrument_id' => $binoculars->id]);
    goalObservation($this->observer, 'TG 1', '2026-02-01', ['instrument_id' => $binoculars->id]);
    goalObservation($this->observer, 'TG 2', '2026-02-02', ['instrument_id' => $binoculars->id]);
    goalObservation($this->observer, 'TG 3', '2026-02-03', ['instrument_id' => $dobson->id]);
    goalObservation($this->observer, 'TG 4', '2026-02-04');

    expect(goalFor($this->observer, ['target_count' => null])->progress())->toMatchArray(['count' => 4, 'target' => 5]);
    $goal = goalFor($this->observer, ['target_count' => null, 'instrument_id' => $binoculars->id]);
    expect($goal->progress())->toMatchArray(['count' => 2, 'target' => 5]);
    // TG 1 was seen before with the Dobson only, so it is new for the binoculars
    expect(goalFor($this->observer, ['target_count' => null, 'instrument_id' => $binoculars->id, 'new_only' => true])->progress())
        ->toMatchArray(['count' => 1, 'target' => 4]);

    $this->get(route('observer.show', ['observer' => 'goal-setter']))
        ->assertOk()
        ->assertSee('With Old Binoculars')
        ->assertSee('instrument=' . $binoculars->id, false);

    // The goal of a deleted instrument does not become one for any instrument
    Instrument::withoutEvents(fn () => $binoculars->delete());
    expect($goal->fresh()->instrumentName())->toBeNull()->and($goal->fresh()->instrument_id)->toBe($binoculars->id);
    Livewire::test(ObservingGoals::class, ['observer' => $this->observer])->assertSee('The instrument was deleted');
});

it('lets the observer choose one of their own instruments for a goal', function () {
    $mine    = goalInstrument($this->observer, 'Old Binoculars');
    $foreign = goalInstrument(User::factory()->create(), 'Foreign Scope');

    $page = Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('create')
        ->assertViewHas('instruments', fn ($options) => array_column($options, 'name') === ['Old Binoculars'])
        ->set('source', 'catalog:tg')
        ->set('instrumentId', $foreign->id)
        ->call('save')
        ->assertHasErrors(['instrumentId'])
        ->set('instrumentId', $mine->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('With Old Binoculars');

    $goal = ObservingGoal::sole();
    expect($goal->instrument_id)->toBe($mine->id);

    $page->call('edit', $goal->id)
        ->assertSet('instrumentId', $mine->id)
        ->set('instrumentId', '')
        ->call('save')
        ->assertHasNoErrors();
    expect($goal->fresh()->instrument_id)->toBeNull();

    // The beginner path counts the observations with every instrument
    $goal->update(['beginner_path' => true]);
    $page->call('edit', $goal->id)
        ->assertViewHas('editsBeginnerPath', true)
        ->set('instrumentId', $mine->id)
        ->call('save')
        ->assertHasNoErrors();
    expect($goal->fresh()->instrument_id)->toBeNull();
});

function goalSolarSystem(): void
{
    $now = ['created_at' => now(), 'updated_at' => now()];
    foreach (['Sun', 'Mercury', 'Venus', 'Earth', 'Mars'] as $name) {
        DB::table('planets')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name] + $now);
    }
    foreach (['Copernicus' => 'crater', 'Tycho' => 'crater', 'Mare Imbrium' => 'mare'] as $name => $type) {
        DB::table('lunar_features')->updateOrInsert(['name' => $name], ['slug' => Illuminate\Support\Str::slug($name), 'feature_type' => $type] + $now);
    }
}

function goalSolarObservation(User $observer, string $table, string $name, string $date, array $attributes = []): Observation
{
    return goalObservation($observer, $name, $date, $attributes + [
        'target_type' => ['planets' => 'planet', 'cometobjects' => 'comet'][$table] ?? 'lunar',
        'target_table' => $table,
        'target_key' => strtolower($name),
    ]);
}

it('counts the planets, lunar features and comets of a solar system goal', function () {
    goalSolarSystem();
    goalSolarObservation($this->observer, 'planets', 'Mars', '2026-02-01');
    goalSolarObservation($this->observer, 'planets', 'Mars', '2026-02-05');
    goalSolarObservation($this->observer, 'planets', 'Sun', '2026-02-02');
    goalSolarObservation($this->observer, 'lunar_features', 'copernicus', '2026-02-03', ['has_drawing' => true]);
    goalSolarObservation($this->observer, 'lunar_features', 'Mare Imbrium', '2026-02-04');
    goalObservation($this->observer, 'TG 1', '2026-02-05', ['has_drawing' => true]);
    DB::table('cometobjects')->insert(['name' => '2P/Encke', 'slug' => '2p-encke', 'timestamp' => now()]);
    goalSolarObservation($this->observer, 'cometobjects', '2P/Encke', '2026-02-06');

    $goal = fn (string $kind, array $attributes = []) => goalFor($this->observer, $attributes + ['catalog' => null, 'solar_system' => $kind, 'source_label' => 'x', 'target_count' => 2]);

    $planets = $goal('planets', ['target_count' => null]);
    $total   = DB::table('planets')->whereNotIn('slug', ['sun', 'earth'])->count();
    expect($planets->progress())->toMatchArray(['count' => 1, 'target' => $total, 'total' => $total])
        ->and($planets->title())->toBe('See all planets');

    $drawn = $goal('lunar_features', ['mode' => 'drawn', 'target_count' => 1]);
    expect($drawn->progress())->toMatchArray(['count' => 1, 'status' => 'reached'])
        ->and($drawn->title())->toBe('Draw 1 lunar feature');
    expect($goal('lunar_features')->progress()['count'])->toBe(2)
        ->and($goal('lunar_craters')->progress()['count'])->toBe(1)
        ->and($goal('lunar_seas')->progress()['count'])->toBe(1);
    // More comets can come: the target is not lowered to the comets there are
    expect($goal('comets', ['target_count' => 5000])->progress())->toMatchArray(['count' => 1, 'target' => 5000]);
    // The Sun and the planets, not the lunar features
    expect($goal('solar_system', ['target_count' => 10])->progress())->toMatchArray(['count' => 3, 'target' => 10]);

    app()->setLocale('nl');
    expect($planets->title())->toBe('Alle planeten zien');
});

it('counts the solar system objects of an observing list, but not for a catalog', function () {
    goalSolarSystem();
    $list = ObservingList::createWithObjects($this->observer, 'Mixed', ['TG 1', 'Mars', 'Copernicus']);
    goalObservation($this->observer, 'TG 1', '2026-02-01');
    goalSolarObservation($this->observer, 'planets', 'Mars', '2026-02-01');

    expect(goalFor($this->observer, ['catalog' => null, 'observing_list_id' => $list->id, 'target_count' => null])->progress())->toMatchArray(['count' => 2, 'target' => 3])
        ->and(goalFor($this->observer, ['target_count' => null])->progress()['count'])->toBe(1);
});

it('lets the observer add and edit a solar system goal', function () {
    goalSolarSystem();
    $page = Livewire::actingAs($this->observer)
        ->test(ObservingGoals::class, ['observer' => $this->observer])
        ->call('create')
        ->assertViewHas('sources', fn ($sources) => $sources[0]['key'] === 'solar:planets')
        ->set('source', 'solar:nonsense')
        ->call('save')
        ->assertHasErrors(['source'])
        ->set('source', 'solar:lunar_features')
        ->set('mode', 'drawn')
        ->call('save')
        ->assertHasErrors(['target'])
        ->set('target', '2')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Draw 2 lunar features')
        ->assertDontSee('The observing list was deleted');

    $goal = ObservingGoal::sole();
    expect($goal->solar_system)->toBe('lunar_features')->and($goal->catalog)->toBeNull();

    $page->call('edit', $goal->id)
        ->assertSet('source', 'solar:lunar_features')
        ->set('source', 'catalog:tg')
        ->call('save')
        ->assertHasNoErrors();
    expect($goal->fresh()->solar_system)->toBeNull()->and($goal->fresh()->catalog)->toBe('TG');
});

<?php

use App\Livewire\AdvancedObservationSearch;
use App\Livewire\ObservationSearchTable;
use App\Models\NewsItem;
use App\Models\Observation;
use App\Models\User;
use App\Services\Import\CsvObservationImporter;
use App\Services\News\PlanetTransits;
use App\Services\Observations\ObservedEvents;
use Carbon\Carbon;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// The eclipse, transit or occultation an observation of the Sun, the Moon, a
// planet or a planet's moon is of: the form, the search, the CSV files and
// the pages /eclipses-and-transits.

beforeEach(function () {
    foreach (['Sun', 'Mercury', 'Venus', 'Mars', 'Jupiter', 'Saturn'] as $name) {
        DB::table('planets')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name]);
    }
    foreach (['Moon', 'Io'] as $name) {
        DB::table('moons')->updateOrInsert(['slug' => strtolower($name)], ['name' => $name]);
    }
});

afterEach(fn () => Carbon::setTestNow());

function eventObserver(float $latitude = 50.85, float $longitude = 4.35): User
{
    $team = test()->getTeamFromString('Observers');
    $user = User::factory()->create();
    $user->teams()->attach($team);
    $user->switchTeam($team);
    $location   = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'name' => 'Leuven', 'latitude' => $latitude, 'longitude' => $longitude, 'timezone' => 'Europe/Brussels', 'active' => true]);
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);
    $user->forceFill(['stdlocation' => $location->id, 'stdtelescope' => $instrument->id])->save();

    return $user->fresh();
}

function eventPost(User $user, string $table, string $slug, array $extra): array
{
    return array_merge([
        'target_table'  => $table, 'target_slug' => $slug, 'observed_on' => '2026-08-12', 'observed_time' => '20:00',
        'instrument_id' => $user->stdtelescope, 'location_id' => $user->stdlocation, 'description' => '<p>A thin crescent.</p>',
    ], $extra);
}

function eventObservation(User $user, string $table, string $slug, ?string $event, string $date, array $extra = []): Observation
{
    return Observation::create(array_merge([
        'observer_username' => $user->username, 'observer_user_id' => $user->id, 'observed_on' => $date, 'language' => 'en',
        'target_type'       => $table === 'moons' ? 'lunar' : 'planet', 'target_table' => $table, 'target_key' => $slug, 'target_name' => ucfirst($slug),
        'has_drawing'       => false, 'description' => 'What I saw.', 'observed_event' => $event,
    ], $extra));
}

it('computes the transits of Mercury and Venus at the moments NASA gives', function (string $day, string $kind, array $contacts) {
    $noon     = Carbon::parse($day . ' 12:00', 'UTC')->getTimestamp();
    $transits = PlanetTransits::between($noon - 86400, $noon + 86400);

    expect($transits)->toHaveCount(1)->and($transits[0]['kind'])->toBe($kind);
    foreach ($contacts as $contact => $moment) {
        expect($transits[0]['data']['contacts'][$contact])->toEqualWithDelta(Carbon::parse($moment, 'UTC')->getTimestamp(), 60);
    }
})->with([
    ['2019-11-11', 'mercury_transit', ['t1' => '2019-11-11 12:35:27', 'max' => '2019-11-11 15:19:48', 't4' => '2019-11-11 18:04:14']],
    ['2012-06-06', 'venus_transit', ['t1' => '2012-06-05 22:09:38', 'max' => '2012-06-06 01:29:36', 't4' => '2012-06-06 04:49:35']],
]);

it('finds no transit at a conjunction that misses the Sun', function () {
    expect(PlanetTransits::between(gmmktime(0, 0, 0, 10, 1, 2025), gmmktime(0, 0, 0, 1, 1, 2026)))->toBe([]);
});

it('stores the event of an observation and only one the object can have', function () {
    $user = eventObserver();

    $this->actingAs($user)->post(route('observation.store'), eventPost($user, 'planets', 'sun', ['observed_event' => 'solar_eclipse']))->assertSessionHasNoErrors();
    $observation = Observation::sole();
    expect($observation->observed_event)->toBe('solar_eclipse');

    $this->post(route('observation.store'), eventPost($user, 'planets', 'sun', ['observed_event' => 'nonsense']))->assertSessionHasErrors('observed_event');

    // Editing takes it over in the form and can clear it
    $this->get($observation->detailUrl($user->slug) . '/1/edit')->assertSessionHasInput('observed_event', 'solar_eclipse');
    $this->post(route('observation.store'), eventPost($user, 'planets', 'sun', ['edit_unified_id' => $observation->id, 'observed_event' => '']))->assertSessionHasNoErrors();
    expect($observation->fresh()->observed_event)->toBeNull();

    // The Sun has no shadow transits
    $this->post(route('observation.store'), eventPost($user, 'planets', 'sun', ['edit_unified_id' => $observation->id, 'observed_event' => 'shadow_transit']));
    expect($observation->fresh()->observed_event)->toBeNull();
});

it('offers the events of the object on the form, filled in from a link', function () {
    $this->actingAs(eventObserver());

    $this->get(route('observation.create', ['slug' => 'sun', 'event' => 'solar_eclipse', 'observed_on' => '2026-08-12']))
        ->assertOk()->assertSee('name="observed_event"', false)
        ->assertSee('<option value="solar_eclipse" selected', false)
        ->assertDontSee('value="lunar_eclipse"', false);
    $this->get(route('observation.create', ['slug' => 'moon']))->assertOk()->assertSee('value="lunar_eclipse"', false)->assertDontSee('value="solar_eclipse"', false);
    $this->get(route('observation.create', ['slug' => 'jupiter']))->assertOk()->assertSee('value="shadow_transit"', false);
    $this->get(route('observation.create', ['slug' => 'io']))->assertOk()->assertSee('value="moon_eclipse"', false);
});

it('suggests what was going on at the date, time and location', function () {
    $user    = eventObserver();
    $suggest = fn (string $table, string $key, string $date, ?string $time) => collect($this->actingAs($user)
        ->getJson(route('observation.events', array_filter(['table' => $table, 'key' => $key, 'date' => $date, 'time' => $time, 'location' => $user->stdlocation])))
        ->assertOk()->json());

    // The partial phase of 12 August 2026 in Belgium, in local time
    expect($suggest('planets', 'sun', '2026-08-12', '20:10')->pluck('certain', 'type')->all())->toBe(['solar_eclipse' => true])
        ->and($suggest('planets', 'sun', '2026-08-12', null)->pluck('type')->all())->toBe(['solar_eclipse'])
        ->and($suggest('planets', 'sun', '2026-08-12', '12:00'))->toBeEmpty()
        ->and($suggest('planets', 'sun', '2026-08-14', null))->toBeEmpty()
        ->and($suggest('planets', 'sun', '2019-11-11', '15:00')->pluck('type')->all())->toBe(['mercury_transit'])
        ->and($suggest('moons', 'moon', '2025-09-07', '20:30')->pluck('type')->all())->toBe(['lunar_eclipse'])
        // The annular eclipse of 6 February 2027 does not reach Belgium
        ->and($suggest('planets', 'sun', '2027-02-06', null))->toBeEmpty()
        ->and($suggest('planets', 'mars', '2026-08-12', '20:10'))->toBeEmpty();

    // The shadows of Io and Europa together on Jupiter (news item of 18 December 2026): never chosen for the observer
    $shadows = \App\Services\Planets\PlanetMoonEvents::newsEvents(gmmktime(12, 0, 0, 12, 18, 2026), gmmktime(12, 0, 0, 12, 19, 2026));
    $local   = Carbon::createFromTimestamp($shadows[0]['at'] + 900, 'Europe/Brussels');
    $events  = $suggest('planets', 'jupiter', $local->toDateString(), $local->format('H:i'));
    expect($events->where('type', 'shadow_transit'))->toHaveCount(2)
        ->and($events->pluck('certain')->unique()->all())->toBe([false])
        ->and($suggest('moons', 'io', $local->toDateString(), $local->format('H:i'))->where('type', 'shadow_transit'))->toHaveCount(1);
});

it('asks for a login before it suggests events', function () {
    $this->getJson(route('observation.events', ['table' => 'planets', 'key' => 'sun', 'date' => '2026-08-12']))->assertUnauthorized();
});

it('finds the observations of an event in the search', function () {
    $user    = eventObserver();
    $eclipse = eventObservation($user, 'planets', 'sun', 'solar_eclipse', '2026-08-12');
    $shadow  = eventObservation($user, 'planets', 'jupiter', 'shadow_transit', '2026-12-18');
    eventObservation($user, 'planets', 'sun', null, '2026-08-13');

    $ids = fn (array $filters) => Livewire::test(ObservationSearchTable::class, ['filters' => $filters])->instance()->datasource()->pluck('observations.id')->sort()->values()->all();
    expect($ids(['observed_events' => ['solar_eclipse']]))->toBe([$eclipse->id])
        ->and($ids(['observed_events' => ['solar_eclipse', 'shadow_transit']]))->toBe([$eclipse->id, $shadow->id])
        ->and($ids(['observed_events' => ['nonsense']]))->toHaveCount(3);

    Livewire::test(AdvancedObservationSearch::class, ['filters' => ['observed_events' => ['solar_eclipse', 'nonsense']]])
        ->assertSet('activeFilters', ['observedEvent'])
        ->assertSet('observedEvents', ['solar_eclipse'])
        ->call('removeFilter', 'observedEvent')
        ->assertSet('observedEvents', []);
    $this->get(route('search.observations.advanced.results', ['observed_events' => ['solar_eclipse']]))->assertOk();
});

it('reads the event from the 18th column of a CSV file', function () {
    $user       = eventObserver();
    $instrument = DB::table('instruments')->where('id', $user->stdtelescope)->value('name');
    $row        = fn (string $object, string $date, string $event) => "{$object};;{$date};12:00;;{$instrument};;;;;;;;en;Seen;;;{$event}";
    (new CsvObservationImporter($user))->import(implode("\n", [
        $row('Sun', '12-08-2026', 'solar_eclipse'), $row('Sun', '13-08-2026', 'moon_transit'), $row('Sun', '14-08-2026', ''),
    ]));

    expect(Observation::orderBy('observed_on')->pluck('observed_event')->all())->toBe(['solar_eclipse', null, null]);
});

it("shows everybody's observations and drawings on the page of an eclipse", function () {
    Carbon::setTestNow('2026-08-20 12:00:00');
    $user  = eventObserver();
    $other = eventObserver();
    $mine  = eventObservation($user, 'planets', 'sun', 'solar_eclipse', '2026-08-12', ['description' => 'The Sun became a sickle.']);
    eventObservation($other, 'planets', 'sun', 'solar_eclipse', '2026-08-12', ['description' => 'Clouds at the maximum.', 'has_drawing' => true, 'drawing_filename' => 'observations/eclipse.jpg']);
    eventObservation($other, 'planets', 'sun', null, '2026-08-12', ['description' => 'Only sunspots.']);

    $url = route('eclipses-and-transits.show', 'solar-eclipse-2026-08-12');
    expect(ObservedEvents::urlFor('solar_eclipse', $mine->observed_on))->toBe($url);

    $this->get($url)->assertOk()
        ->assertSee('Total solar eclipse on 12 August 2026')
        ->assertSee('The Sun became a sickle.')->assertSee('Clouds at the maximum.')->assertDontSee('Only sunspots.')
        ->assertSee('observations/eclipse.jpg', false)
        ->assertDontSee('Add your observation');
    $this->actingAs($user)->get($url)->assertOk()->assertSee('Add your observation')->assertSee('event=solar_eclipse', false);
    $this->get(route('eclipses-and-transits.index'))->assertOk()->assertSee($url, false)->assertSee('Coming eclipses');
    $this->get($mine->detailUrl($user->slug))->assertOk()->assertSee($url, false);
});

it('has a page for a transit and none for a day without an eclipse', function () {
    $this->actingAs(eventObserver())->get(route('eclipses-and-transits.show', 'mercury-transit-2019-11-11'))->assertOk()
        ->assertSee('Transit of Mercury on 11 November 2019')->assertSee('15:19')->assertSee('Altitude of the Sun');
    $this->get(route('eclipses-and-transits.show', 'lunar-eclipse-2025-09-07'))->assertOk()->assertSee('Total lunar eclipse');

    // A day off, no eclipse, an impossible date, another kind
    foreach (['solar-eclipse-2026-08-13', 'solar-eclipse-2026-09-20', 'solar-eclipse-2026-02-31', 'moon-transit-2026-08-12', 'solar-eclipse-9999-01-01'] as $slug) {
        $this->get(route('eclipses-and-transits.show', $slug))->assertNotFound();
    }
});

it('lists the past eclipses and transits of a chosen year', function () {
    Carbon::setTestNow('2026-12-28 12:00:00');
    $this->get(route('eclipses-and-transits.index', ['year' => 2019]))->assertOk()
        ->assertSee('mercury-transit-2019-11-11', false)->assertSee('solar-eclipse-2019-07-02', false)->assertSee('lunar-eclipse-2019-01-21', false);
    // Without a year, or with an impossible one, the latest
    foreach ([[], ['year' => 3000], ['year' => 'x'], ['year' => 1200]] as $query) {
        $this->get(route('eclipses-and-transits.index', $query))->assertOk()
            ->assertSee('solar-eclipse-2026-08-12', false)->assertDontSee('solar-eclipse-2019-07-02', false);
    }

    // An eclipse still to come is not past, and a year without one yet gives the year before
    Carbon::setTestNow('2026-08-01 12:00:00');
    expect(array_map(ObservedEvents::slug(...), ObservedEvents::pastInYear(2026)))->toBe(['lunar-eclipse-2026-03-03', 'solar-eclipse-2026-02-17']);
    expect(ObservedEvents::pastInYear(2027))->toBe([]);
});

it('links the news item of an eclipse to the form only once it has begun', function () {
    $event = ObservedEvents::occurrence('solar_eclipse', '2026-08-12');
    $item  = NewsItem::create(['kind' => 'solar_eclipse', 'event_key' => 'solar_eclipse:2026-08-12', 'event_at' => Carbon::createFromTimestamp($event['at'], 'UTC'),
        'data'                       => $event['data'], 'published_at' => '2026-08-05 00:00:00', 'hidden' => false]);
    $this->actingAs(eventObserver());

    Carbon::setTestNow('2026-08-10 12:00:00');
    $this->get(route('news.show', $item))->assertOk()->assertSee('solar-eclipse-2026-08-12', false)->assertDontSee('Add your observation');
    Carbon::setTestNow('2026-08-12 19:00:00');
    $this->get(route('news.show', $item))->assertOk()->assertSee('Add your observation');
});

it('links the past events of the moons of Jupiter to the form', function () {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $this->actingAs(eventObserver())->get(route('planet-moons.show', ['night' => '2026-12-18']))->assertOk()
        ->assertSee('event=shadow_transit', false)->assertSee('Add your observation');
    Carbon::setTestNow('2026-12-17 12:00:00');
    $this->get(route('planet-moons.show', ['night' => '2026-12-18']))->assertOk()->assertDontSee('Add your observation');
});

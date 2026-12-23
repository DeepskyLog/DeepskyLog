<?php

use App\Charts\CountriesChart;
use App\Models\Observation;
use App\Models\User;
use App\Support\ObserverPageCache;
use Illuminate\Support\Facades\DB;

function pageCacheObservation(User $user, string $object = 'M 13'): Observation
{
    return Observation::create([
        'observer_username' => $user->username, 'observer_user_id' => $user->id, 'observed_on' => '2026-06-10',
        'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => $object, 'target_name' => $object,
    ]);
}

it('counts the parts of the observer page once until an observation changes', function () {
    $user = User::factory()->create();
    $runs = 0;
    $count = function () use ($user, &$runs) {
        return ObserverPageCache::remember($user, ObserverPageCache::CATALOGS, function () use (&$runs) {
            return ['runs' => ++$runs];
        });
    };

    $count();
    expect($count())->toBe(['runs' => 1]);

    $observation = pageCacheObservation($user);
    expect($count())->toBe(['runs' => 2]);

    $observation->delete();
    expect($count())->toBe(['runs' => 3]);
});

it('shows a new observation at once in the ranks', function () {
    [$first, $second] = User::factory()->count(2)->create();
    pageCacheObservation($first);
    expect($first->getRank())->toBe(1)
        ->and($second->getRank())->toBe(0)
        ->and(User::rankedObserverCount())->toBe(1);

    pageCacheObservation($second);
    pageCacheObservation($second, 'M 31');
    expect($first->getRank())->toBe(2)
        ->and($second->getRank())->toBe(1)
        ->and(User::rankedObserverCount())->toBe(2);
});

it('does not repeat the heavy queries on the second view of an observer page', function () {
    $user = User::factory()->create();
    pageCacheObservation($user);
    $heavy = function () use ($user) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('observer.show', ['observer' => $user->slug]))->assertOk();

        return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'group by "objects"."type"')
            || str_contains($sql, 'group by "locations"."country"')
            || str_contains($sql, 'group by "objectnames"."catalog"')
            || str_contains($sql, 'group by "users"."id"'))->count();
    };

    expect($heavy())->toBeGreaterThan(3)
        ->and($heavy())->toBe(0)
        ->and(CountriesChart::counts($user))->toBe([]);
});

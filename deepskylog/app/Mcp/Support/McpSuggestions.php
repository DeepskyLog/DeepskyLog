<?php

namespace App\Mcp\Support;

use App\Models\Location;
use App\Models\User;
use App\Services\EquipmentGain;
use App\Services\NextForYou;
use App\Services\RevisitObjects;
use App\Services\SeasonalVisibility;
use App\Services\TripPlanner;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What the tools on a calculation of the queue share (GetNextForYou,
 * GetObjectsToRevisit, GetEquipmentGain, GetEyepieceGaps, and PlanTrip and
 * CreateTripLists through McpTrip): the result of NextForYou,
 * RevisitObjects, EquipmentGain or TripPlanner, which their pages poll for. A tool queues
 * a missing one, waits for it a moment, and else answers that it is still
 * calculating, so the assistant calls the tool again.
 */
class McpSuggestions
{
    /** The most seconds a call waits for the queue worker (a run takes about 3 s, the worker looks every 3 s). */
    public const WAIT_SECONDS = 8.0;

    /** The calculations an observer may start in an hour: an assistant can try one telescope after another. */
    public const MAX_PER_HOUR = 30;

    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    /**
     * The result, or the answer that says why there is none (yet).
     *
     * @return array<string, mixed>|Response|ResponseFactory
     */
    public static function result(NextForYou|RevisitObjects|EquipmentGain|TripPlanner $calculation, User $user, float $wait = self::WAIT_SECONDS): array|Response|ResponseFactory
    {
        $unavailable = $calculation->unavailable();
        if ($unavailable !== null) {
            return Response::error($unavailable);
        }
        $result = $calculation->result();
        if ($result !== null) {
            return $result;
        }

        if (! $calculation->pending()) {
            if ($calculation->failed()) {
                return Response::error('The calculation failed several times. Try again in an hour.');
            }
            $key = 'mcp-calculations:' . $user->id;
            if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
                return Response::error('Too many calculations: at most ' . self::MAX_PER_HOUR . ' new ones an hour. Try again in ' . (int) ceil(RateLimiter::availableIn($key) / 60) . ' minutes.');
            }
            RateLimiter::hit($key, 3600);
            $calculation->queue();
        }

        $until = microtime(true) + $wait;
        while (($result = $calculation->result()) === null && $calculation->pending() && microtime(true) < $until) {
            usleep(400_000);
        }
        // finished between the two checks
        $result ??= $calculation->result();

        return $result ?? Response::structured([
            'status' => 'calculating',
            'note'   => 'DeepskyLog is still calculating this. Call the tool again with the same arguments in about 10 seconds; after a few tries, tell the observer to come back later.',
        ]);
    }

    /**
     * The objects well placed in a month (1-12) at the location, as
     * find-objects has them; all of them without a month.
     *
     * @param  list<array<string, mixed>>  $objects  with a name
     * @return list<array<string, mixed>>
     */
    public static function wellPlaced(array $objects, ?int $month, Location $location): array
    {
        if ($month === null) {
            return $objects;
        }
        $timezone  = EphemerisDate::timezone($location);
        $today     = Carbon::now($timezone);
        $seasons   = SeasonalVisibility::for($location, $today->year, $today->month, $timezone);
        $positions = collect(array_chunk(array_column($objects, 'name'), 1000))
            ->flatMap(fn (array $names) => DB::table('objects')->whereIn('name', $names)->get(['name', 'ra', 'decl']))
            ->keyBy('name');

        return array_values(array_filter($objects, function (array $object) use ($positions, $seasons, $month) {
            $row = $positions[$object['name']] ?? null;

            return $row !== null && is_numeric($row->ra) && is_numeric($row->decl)
                                 && $seasons->isWellPlaced((float) $row->ra * 15.0, (float) $row->decl, $month);
        }));
    }

    /**
     * An object as the tools give it.
     *
     * @param  array<string, mixed>  $object
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public static function row(array $object, array $more = []): array
    {
        return array_filter([
            'name'             => $object['name'],
            'url'              => McpData::objectUrl($object['slug']),
            'type'             => $object['type'],
            'constellation'    => $object['constellation'],
            'magnitude'        => $object['magnitude'],
            'contrast_reserve' => $object['contrast_reserve'] ?? null,
            'category'         => $object['category']         ?? null,
            'magnification'    => $object['magnification']    ?? null,
            ...$more,
        ], fn ($value) => $value !== null);
    }
}

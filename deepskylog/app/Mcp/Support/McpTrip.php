<?php

namespace App\Mcp\Support;

use App\Livewire\NightListWizard;
use App\Models\User;
use App\Services\TripPlanner;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * What PlanTrip and CreateTripLists share: the trip of the arguments, its
 * result of TripPlanner (calculated on the queue, McpSuggestions) and the
 * objects of it the observer wants.
 */
class McpTrip
{
    /** The reasons an object is new on the trip, and those of TripPlanner. */
    public const REASONS = ['too_low_at_home' => TripPlanner::LOW, 'too_faint_at_home' => TripPlanner::FAINTER];

    /**
     * @param  array{objects: list<array<string, mixed>>}  $result  of TripPlanner, only the kinds asked for
     */
    private function __construct(
        public readonly TripPlanner $planner,
        public readonly array $result,
        public readonly ?string $reason,
        public readonly ?string $night,
        public readonly int $minutes,
        /** Whether the observer gave the sky, else it is TripPlanner::suggestSqm(). */
        public readonly bool $ownSky,
    ) {
    }

    /**
     * The trip of the arguments, or the answer that says what is wrong with
     * them or that it is still calculated.
     *
     * @param  array<string, mixed>  $rules  those of the tool's own arguments
     * @return array{0: self|Response|ResponseFactory, 1: array<string, mixed>}  with the validated arguments
     */
    public static function from(Request $request, array $rules = []): array
    {
        $validated = $request->validate($rules + [
            'latitude'           => ['required', 'numeric', 'between:-90,90'],
            'longitude'          => ['required', 'numeric', 'between:-180,180'],
            'place'              => ['required', 'string', 'max:100'],
            'from'               => ['required', 'date_format:Y-m-d'],
            'until'              => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sqm'                => ['nullable', 'numeric', 'between:16,22.5'],
            'timezone'           => ['nullable', 'timezone:all_with_bc'],
            'instrument_id'      => ['nullable', 'integer'],
            'home_location_id'   => ['nullable', 'integer'],
            'reason'             => ['nullable', 'string', 'in:' . implode(',', array_keys(self::REASONS))],
            'types'              => ['nullable', 'array'],
            'types.*'            => ['string', 'in:' . implode(',', array_keys(self::types()))],
            'night'              => ['nullable', 'date_format:Y-m-d'],
            'minutes_per_object' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        return [self::make($request->user(), $validated), $validated];
    }

    private static function make(User $user, array $validated): self|Response|ResponseFactory
    {
        $until = $validated['until'] ?? $validated['from'];
        if (Carbon::parse($validated['from'])->diffInDays(Carbon::parse($until)) >= TripPlanner::MAX_NIGHTS) {
            return Response::error('A trip has at most ' . TripPlanner::MAX_NIGHTS . ' nights. Split a longer one.');
        }
        $latitude  = (float) $validated['latitude'];
        $longitude = (float) $validated['longitude'];
        $planner   = TripPlanner::for($user, [
            'latitude'  => $latitude,
            'longitude' => $longitude,
            'sqm'       => $validated['sqm']      ?? TripPlanner::suggestSqm($latitude, $longitude),
            'timezone'  => $validated['timezone'] ?? '',
            'from'      => $validated['from'],
            'until'     => $until,
            'name'      => trim(strip_tags($validated['place'])),
        ], $validated['instrument_id'] ?? null, $validated['home_location_id'] ?? null);

        // the page falls back on the standard ones; an id asked for must be the one used
        if (! empty($validated['instrument_id']) && (int) $planner->instrument?->id !== (int) $validated['instrument_id']) {
            return Response::error('No active instrument of the observer with that id. get-my-profile lists the instruments.');
        }
        if (! empty($validated['home_location_id']) && (int) $planner->home?->id !== (int) $validated['home_location_id']) {
            return Response::error('No active location of the observer with that id. get-my-profile lists the locations.');
        }
        $night = $validated['night'] ?? null;
        if ($night !== null && ! in_array($night, $planner->nights(), true)) {
            return Response::error('That night is not one of the trip\'s.');
        }

        $result = McpSuggestions::result($planner, $user);
        if (! is_array($result)) {
            return $result;
        }
        if (! empty($validated['types'])) {
            $codes = array_merge(...array_map(fn (string $type) => self::types()[$type], array_values($validated['types'])));
            $names = collect(array_chunk(array_column($result['objects'], 'name'), 1000))
                ->flatMap(fn (array $chunk) => DB::table('objects')->whereIn('name', $chunk)->whereIn('type', $codes)->pluck('name'))
                ->flip()->all();
            $result['objects'] = array_values(array_filter($result['objects'], fn (array $object) => isset($names[$object['name']])));
        }
        if ($night !== null) {
            $result['objects'] = array_values(array_filter($result['objects'], fn (array $object) => in_array($night, $object['nights'], true)));
        }

        return new self(
            $planner,
            $result,
            self::REASONS[$validated['reason'] ?? ''] ?? null,
            $night,
            (int) ($validated['minutes_per_object'] ?? TripPlanner::MINUTES_PER_OBJECT),
            isset($validated['sqm']),
        );
    }

    /** The trip planner page with the same trip. */
    public function url(): string
    {
        $trip = $this->planner->trip;

        return route('observing-list.trip', array_filter([
            'lat'        => $trip['latitude'],
            'lon'        => $trip['longitude'],
            'place'      => $trip['name'],
            'sqm'        => $trip['sqm'],
            'tz'         => $trip['timezone'],
            'from'       => $trip['from'],
            'until'      => $trip['until'],
            'instrument' => $this->planner->instrument->id,
            'home'       => $this->planner->home->id,
            'reason'     => $this->reason,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    /**
     * The kinds of objects of the trip planner: those of find-objects with
     * a contrast reserve.
     *
     * @return array<string, list<string>>
     */
    private static function types(): array
    {
        return array_diff_key(array_filter(NightListWizard::TYPE_GROUPS), ['double_stars' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'latitude'           => $schema->number()->description('Latitude of the place in degrees, north positive.')->required(),
            'longitude'          => $schema->number()->description('Longitude of the place in degrees, east positive.')->required(),
            'place'              => $schema->string()->description('The name of the place.')->required(),
            'from'               => $schema->string()->format('date')->description('The evening of the first night (Y-m-d).')->required(),
            'until'              => $schema->string()->format('date')->description('The evening of the last night (Y-m-d), at most ' . TripPlanner::MAX_NIGHTS . ' nights in all (default: only the first night).'),
            'sqm'                => $schema->number()->description('The sky brightness there in mag/arcsec², when the observer knows it. Default: what observers measured near it, else ' . TripPlanner::DEFAULT_SQM . '.'),
            'timezone'           => $schema->string()->description('The time zone of the place ("Africa/Windhoek"), for the times.'),
            'instrument_id'      => $schema->integer()->description('The instrument that comes along: one of the observer\'s active ones (default the standard telescope; get-my-profile).'),
            'home_location_id'   => $schema->integer()->description('The location to compare with: one of the observer\'s active ones (default the standard location).'),
            'reason'             => $schema->string()->enum(array_keys(self::REASONS))->description('too_low_at_home: never high enough at home; too_faint_at_home: none of the observer\'s instruments shows it there. Leave out for both.'),
            'types'              => $schema->array()->items($schema->string()->enum(array_keys(self::types())))->description('Only these kinds of objects (default: all).'),
            'night'              => $schema->string()->format('date')->description('Only for this night of the trip (its evening, Y-m-d).'),
            'minutes_per_object' => $schema->integer()->min(1)->max(120)->description('For the times (default ' . TripPlanner::MINUTES_PER_OBJECT . ').'),
        ];
    }
}

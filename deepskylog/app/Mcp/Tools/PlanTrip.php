<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpSuggestions;
use App\Mcp\Support\McpTrip;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The trip planner, "What could I see from La Palma or Namibia that I can\'t see at home?": for any place on Earth (also one that is not a location of the observer), the nights of the trip and one of the observer\'s instruments, the deep-sky objects they have not seen that are well placed and visible there, but too low or too faint at home; the most observed first. It also gives the dark hours and Moon of each night, and with times a time for each object, spread over the nights. Tell the observer which coordinates and sky brightness you used. Without create-trip-lists the plan can be saved on the page of url. For their own locations use get-tonights-best or find-objects. The first call may answer that it is still calculating: call it again.')]
#[IsReadOnly]
class PlanTrip extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        [$trip, $validated] = McpTrip::from($request, [
            'times' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . McpSuggestions::MAX_LIMIT],
        ]);
        if (! $trip instanceof McpTrip) {
            return $trip;
        }
        $planner = $trip->planner;
        $all     = $planner->objects($trip->result, $trip->reason, max(1, count($trip->result['objects'])))['objects'];
        $nights  = count($planner->nights());
        $reasons = array_flip(McpTrip::REASONS);
        $plan    = ! empty($validated['times']) ? $planner->plan($trip->result, $trip->reason, $trip->night, $trip->minutes) : null;
        $time    = fn (int $timestamp) => Carbon::createFromTimestamp($timestamp, $planner->trip['timezone'])->format('H:i');

        return Response::structured(array_filter([
            'url'               => $trip->url(),
            'place'             => $planner->placeName(),
            'latitude'          => $planner->trip['latitude'],
            'longitude'         => $planner->trip['longitude'],
            'timezone'          => $planner->trip['timezone'],
            'sky_sqm'           => $planner->trip['sqm'],
            'sky_sqm_estimated' => $trip->ownSky ? null : true,
            'instrument'        => $planner->instrumentName(),
            'home'              => $planner->homeName(),
            'home_sky_sqm'      => round((float) $trip->result['home_sqm'], 2),
            'nights'            => array_map(fn (array $night) => array_filter([
                'night'            => $night['night'],
                'dark_hours'       => $night['dark'],
                'moon'             => $night['moon'] ? ['illuminated_percent' => $night['moon']['fraction'], 'up_from' => $night['moon']['from'], 'up_until' => $night['moon']['until']] : null,
                'moonless_minutes' => $night['moonless_minutes'],
            ], fn ($value) => $value !== null), $planner->nightSummaries()),
            'total'   => count($all),
            'by_type' => collect($all)->countBy('type')->sortDesc()->all(),
            'objects' => array_map(fn (array $object) => McpSuggestions::row($object, [
                'new_because'   => $reasons[$object['reason']],
                'home_altitude' => $object['home_altitude'],
                'home_reserve'  => $object['before'],
                // only when it is not well placed in every night
                'well_placed_in' => count($object['nights']) < $nights ? $object['nights'] : null,
                'observations'   => $object['observations'],
            ]), array_slice($all, 0, (int) ($validated['limit'] ?? McpSuggestions::DEFAULT_LIMIT))),
            'schedule' => $plan ? array_map(fn (array $objects) => array_map(fn (array $object) => ['time' => $time($object['at']), 'object' => $object['name']], $objects), $plan['nights']) : null,
            'no_time'  => $plan && $plan['unplanned'] !== [] ? $plan['unplanned'] : null,
            'note'     => 'Contrast reserves are for a sky without Moon: with a bright Moon up, faint galaxies and nebulae are harder.',
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return McpTrip::schema($schema) + [
            'times' => $schema->boolean()->description('Also give a schedule: the most observed objects with a time each, per night (default false).'),
            'limit' => $schema->integer()->min(1)->max(McpSuggestions::MAX_LIMIT)->description('At most this many objects (default ' . McpSuggestions::DEFAULT_LIMIT . '); total says how many there are.'),
        ];
    }
}

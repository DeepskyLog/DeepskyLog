<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpTrip;
use App\Models\ObservingList;
use App\Services\TripPlanner;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission
 * (only offered to such a token, and checked again when called).
 */
#[Description('Save the trip plan-trip gives for the same arguments as observing lists: one list per night, or only one for night, each object with its time there. Give objects to save only the ones the observer chose. Call plan-trip first, show the observer the plan and ask before creating the lists: a trip of a week makes up to seven. The lists are private unless public is true.')]
#[IsDestructive(false)]
class CreateTripLists extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to create lists.');
        }
        if (! $request->user()->can('create', ObservingList::class)) {
            return Response::error('The observer may not create observing lists while working in their current role.');
        }
        [$trip, $validated] = McpTrip::from($request, [
            'objects'   => ['nullable', 'array', 'min:1', 'max:' . TripPlanner::MAX_OBJECTS],
            'objects.*' => ['required', 'string', 'max:100'],
            'name'      => ['nullable', 'string', 'max:100'],
            'public'    => ['nullable', 'boolean'],
        ]);
        if (! $trip instanceof McpTrip) {
            return $trip;
        }

        $planner = $trip->planner;
        $result  = $trip->result;
        $unknown = [];
        if (! empty($validated['objects'])) {
            $chosen            = array_flip(array_map(fn (string $name) => mb_strtolower(trim($name)), $validated['objects']));
            $result['objects'] = array_values(array_filter($result['objects'], fn (array $object) => isset($chosen[mb_strtolower($object['name'])])));
            $shown             = array_flip(array_map(mb_strtolower(...), array_column($planner->objects($result, $trip->reason)['objects'], 'name')));
            $unknown           = array_values(array_filter($validated['objects'], fn (string $name) => ! isset($shown[mb_strtolower(trim($name))])));
        }
        $lists = $planner->createLists($result, $trip->reason, $trip->night, $trip->minutes, trim(strip_tags((string) ($validated['name'] ?? ''))), (bool) ($validated['public'] ?? false));
        if ($lists === []) {
            return Response::error('There are no objects to put on a list.');
        }

        return Response::structured(array_filter([
            'lists' => array_map(fn (ObservingList $list) => [
                'id'              => $list->id,
                'name'            => $list->name_decoded,
                'night'           => \Carbon\Carbon::parse($list->planned_night)->toDateString(),
                'objects'         => $list->items()->count(),
                'url'             => route('observing-list.show', $list),
                'at_the_eyepiece' => route('observing-list.eyepiece', $list),
            ], $lists),
            'public'           => (bool) $lists[0]->public,
            'not_in_this_trip' => $unknown ?: null,
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return McpTrip::schema($schema) + [
            'objects' => $schema->array()->items($schema->string())->description('Only these objects of plan-trip, by name (default: the ' . TripPlanner::MAX_OBJECTS . ' most observed, as far as they fit in the nights).'),
            'name'    => $schema->string()->description('The name of the list; with several nights the date is added (default the place and the date).'),
            'public'  => $schema->boolean()->description('Make the lists visible to everybody (default false).'),
        ];
    }
}

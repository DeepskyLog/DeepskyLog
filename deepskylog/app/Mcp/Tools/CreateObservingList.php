<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\Location;
use App\Models\ObservingList;
use App\Services\ObservingListItemNameResolver;
use App\Services\ObservingListTimes;
use App\Services\StruveSigmaNames;
use App\Support\EphemerisDate;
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
#[Description('Save a new observing list for the observer with the given objects, in this order (for instance the result of get-tonights-best, or the unseen objects of get-catalog-progress). Pass all names in one call, as they are written in the observer\'s source: they are resolved as search-objects does, so do not look them up first; names DeepskyLog does not know are reported and left out. Objects can have a time: give night and times for the schedule you made or the observer chose, or make the list first and let plan-observing-list and save-observing-list-times work the times out. Never put times in the description. The list is private unless public is true. Ask the observer before creating a list.')]
#[IsDestructive(false)]
class CreateObservingList extends Tool
{
    public const MAX_OBJECTS = 500;

    public function shouldRegister(Request $request): bool
    {
        return self::allowed($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! self::allowed($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to create lists.');
        }
        $validated = $request->validate([
            'name'           => ['required', 'string', 'min:1', 'max:100'],
            'objects'        => ['required', 'array', 'min:1', 'max:' . self::MAX_OBJECTS],
            'objects.*'      => ['required', 'string', 'max:100'],
            'description'    => ['nullable', 'string', 'max:2000'],
            'public'         => ['nullable', 'boolean'],
            'night'          => ['nullable', 'required_with:times', 'date_format:Y-m-d'],
            'location_id'    => ['nullable', 'integer'],
            'times'          => ['nullable', 'array', 'max:' . self::MAX_OBJECTS],
            'times.*.object' => ['required', 'string', 'max:100'],
            'times.*.time'   => ['required', 'date_format:H:i'],
        ]);
        $user = $request->user();
        if (! $user->can('create', ObservingList::class)) {
            return Response::error('The observer may not create observing lists while working in their current role.');
        }

        $location = McpData::location($user, $validated['location_id'] ?? null);
        if (! empty($validated['location_id']) && $location === null) {
            return Response::error('That location is not one of the observer\'s. get-my-profile lists their locations.');
        }

        $resolver = app(ObservingListItemNameResolver::class);
        $resolve  = fn (string $name) => $resolver->resolve(StruveSigmaNames::designation(trim($name)) ?? trim($name));
        $resolved = [];
        $unknown  = [];
        foreach ($validated['objects'] as $name) {
            $name      = trim($name);
            $canonical = $resolve($name);
            if ($canonical === null) {
                $unknown[] = $name;
            } else {
                $resolved[] = $canonical;
            }
        }
        $resolved = array_values(array_unique($resolved));
        if ($resolved === []) {
            return Response::error('None of the objects is known to DeepskyLog: ' . implode(', ', $unknown) . '. Use search-objects to find their names.');
        }

        $description = trim(strip_tags((string) ($validated['description'] ?? '')));
        $list        = ObservingList::createWithObjects(
            $user,
            trim(strip_tags($validated['name'])) ?: 'Observing list',
            $resolved,
            $description !== '' ? $description : null,
            (bool) ($validated['public'] ?? false),
        );
        $times               = $validated['times'] ?? [];
        [$timed, $notInList] = $times !== [] ? $this->setTimes($list, $times, $resolve, $validated['night'], $location) : [0, []];

        return Response::structured(array_filter([
            'id'                     => $list->id,
            'name'                   => $list->name_decoded,
            'url'                    => route('observing-list.show', $list),
            'public'                 => (bool) $list->public,
            'objects_added'          => count($resolved),
            'unknown_names_left_out' => $unknown ?: null,
            'objects_with_time'      => $timed ?: null,
            'times_not_in_list'      => $notInList ?: null,
            'at_the_eyepiece'        => $timed ? route('observing-list.eyepiece', $list) : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * Give the objects of the new list their times in the night, at the
     * location.
     *
     * @param  list<array{object: string, time: string}>  $times
     * @return array{0: int, 1: list<string>}  the objects with a time, and the names not in the list
     */
    private function setTimes(ObservingList $list, array $times, \Closure $resolve, string $night, ?Location $location): array
    {
        $timezone = EphemerisDate::timezone($location);
        $items    = $list->items()->get()->keyBy(fn ($item) => mb_strtolower((string) $item->object_name));
        $timed    = [];
        $unknown  = [];
        foreach ($times as $time) {
            $item = $items->get(mb_strtolower((string) $resolve($time['object'])));
            if ($item === null) {
                $unknown[] = $time['object'];

                continue;
            }
            ObservingListTimes::setTime($list, $item, $time['time'], $night, $timezone);
            $timed[$item->id] = true;
        }
        if ($timed !== [] && $location !== null) {
            $list->update(['planned_location_id' => $location->id]);
        }

        return [count($timed), $unknown];
    }

    private static function allowed(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name'        => $schema->string()->description('The name of the list (made unique among the observer\'s lists).')->required(),
            'objects'     => $schema->array()->items($schema->string())->description('The object names, in observing order.')->required(),
            'description' => $schema->string()->description('What the list is for (plain text). Not for the times of the objects.'),
            'public'      => $schema->boolean()->description('Make the list visible to everybody (default false).'),
            'night'       => $schema->string()->format('date')->description('The evening of the night the times are in (Y-m-d); needed with times.'),
            'location_id' => $schema->integer()->description('The observer\'s location the times are for (default the standard location).'),
            'times'       => $schema->array()->items($schema->object([
                'object' => $schema->string()->description('An object of objects.')->required(),
                'time'   => $schema->string()->description('When to observe it: local time at the location (H:i); before noon is the morning after.')->required(),
            ]))->description('The planned time of each object. Objects left out get none.'),
        ];
    }
}

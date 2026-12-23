<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Mcp\Support\McpSessions;
use App\Models\Location;
use App\Models\Observation;
use App\Models\ObservationSession;
use App\Services\Weather\NightWeather;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The observer\'s own observing sessions, newest first: a session is the report of a night (or a few nights) at one location, with the weather, equipment and comments, and holds the observations of those nights. With id, one session in full with the list of the observer\'s observations in it. A draft is a copy of a session another observer shared with them, not public until they publish it.')]
#[IsReadOnly]
class ListMySessions extends Tool
{
    public const MAX_LIMIT = 50;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'id'          => ['nullable', 'integer'],
            'from'        => ['nullable', 'date_format:Y-m-d'],
            'to'          => ['nullable', 'date_format:Y-m-d'],
            'location_id' => ['nullable', 'integer'],
            'drafts_only' => ['nullable', 'boolean'],
            'limit'       => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_LIMIT],
            'offset'      => ['nullable', 'integer', 'min:0'],
        ]);
        $user = $request->user();
        if (! empty($validated['id'])) {
            $session = McpSessions::find($user, (int) $validated['id']);

            return $session === null
                ? Response::error('No session of the observer with that id.')
                : Response::structured($this->full($session, $user));
        }

        $offset = (int) ($validated['offset'] ?? 0);
        $query  = ObservationSession::query()->where('observerid', $user->username)
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->where('enddate', '>=', $from))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('begindate', '<=', $to . ' 23:59:59'))
            ->when($validated['location_id'] ?? null, fn ($q, $id) => $q->where('locationid', $id))
            ->when($validated['drafts_only'] ?? false, fn ($q) => $q->where('active', 0));
        $total    = (clone $query)->count();
        $sessions = $query->orderByDesc('begindate')->orderByDesc('id')->offset($offset)->limit((int) ($validated['limit'] ?? 20))->get();
        ObservationSession::preloadOtherObservers($sessions);
        $counts = DB::table('sessionObservations as so')->join('observations as o', 'o.id', '=', 'so.observationid')
            ->whereIn('so.sessionid', $sessions->pluck('id'))->where('o.observer_username', $user->username)
            ->groupBy('so.sessionid')->pluck(DB::raw('count(*)'), 'so.sessionid');

        return Response::structured([
            'total'    => $total,
            'offset'   => $offset,
            'sessions' => $sessions->map(fn (ObservationSession $session) => McpSessions::row($session, $user, (int) ($counts[$session->id] ?? 0)))->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function full(ObservationSession $session, \App\Models\User $user): array
    {
        $observations = McpSessions::observations($session);
        $row          = McpSessions::row($session, $user, $observations['own']->count(), true);
        if (! isset($row['weather']) && NightWeather::appliesToSession($session) && ($nights = NightWeather::forSession($session)) !== null) {
            $row['measured_weather'] = McpData::text(NightWeather::text($nights));
        }
        $locations = Location::query()->whereIn('id', $observations['own']->pluck('location_id')->filter()->unique())->get()->keyBy('id');

        return $row + array_filter(['observations_of_others' => $observations['others']]) + [
            'my_observations' => $observations['own']->map(function (Observation $observation) use ($locations) {
                $of = McpObservations::nightOf($observation, $locations[$observation->location_id] ?? null);

                return array_filter([
                    'id'          => $observation->id,
                    'object'      => $observation->target_name,
                    'night'       => $of['night'],
                    'time'        => $of['time'],
                    'has_drawing' => $observation->has_drawing ? true : null,
                    'description' => McpData::text($observation->description, 150) ?: null,
                ], fn ($value) => $value !== null);
            })->all(),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'          => $schema->integer()->description('One session in full.'),
            'from'        => $schema->string()->format('date')->description('Sessions from this date on (Y-m-d).'),
            'to'          => $schema->string()->format('date')->description('Sessions up to this date (Y-m-d).'),
            'location_id' => $schema->integer()->description('Only sessions at this location (get-my-profile).'),
            'drafts_only' => $schema->boolean()->description('Only the drafts.'),
            'limit'       => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('Default 20.'),
            'offset'      => $schema->integer()->min(0)->description('Skip this many, for the next page.'),
        ];
    }
}

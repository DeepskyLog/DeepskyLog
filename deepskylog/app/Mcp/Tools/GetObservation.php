<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Models\Filter;
use App\Models\Lens;
use App\Models\Location;
use App\Models\Observation;
use App\Models\SolarActivity;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('One of the observer\'s own observations in full: the whole description, equipment, conditions, the details of a deep-sky or comet observation, and the link to its page.')]
#[IsReadOnly]
class GetObservation extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated   = $request->validate(['id' => ['required', 'integer']]);
        $user        = $request->user();
        $observation = Observation::query()
            ->with(['instrument.instrument_make', 'eyepiece.eyepiece_make'])
            ->where('observer_username', $user->username)
            ->find($validated['id']);
        if ($observation === null) {
            return Response::error('No observation of yours with that id. list-my-observations gives the ids.');
        }

        $location = $observation->location_id ? Location::query()->find($observation->location_id) : null;
        $filter   = $observation->filter_id ? Filter::query()->find($observation->filter_id) : null;
        $lens     = $observation->lens_id ? Lens::query()->find($observation->lens_id) : null;

        $details = null;
        if ($observation->target_type === Observation::TYPE_DEEPSKY) {
            $row        = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->first();
            $objectType = DB::table('objects')->where('name', $observation->target_key)->value('type');
            $isDouble   = strtoupper(trim((string) $objectType)) === McpObservations::DOUBLE_STAR_TYPE;
            $details    = $row ? array_filter([
                'visibility'            => McpData::visibility($row->visibility, $objectType),
                'estimated_size_arcsec' => $row->large_diameter > 0 ? trim((float) $row->large_diameter . ($row->small_diameter > 0 ? ' x ' . (float) $row->small_diameter : '')) : null,
                // 1 yes, 0 no; the observations of the old site have -1 for not given
                'stellar'               => (int) $row->stellar === 1 ? true : null,
                'extended'              => (int) $row->extended === 1 ? true : null,
                'resolved'              => (int) $row->resolved === 1 ? true : null,
                'mottled'               => (int) $row->mottled === 1 ? true : null,
                'unusual_shape'         => (int) $row->unusual_shape === 1 ? true : null,
                'nice_field'            => (int) $row->nice_field === 1 ? true : null,
                // a double star
                'equal_brightness'      => $isDouble && (int) $row->equal_brightness === 1 ? true : null,
                'component1_color'      => $isDouble ? (McpObservations::COMPONENT_COLORS[(int) ($row->component1 ?? 0)] ?? null) : null,
                'component2_color'      => $isDouble ? (McpObservations::COMPONENT_COLORS[(int) ($row->component2 ?? 0)] ?? null) : null,
            ], fn ($value) => $value !== null) : null;
        } elseif ($observation->target_type === Observation::TYPE_COMET) {
            $row     = DB::table('comet_observation_details')->where('observation_id', $observation->id)->first();
            $details = $row ? array_filter(collect((array) $row)->except('observation_id')->all(), fn ($value) => $value !== null && $value !== '' && $value !== -99.9 && $value !== -1) : null;
        }

        $solar = SolarActivity::appliesTo($observation->target_table, $observation->target_key) ? SolarActivity::find($observation->id) : null;

        $sessions = DB::table('sessionObservations as so')
            ->join('observation_sessions as s', 's.id', '=', 'so.sessionid')
            ->where('so.observationid', $observation->id)
            ->get(['s.id', 's.name'])
            ->map(fn ($session) => ['id' => $session->id, 'name' => McpData::plain($session->name)])->all();

        return Response::structured(array_filter([
            'id'                 => $observation->id,
            'url'                => $observation->detailUrl($user->slug),
            'object'             => $observation->target_name,
            'kind'               => $observation->target_type,
            'date'               => $observation->observed_on?->format('Y-m-d'),
            'time_ut'            => $observation->observed_time ?: null,
            'instrument'         => $observation->instrument ? McpData::plain($observation->instrument->fullName()) : null,
            'location'           => $location ? McpData::plain($location->name) : null,
            'eyepiece'           => $observation->eyepiece ? McpData::plain($observation->eyepiece->fullName()) : null,
            'magnification'      => $observation->magnification !== null ? (float) $observation->magnification : null,
            'filter'             => $filter ? McpData::plain($filter->fullName()) : null,
            'lens'               => $lens ? McpData::plain($lens->fullName()) : null,
            'seeing'             => $observation->seeing ?: null,
            'transparency'       => $observation->transparency ?: null,
            'limiting_magnitude' => $observation->limiting_magnitude    > 0 ? (float) $observation->limiting_magnitude : null,
            'sqm'                => $observation->getRawOriginal('sqm') > 0 ? (float) $observation->getRawOriginal('sqm') : null,
            'class'              => $observation->observer_class,
            'event'              => $observation->observed_event,
            'solar_activity'     => $solar ? array_filter($solar->values(), fn ($value) => $value !== null) : null,
            'language'           => $observation->language,
            'description'        => McpData::text($observation->description) ?: null,
            'drawing'            => (bool) $observation->has_drawing,
            'details'            => $details ?: null,
            'sessions'           => $sessions ?: null,
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The id of the observation (from list-my-observations or get-object).')->required(),
        ];
    }
}

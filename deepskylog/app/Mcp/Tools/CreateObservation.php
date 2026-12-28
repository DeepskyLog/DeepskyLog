<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Models\Observation;
use App\Models\SolarActivity;
use App\Services\Import\CsvObservationImporter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission (only
 * offered to such a token, and checked again when called).
 *
 * It saves an observation as the observation form does (date and time local
 * at the location, stored in UT; the horizon check; the details of a
 * deep-sky or comet observation), with the object looked up and an
 * observation already there found as the CSV import and the eyepiece's
 * Quick note do (CsvObservationImporter). It never changes an observation
 * that is already there: that is reported with its id (update-observation
 * changes it).
 */
#[Description('Log a new observation for the observer: an object (deep-sky object, planet, the Moon or a lunar feature, a planet\'s moon, asteroid, comet or atmospheric phenomenon such as a halo, sun dog, rainbow or aurora), the night (or the calendar date) and local time, the location and equipment (default the standard telescope and location; ids from get-my-profile) and the description of what they saw. Only for what they saw with their own eyes: do not log an object they only photographed or saw on a camera\'s screen, and of one they also saw only the visual part. Write down the observer\'s own words, do not invent or embellish a description. Show the observer what will be saved and ask before saving. An object below the horizon at that moment is refused unless below_horizon_ok is true (check the date, time and location with the observer first); an observation of the same object, moment and instrument that is already there is reported, not changed (update-observation changes it). An atmospheric phenomenon is saved without an instrument unless instrument_id is given; night is the day itself for one seen from 06:00 on. Drawings (no photographs of the object) are added on the site.')]
#[IsDestructive(false)]
class CreateObservation extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to log observations.');
        }
        $validated = $request->validate([
            ...McpObservations::rules(),
            'object'      => ['required', 'string', 'max:100'],
            'night'       => ['nullable', 'date_format:Y-m-d', 'required_without:date', 'prohibits:date'],
            'description' => ['required', 'string', 'max:' . McpObservations::MAX_DESCRIPTION],
        ]);
        $user = $request->user();

        $description = trim($validated['description']);
        if ($description === '') {
            return Response::error('The description is empty: write down what the observer saw.');
        }

        $importer = new CsvObservationImporter($user);
        $target   = McpObservations::target($importer, $validated['object']);
        if (is_string($target)) {
            return Response::error($target);
        }
        // A halo or rainbow is seen without an instrument, unless they name one
        $isPhenomenon = $target['type'] === Observation::TYPE_ATMOSPHERIC;

        // The observer's own equipment and location only
        $instrument = $isPhenomenon && empty($validated['instrument_id']) ? null : McpData::instrument($user, $validated['instrument_id'] ?? null);
        if ($instrument === null && (! $isPhenomenon || ! empty($validated['instrument_id']))) {
            return Response::error(empty($validated['instrument_id'])
                ? 'The observer has no standard telescope: give instrument_id (get-my-profile lists the instruments). For the naked eye, they add an instrument of the type Naked Eye on the site.'
                : 'No instrument of the observer with that id. get-my-profile lists the instruments.');
        }
        $location = McpData::location($user, $validated['location_id'] ?? null);
        if ($location === null && ! empty($validated['location_id'])) {
            return Response::error('No location of the observer with that id. get-my-profile lists the locations.');
        }
        $owned = McpObservations::equipment($user, $validated);
        if (is_string($owned)) {
            return Response::error($owned);
        }
        // As the form: the lens always used with the telescope
        $owned['lens_id'] ??= $instrument?->lens_id ? (int) $instrument->lens_id : null;

        $objectType = McpObservations::objectType($target);
        if (($error = McpObservations::visibilityError($objectType, $validated['visibility'] ?? null)) !== null) {
            return Response::error($error);
        }
        if (($error = McpObservations::eventError($validated['event'] ?? null, $target)) !== null) {
            return Response::error($error);
        }
        $isSun = SolarActivity::appliesTo($target['table'], $target['key']);
        if ($isSun && ($contradiction = SolarActivity::contradiction($validated)) !== null) {
            return Response::error($contradiction[1]);
        }
        // The Sun is observed by day: its night is the day itself
        $byDay  = isset($validated['date']) 
            || Observation::morningIsOfTheDay($target['table'], $target['key'], (int) substr($validated['time'] ?? '00', 0, 2));
        $moment = McpObservations::moment($validated['date'] ?? $validated['night'], $validated['time'] ?? null, $location, $byDay);
        if (is_string($moment)) {
            return Response::error($moment);
        }

        $warnings = [];
        $reason   = McpObservations::belowHorizon($target, $location, $moment);
        if ($reason !== null) {
            if (empty($validated['below_horizon_ok'])) {
                return Response::error($reason . ' Check the night, the local time and the location with the observer; set below_horizon_ok only when they confirm it is right.');
            }
            $warnings[] = $reason . ' Saved as the observer confirmed.';
        }

        $existing = $importer->findExistingObservation($target['type'], $target['key'], $moment['observed_on'], $moment['observed_time'], $instrument ? (int) $instrument->id : null);
        if ($existing !== null) {
            return Response::error("The observer already has an observation of {$target['name']} at that moment with that instrument (id {$existing->id}, " . $existing->detailUrl($user->slug) . '). It was not changed: update-observation changes it.');
        }

        // The form does not ask these for a phenomenon
        if ($isPhenomenon) {
            foreach (['seeing', 'transparency', 'sqm', 'limiting_magnitude'] as $field) {
                if (isset($validated[$field])) {
                    $warnings[] = "{$field} is not kept for an atmospheric phenomenon.";
                    unset($validated[$field]);
                }
            }
        }

        $isDeepsky     = $target['type'] === Observation::TYPE_DEEPSKY;
        $magnification = Observation::normalizeMagnification($validated['magnification'] ?? null);

        $observation = DB::transaction(function () use ($user, $validated, $target, $objectType, $moment, $location, $instrument, $owned, $description, $magnification, $isSun) {
            $observation = Observation::create([
                'observer_username'  => $user->username,
                'observer_user_id'   => $user->id,
                'target_type'        => $target['type'],
                'target_table'       => $target['table'],
                'target_key'         => $target['key'],
                'target_name'        => $target['name'],
                'observed_on'        => $moment['observed_on'],
                'observed_time'      => $moment['observed_time'],
                'location_id'        => $location?->id,
                'instrument_id'      => $instrument?->id,
                'eyepiece_id'        => $owned['eyepiece_id'] ?? null,
                'lens_id'            => $owned['lens_id']     ?? null,
                'filter_id'          => $owned['filter_id']   ?? null,
                'language'           => $validated['language'] ?? McpObservations::language($user),
                'description'        => McpObservations::html($description),
                'seeing'             => $validated['seeing']       ?? null,
                'transparency'       => $validated['transparency'] ?? null,
                'sqm'                => isset($validated['sqm']) ? round((float) $validated['sqm'], 2) : null,
                'limiting_magnitude' => isset($validated['limiting_magnitude']) ? round((float) $validated['limiting_magnitude'], 2) : null,
                'observer_class'     => $validated['class'] ?? null,
                'observed_event'     => $validated['event'] ?? null,
                'magnification'      => Observation::magnificationTable($target['type']) === 'observations' ? $magnification : null,
                'has_drawing'        => false,
            ]);
            McpObservations::writeDetails($observation, [
                'visibility'    => $validated['visibility'] ?? null,
                'magnification' => $magnification,
                ...array_map(fn ($flag) => empty($validated[$flag]) ? 0 : 1, array_combine(McpObservations::DETAIL_FLAGS, McpObservations::DETAIL_FLAGS)),
                ...($objectType === McpObservations::DOUBLE_STAR_TYPE ? McpObservations::doubleStarDetails($validated) : []),
            ]);
            if ($isSun) {
                SolarActivity::saveFor((int) $observation->id, $validated);
            }

            return $observation;
        });
        // The detail rows are written without model events
        Observation::clearResponseCache();

        $warnings = [...$warnings, ...McpObservations::notApplying($target['type'], $objectType, $validated, $isSun)];

        return Response::structured(array_filter([
            'id'            => $observation->id,
            'url'           => $observation->detailUrl($user->slug),
            'object'        => $target['name'],
            'kind'          => $target['type'],
            'night'         => McpObservations::nightOf($observation, $location)['night'],
            'local_date'    => $moment['local_date'],
            'local_time'    => $moment['time'],
            'date_ut'       => $moment['observed_on'],
            'time_ut'       => $moment['observed_time'],
            'location'      => $location ? McpData::plain($location->name) : null,
            'instrument'    => $instrument ? McpData::plain($instrument->fullName()) : null,
            'magnification' => $magnification !== null ? (float) $magnification : null,
            'visibility'    => $isDeepsky ? McpData::visibility($validated['visibility'] ?? null, $objectType) : null,
            'solar_activity' => $isSun ? SolarActivity::find($observation->id)?->values() : null,
            'warnings'      => $warnings ?: null,
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpObservations::schema($schema);
        $fields['object']->required();
        $fields['description']->required();
        $fields['time']->description('The local time at the location (H:i, 24 h); a time before 12:00 is the morning after the evening of night, but not for the Sun or with date. Leave out when the observer does not know it.');
        $fields['location_id']->description('One of the observer\'s locations (default the standard location; get-my-profile).');
        $fields['instrument_id']->description('One of the observer\'s instruments (default the standard telescope, none for an atmospheric phenomenon; get-my-profile).');
        $fields['lens_id']->description('One of the observer\'s lenses (Barlow, reducer; default the lens always used with the instrument).');
        $fields['language']->description('The language of the description, two letters ("en", "nl"; default the observer\'s observation language).');

        return $fields;
    }
}

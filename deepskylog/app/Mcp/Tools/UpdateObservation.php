<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Models\Instrument;
use App\Models\Location;
use App\Models\Observation;
use App\Models\SolarActivity;
use App\Services\Import\CsvObservationImporter;
use App\Services\Observations\ObservedEvents;
use Carbon\Carbon;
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
 * It changes one of the observer's own observations as the edit form does:
 * only the fields given (and those of `clear`), through the model, so
 * ObservationObserver keeps the statistics, equipment counters, sessions and
 * translations in step. The moment is the night and local time at the
 * location; a field of it that is left out keeps its value, and a moment
 * that is not touched keeps its stored UT date and time (and the old
 * columns of a migrated observation). The kind of target never changes, the
 * drawing is not touched.
 */
#[Description('Change one of the observer\'s own observations (ids from list-my-observations; get-observation shows it in full). Only the fields given change; clear empties fields. The night and local time work as in create-observation; a time given alone stays in the same night (of the Sun the same day), and changing only the location keeps the local time. description replaces the whole description (formatting such as bold or lists of the old one is lost), append_description adds a paragraph at its end. The object can only be changed to one of the same kind (a deep-sky object for another deep-sky object). The horizon check applies when the object, moment or location changes. Show the observer what will change and ask before changing it; write down their own words.')]
#[IsDestructive]
class UpdateObservation extends Tool
{
    /** the fields `clear` empties */
    public const CLEARABLE = ['time', 'location_id', 'eyepiece_id', 'lens_id', 'filter_id', 'magnification', 'visibility', 'seeing', 'transparency', 'sqm', 'limiting_magnitude', 'class', 'event', 'component1_color', 'component2_color', ...SolarActivity::FIELDS];

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to change observations.');
        }
        $validated = $request->validate([
            ...McpObservations::rules(),
            'id'                 => ['required', 'integer'],
            'night'              => ['nullable', 'date_format:Y-m-d', 'prohibits:date'],
            'append_description' => ['nullable', 'string', 'max:' . McpObservations::MAX_DESCRIPTION],
            'clear'              => ['nullable', 'array'],
            'clear.*'            => ['string', 'in:' . implode(',', self::CLEARABLE)],
        ]);
        $user  = $request->user();
        $given = array_filter($validated, fn ($value) => $value !== null);
        $clear = array_values(array_unique($validated['clear'] ?? []));
        foreach ($clear as $field) {
            if (isset($given[$field])) {
                return Response::error("{$field} is both given and cleared.");
            }
        }

        $observation = Observation::query()->where('observer_username', $user->username)->find($validated['id']);
        if ($observation === null) {
            return Response::error('No observation of yours with that id. list-my-observations gives the ids.');
        }
        if (array_diff(array_keys($given), ['id', 'below_horizon_ok', 'clear']) === [] && $clear === []) {
            return Response::error('Nothing to change: give the fields to change or clear.');
        }
        if (isset($given['description'], $given['append_description'])) {
            return Response::error('Give either description (replaces it) or append_description (adds to it), not both.');
        }
        foreach (['description', 'append_description'] as $key) {
            if (array_key_exists($key, $given) && trim($given[$key]) === '') {
                return Response::error("{$key} is empty.");
            }
        }

        // The observer's own location and equipment only
        $oldLocation = $observation->location_id ? Location::query()->find($observation->location_id) : null;
        $location    = $oldLocation;
        if (isset($given['location_id'])) {
            $location = McpData::location($user, $given['location_id']);
            if ($location === null) {
                return Response::error('No location of the observer with that id. get-my-profile lists the locations.');
            }
        } elseif (in_array('location_id', $clear, true)) {
            $location = null;
        }
        $instrument = null;
        if (isset($given['instrument_id'])) {
            $instrument = McpData::instrument($user, $given['instrument_id']);
            if ($instrument === null) {
                return Response::error('No instrument of the observer with that id. get-my-profile lists the instruments.');
            }
        }
        $owned = McpObservations::equipment($user, $given);
        if (is_string($owned)) {
            return Response::error($owned);
        }

        $importer = new CsvObservationImporter($user);
        $target   = ['type' => (string) $observation->target_type, 'table' => (string) $observation->target_table, 'key' => (string) $observation->target_key, 'name' => (string) $observation->target_name];
        if (isset($given['object'])) {
            $target = McpObservations::target($importer, $given['object']);
            if (is_string($target)) {
                return Response::error($target);
            }
            if ($target['type'] !== $observation->target_type) {
                return Response::error("{$target['name']} is not of the same kind as {$observation->target_name} ({$target['type']}, not {$observation->target_type}). Delete the observation on the site and log a new one instead.");
            }
        }

        if (($error = McpObservations::eventError($given['event'] ?? null, $target)) !== null) {
            return Response::error($error);
        }

        // The solar activity: the fields not given keep their values, but the
        // Wolf number follows new counts
        $isSun = SolarActivity::appliesTo($target['table'], $target['key']);
        $solar = SolarActivity::find($observation->id)?->values() ?? [];
        $solarChanged = array_values(array_intersect(SolarActivity::FIELDS, [...array_keys($given), ...$clear]));
        if (array_intersect(['sunspot_groups', 'sunspots'], $solarChanged) !== [] && SolarActivity::wolf($solar['sunspot_groups'] ?? null, $solar['sunspots'] ?? null) !== null) {
            $solar['wolf_number'] = null;
        }
        $solar = [...$solar, ...array_intersect_key($given, array_flip(SolarActivity::FIELDS)), ...array_fill_keys(array_intersect(SolarActivity::FIELDS, $clear), null)];
        if (! isset($given['wolf_number']) && SolarActivity::wolf($solar['sunspot_groups'] ?? null, $solar['sunspots'] ?? null) !== null) {
            $solar['wolf_number'] = null;
        }
        if ($isSun && $solarChanged !== [] && ($contradiction = SolarActivity::contradiction($solar)) !== null) {
            return Response::error($contradiction[1]);
        }

        // A double star has a visibility scale of its own
        $objectType = McpObservations::objectType($target);
        if (($error = McpObservations::visibilityError($objectType, $given['visibility'] ?? null)) !== null) {
            return Response::error($error);
        }
        if (isset($given['object']) && ! isset($given['visibility']) && ! in_array('visibility', $clear, true)) {
            $wasDouble = McpObservations::objectType(['type' => (string) $observation->target_type, 'key' => (string) $observation->target_key, 'table' => '', 'name' => '']) === McpObservations::DOUBLE_STAR_TYPE;
            $stored    = DB::table('deepsky_observation_details')->where('observation_id', $observation->id)->value('visibility');
            if ($stored !== null && $wasDouble !== ($objectType === McpObservations::DOUBLE_STAR_TYPE)) {
                return Response::error('Double stars and other deep-sky objects have different visibility scales: give the visibility for ' . $target['name'] . ' (or clear it).');
            }
        }

        // The moment: the parts not given keep their local values
        $momentChanged = isset($given['night']) || isset($given['date']) || isset($given['time']) || in_array('time', $clear, true)
            || (int) $location?->id !== (int) $oldLocation?->id;
        $moment = null;
        if ($momentChanged) {
            // By day: a calendar date, and always for the Sun
            $current = McpObservations::nightOf($observation, $oldLocation, isset($given['date']) ? true : null);
            $night   = $given['date'] ?? $given['night'] ?? $current['night'];
            if ($night === null) {
                return Response::error('The observation has no date: give the night.');
            }
            $time   = in_array('time', $clear, true) ? null : ($given['time'] ?? $current['time']);
            $byDay  = isset($given['date']) || Observation::morningIsOfTheDay($target['table'], $target['key'], (int) substr($time ?? '00', 0, 2));
            $moment = McpObservations::moment($night, $time, $location, $byDay);
            if (is_string($moment)) {
                return Response::error($moment);
            }
        }

        $warnings  = [];
        $effective = $moment ?? self::storedMoment($observation, $location);
        if (isset($given['object']) || $momentChanged) {
            $reason = McpObservations::belowHorizon($target, $location, $effective);
            if ($reason !== null) {
                if (empty($given['below_horizon_ok'])) {
                    return Response::error($reason . ' Check the night, the local time and the location with the observer; set below_horizon_ok only when they confirm it is right.');
                }
                $warnings[] = $reason . ' Saved as the observer confirmed.';
            }
        }

        $instrumentId = $instrument?->id ?? $observation->instrument_id;
        if (isset($given['object']) || $momentChanged || $instrument !== null) {
            $existing = $importer->findExistingObservation(
                $target['type'],
                $target['key'],
                $effective['observed_on'],
                $effective['observed_time'],
                $instrumentId !== null ? (int) $instrumentId : null,
            );
            if ($existing !== null && (int) $existing->id !== (int) $observation->id) {
                return Response::error("The observer already has another observation of {$target['name']} at that moment with that instrument (id {$existing->id}, " . $existing->detailUrl($user->slug) . '). Nothing was changed.');
            }
        }

        // The columns of the observation
        $changes = [];
        if (isset($given['object'])) {
            $changes += ['target_table' => $target['table'], 'target_key' => $target['key'], 'target_name' => $target['name']];
            // The new object may not have the event of the old one
            $changes['observed_event'] = ObservedEvents::valid($observation->observed_event, $target['table'], $target['key']);
        }
        if ($moment !== null) {
            $changes += ['observed_on' => $moment['observed_on'], 'observed_time' => $moment['observed_time']];
            // A migrated observation keeps its old YYYYMMDD / HHMM columns in step (-9999: no time)
            if ($observation->legacy_date_int !== null) {
                $changes['legacy_date_int'] = (int) Carbon::parse($moment['observed_on'])->format('Ymd');
                $changes['legacy_time_int'] = $moment['observed_time'] !== null ? (int) str_replace(':', '', substr($moment['observed_time'], 0, 5)) : -9999;
            }
        }
        if (isset($given['location_id']) || in_array('location_id', $clear, true)) {
            $changes['location_id'] = $location?->id;
        }
        if ($instrument !== null) {
            $changes['instrument_id'] = $instrument->id;
        }
        foreach (['eyepiece_id', 'lens_id', 'filter_id'] as $key) {
            if (isset($owned[$key])) {
                $changes[$key] = $owned[$key];
            } elseif (in_array($key, $clear, true)) {
                $changes[$key] = null;
            }
        }
        if (isset($given['description'])) {
            $changes['description'] = McpObservations::html(trim($given['description']));
        } elseif (isset($given['append_description'])) {
            $changes['description'] = (string) $observation->description . McpObservations::html(trim($given['append_description']));
        }
        foreach (['seeing' => 'seeing', 'transparency' => 'transparency', 'class' => 'observer_class', 'event' => 'observed_event', 'language' => 'language'] as $key => $column) {
            if (isset($given[$key])) {
                $changes[$column] = $given[$key];
            } elseif (in_array($key, $clear, true)) {
                $changes[$column] = null;
            }
        }
        foreach (['sqm', 'limiting_magnitude'] as $key) {
            if (isset($given[$key])) {
                $changes[$key] = round((float) $given[$key], 2);
            } elseif (in_array($key, $clear, true)) {
                $changes[$key] = null;
            }
        }

        // The columns of the detail row
        $details = [];
        if (isset($given['magnification']) || in_array('magnification', $clear, true)) {
            $magnification = isset($given['magnification']) ? Observation::normalizeMagnification($given['magnification']) : null;
            // On the observation itself for the kinds without a detail table
            if (Observation::magnificationTable($observation->target_type) === 'observations') {
                $changes['magnification'] = $magnification;
            } else {
                $details['magnification'] = $magnification;
            }
        }
        if ($observation->target_type === Observation::TYPE_DEEPSKY) {
            if (isset($given['visibility'])) {
                $details['visibility'] = (int) $given['visibility'];
            } elseif (in_array('visibility', $clear, true)) {
                $details['visibility'] = null;
            }
            foreach (McpObservations::DETAIL_FLAGS as $flag) {
                if (isset($given[$flag])) {
                    $details[$flag] = $given[$flag] ? 1 : 0;
                }
            }
            if ($objectType === McpObservations::DOUBLE_STAR_TYPE) {
                $details += McpObservations::doubleStarDetails($given);
                foreach (['component1' => 'component1_color', 'component2' => 'component2_color'] as $column => $key) {
                    if (in_array($key, $clear, true)) {
                        $details[$column] = null;
                    }
                }
            }
        }

        DB::transaction(function () use ($observation, $changes, $details, $isSun, $solar, $solarChanged) {
            $observation->fill($changes)->save();
            if ($details !== []) {
                McpObservations::writeDetails($observation, $details);
            }
            if (! $isSun) {
                // Not of the Sun any more
                SolarActivity::whereKey($observation->id)->delete();
            } elseif ($solarChanged !== []) {
                SolarActivity::saveFor((int) $observation->id, $solar);
            }
        });
        // The detail rows are written without model events
        Observation::clearResponseCache();

        $warnings = [...$warnings, ...McpObservations::notApplying((string) $observation->target_type, $objectType, $given, $isSun)];
        $fresh    = $observation->fresh();
        $now      = McpObservations::nightOf($fresh, $location);

        return Response::structured(array_filter([
            'id'         => $fresh->id,
            'url'        => $fresh->detailUrl($user->slug),
            'object'     => $fresh->target_name,
            'kind'       => $fresh->target_type,
            'night'      => $now['night'],
            'local_date' => $fresh->localDate($location),
            'local_time' => $now['time'],
            'date_ut'    => Carbon::parse($fresh->observed_on)->toDateString(),
            'time_ut'    => $fresh->time !== null ? $fresh->observed_time : null,
            'location'   => $location ? McpData::plain($location->name) : null,
            'instrument' => $fresh->instrument_id ? McpData::plain((string) Instrument::query()->find($fresh->instrument_id)?->fullName()) : null,
            'changed'    => array_values(array_unique([...array_keys($changes), ...array_keys($details), ...($isSun ? $solarChanged : [])])),
            'warnings'   => $warnings ?: null,
        ], fn ($value) => $value !== null));
    }

    /**
     * The stored moment of the observation, in the shape of
     * McpObservations::moment(), for the horizon check of a new object.
     *
     * @return array{local_date: string, time: ?string, observed_on: string, observed_time: ?string}
     */
    private static function storedMoment(Observation $observation, ?Location $location): array
    {
        $hasTime = $observation->time !== null;

        return [
            'local_date'    => (string) $observation->localDate($location),
            'time'          => $observation->localTime($location),
            'observed_on'   => Carbon::parse($observation->observed_on)->toDateString(),
            'observed_time' => $hasTime ? $observation->observed_time : null,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpObservations::schema($schema);
        $fields['object']->description('Another object of the same kind, as search-objects names it.');
        $fields['night']->description('The night of the observation: the date of its evening (Y-m-d), for the Sun the day itself. Or give date. Left out: the night it has.');
        $fields['time']->description('The local time at the location (H:i, 24 h); a time before 12:00 is the morning after the evening of the night, but not for the Sun or with date. Left out: the time it has.');
        $fields['description']->description('The new description, replacing the whole old one: the observer\'s own words (plain text; blank lines separate paragraphs).');

        return [
            'id'                 => $schema->integer()->description('The id of the observation (from list-my-observations).')->required(),
            ...$fields,
            'append_description' => $schema->string()->description('Text to add as a paragraph at the end of the description, keeping the old one as it is.'),
            'clear'              => $schema->array()->items($schema->string()->enum(self::CLEARABLE))->description('Fields to empty, for instance ["eyepiece_id", "filter_id"]; clearing time leaves only the night.'),
        ];
    }
}

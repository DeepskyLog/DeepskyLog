<?php

namespace App\Mcp\Support;

use App\Models\Eyepiece;
use App\Models\Filter;
use App\Models\Lens;
use App\Models\Location;
use App\Models\Observation;
use App\Models\SolarActivity;
use App\Models\User;
use App\Services\Import\CsvObservationImporter;
use App\Services\Observations\ObservedEvents;
use App\Services\Observations\TargetAltitude;
use App\Services\StruveSigmaNames;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/**
 * What the tools that log and edit observations (CreateObservation,
 * CreateObservations, UpdateObservation) share: the fields, the observer's own equipment, the
 * object, the moment from the night and the local time, the horizon check,
 * the description and the detail rows, as the observation form has them.
 */
class McpObservations
{
    /** as the CSV import and the eyepiece's Quick note */
    public const MAX_DESCRIPTION = 10000;

    /** from about this many on, a CSV file for the import page is better than a tool */
    public const CSV_FROM = 100;

    /** the file /observation/import reads, for an assistant that makes one */
    public const CSV_FORMAT = 'one observation per line without a header line, UTF-8, separated by ; with 25 columns: 1 object, 2 observer (ignored), 3 date DD-MM-YYYY and 4 time HH:MM, both in UT (convert local times, with summer time; empty when unknown), 5 location, 6 instrument, 7 eyepiece, 8 filter, 9 lens (exactly the names they have in DeepskyLog; the instrument is required, except for an atmospheric phenomenon), 10 seeing 1-5, 11 limiting magnitude, 12 SQM, 13 visibility 1-7 (deep-sky only), 14 language (two letters), 15 description (required, on one line, with <br> for a new line, between double quotes when it holds a ; or a quote, and a quote in it doubled), 16 file name of a drawing, 17 class A/B/C, 18 event, and for the Sun 19 sunspot groups, 20 sunspots, 21 Wolf, 22 Beck, 23 CV, 24 SN and 25 IS number. It has no column for the magnification. A line with the same object, date, UT time and instrument as an observation already there replaces the values of that one, so leave those out';

    /** the yes/no details of a deep-sky observation */
    public const DETAIL_FLAGS = ['stellar', 'extended', 'resolved', 'mottled', 'unusual_shape', 'nice_field'];

    /** the object type of a double star, which has a visibility scale and details of its own */
    public const DOUBLE_STAR_TYPE = 'DS';

    /** the visibility of a double star: 1 resolved, 2 appears as an 8, 3 not resolved (as the form) */
    public const DOUBLE_STAR_VISIBILITY_MAX = 3;

    /** the details of a double star observation */
    public const DOUBLE_STAR_FIELDS = ['equal_brightness', 'component1_color', 'component2_color'];

    /** the colours of the components of a double star, by the value stored in component1/component2 */
    public const COMPONENT_COLORS = [1 => 'white', 2 => 'red', 3 => 'orange', 4 => 'yellow', 5 => 'green', 6 => 'blue'];

    /**
     * The validation rules of the optional fields of both tools.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'object'             => ['nullable', 'string', 'max:100'],
            'night'              => ['nullable', 'date_format:Y-m-d'],
            'time'               => ['nullable', 'date_format:H:i'],
            'description'        => ['nullable', 'string', 'max:' . self::MAX_DESCRIPTION],
            'location_id'        => ['nullable', 'integer'],
            'date'               => ['nullable', 'date_format:Y-m-d'],
            'instrument_id'      => ['nullable', 'integer'],
            'eyepiece_id'        => ['nullable', 'integer'],
            'lens_id'            => ['nullable', 'integer'],
            'filter_id'          => ['nullable', 'integer'],
            'magnification'      => ['nullable', 'numeric', 'min:1', 'max:2000'],
            'visibility'         => ['nullable', 'integer', 'between:1,7'],
            'seeing'             => ['nullable', 'integer', 'between:1,5'],
            'transparency'       => ['nullable', 'integer', 'between:1,5'],
            'sqm'                => ['nullable', 'numeric', 'between:10,23'],
            'limiting_magnitude' => ['nullable', 'numeric', 'between:0,8'],
            'class'              => ['nullable', 'string', 'in:' . implode(',', Observation::OBSERVER_CLASSES)],
            'event'              => ['nullable', 'string', 'in:' . implode(',', ObservedEvents::TYPES)],
            'language'           => ['nullable', 'string', 'regex:/^[a-z]{2}$/'],
            'below_horizon_ok'   => ['nullable', 'boolean'],
            ...array_fill_keys(self::DETAIL_FLAGS, ['nullable', 'boolean']),
            'equal_brightness'   => ['nullable', 'boolean'],
            'component1_color'   => ['nullable', 'string', 'in:' . implode(',', self::COMPONENT_COLORS)],
            'component2_color'   => ['nullable', 'string', 'in:' . implode(',', self::COMPONENT_COLORS)],
            ...SolarActivity::rules(),
        ];
    }

    /**
     * The schema of the fields of both tools.
     *
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'object'             => $schema->string()->description('The object, as search-objects names it ("M 51", "Jupiter", "Moon", "Copernicus", "C/2023 A3").'),
            'night'              => $schema->string()->format('date')->description('The night of the observation: the date of its evening (Y-m-d). For the Sun the day itself. Or give date.'),
            'date'               => $schema->string()->format('date')->description('Instead of night: the calendar date at the location at the moment itself (Y-m-d), whatever the time. For something seen by day, such as Venus at 10:00, or when the observer gives the date of the morning.'),
            'time'               => $schema->string()->description('The local time at the location (H:i, 24 h); a time before 12:00 is the morning after the evening of night, but not for the Sun or with date.'),
            'description'        => $schema->string()->description('What the observer saw, in their own words (plain text; blank lines separate paragraphs).'),
            'location_id'        => $schema->integer()->description('One of the observer\'s locations (get-my-profile).'),
            'instrument_id'      => $schema->integer()->description('One of the observer\'s instruments (get-my-profile).'),
            'eyepiece_id'        => $schema->integer()->description('One of the observer\'s eyepieces (list-my-instrument-sets).'),
            'lens_id'            => $schema->integer()->description('One of the observer\'s lenses (Barlow, reducer).'),
            'filter_id'          => $schema->integer()->description('One of the observer\'s filters.'),
            'magnification'      => $schema->number()->description('The magnification used.'),
            'visibility'         => $schema->integer()->min(1)->max(7)->description('Deep-sky objects only: 1 very simple, prominent object; 2 easily perceptible with direct vision; 3 perceptible with direct vision; 4 averted vision required; 5 barely perceptible with averted vision; 6 perception very questionable; 7 definitely not seen. A double star (get-object type DS) has a scale of its own: 1 the pair was resolved, 2 it appeared as an 8 (elongated, not split), 3 it was not resolved.'),
            'seeing'             => $schema->integer()->min(1)->max(5)->description('1 excellent, 2 good, 3 moderate, 4 poor, 5 bad.'),
            'transparency'       => $schema->integer()->min(1)->max(5)->description('1 prime, 2 good, 3 typical, 4 poor, 5 awful.'),
            'sqm'                => $schema->number()->description('The SQM reading of the sky (mag/arcsec²).'),
            'limiting_magnitude' => $schema->number()->description('The naked-eye limiting magnitude.'),
            'class'              => $schema->string()->enum(Observation::OBSERVER_CLASSES)->description('The observer\'s own grade: A top observation, B good, C a record that the object was seen.'),
            'event'              => $schema->string()->enum(ObservedEvents::TYPES)->description('The event the observation is of: solar_eclipse, mercury_transit or venus_transit (object Sun), lunar_eclipse (Moon), lunar_occultation (the Moon covers something: Moon or the planet), moon_transit, shadow_transit, moon_eclipse or moon_occultation (Jupiter, Saturn or the moon itself).'),
            'language'           => $schema->string()->description('The language of the description, two letters ("en", "nl").'),
            'below_horizon_ok'   => $schema->boolean()->description('Save it although the object was below the horizon then, only after the observer confirmed the night, time and location.'),
            'stellar'            => $schema->boolean()->description('Deep-sky: the object looked stellar.'),
            'extended'           => $schema->boolean()->description('Deep-sky: the object looked extended.'),
            'resolved'           => $schema->boolean()->description('Deep-sky: the object was resolved into stars.'),
            'mottled'            => $schema->boolean()->description('Deep-sky: the object looked mottled.'),
            'unusual_shape'      => $schema->boolean()->description('Deep-sky: the object had an unusual shape.'),
            'nice_field'         => $schema->boolean()->description('Deep-sky: a nice field.'),
            'equal_brightness'   => $schema->boolean()->description('Double stars only: both components looked equally bright.'),
            'component1_color'   => $schema->string()->enum(array_values(self::COMPONENT_COLORS))->description('Double stars only: the colour of the primary (brighter) component.'),
            'component2_color'   => $schema->string()->enum(array_values(self::COMPONENT_COLORS))->description('Double stars only: the colour of the companion.'),
            'sunspot_groups'     => $schema->integer()->min(0)->description('The Sun only: the number of sunspot groups counted; 0 for a Sun without spots. Only what the observer gives, never an estimate from their description.'),
            'sunspots'           => $schema->integer()->min(0)->description('The Sun only: the number of sunspots counted. A single spot is one group and one spot.'),
            'wolf_number'        => $schema->number()->min(0)->description('The Sun only: the Wolf number. Calculated (10 x groups + spots) when both counts are given, so only for an observer who has the number alone.'),
            'beck_number'        => $schema->number()->min(0)->description('The Sun only: the Beck number the observer determined. The numbers can not be converted into each other.'),
            'cv_number'          => $schema->number()->min(0)->description('The Sun only: the classification value (CV) of the McIntosh classes.'),
            'sn_number'          => $schema->number()->min(0)->description('The Sun only: the Pettis sunspot number (SN).'),
            'is_number'          => $schema->number()->min(0)->description('The Sun only: the Inter-Sol number (IS).'),
        ];
    }

    /** Why the object can't have the event, or null. */
    public static function eventError(?string $event, array $target): ?string
    {
        if ($event === null || ObservedEvents::valid($event, $target['table'], $target['key']) !== null) {
            return null;
        }
        $types = ObservedEvents::typesFor($target['table'], $target['key']);

        return "An observation of {$target['name']} can't be of the event {$event}" . ($types === [] ? '.' : ', only of: ' . implode(', ', $types) . '.');
    }

    /**
     * The eyepiece, lens and filter of the given ids, which must be the
     * observer's own: their ids by key, or the error.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, int>|string
     */
    public static function equipment(User $user, array $validated): array|string
    {
        $owned = [];
        foreach (['eyepiece_id' => Eyepiece::class, 'lens_id' => Lens::class, 'filter_id' => Filter::class] as $key => $model) {
            if (empty($validated[$key])) {
                continue;
            }
            if (! $model::query()->where('user_id', $user->id)->whereKey($validated[$key])->exists()) {
                return 'No ' . str_replace('_id', '', $key) . ' of the observer with that id. list-my-instrument-sets lists the equipment.';
            }
            $owned[$key] = (int) $validated[$key];
        }

        return $owned;
    }

    /**
     * The target of an object name as stored on an observation (type, table,
     * key, name), or the error.
     *
     * @return array{type: string, table: string, key: string, name: string}|string
     */
    public static function target(CsvObservationImporter $importer, string $name): array|string
    {
        $name                             = trim($name);
        [$table, $key, $type, $canonical] = $importer->resolveObject(StruveSigmaNames::designation($name) ?? $name);

        return $table === null
            ? "DeepskyLog does not know the object '{$name}'. Use search-objects to find its name."
            : ['type' => $type, 'table' => $table, 'key' => $key, 'name' => $canonical];
    }

    /**
     * The moment of a night (its evening date) and a local time at the
     * location, a time before noon the morning after ($byDay: of a calendar
     * day): the local date and the UT date and time that are stored, or the
     * error of a moment to come.
     *
     * @return array{local_date: string, time: ?string, observed_on: string, observed_time: ?string}|string
     */
    public static function moment(string $night, ?string $time, ?Location $location, bool $byDay = false): array|string
    {
        $localDate = $night;
        if (! $byDay && $time !== null && $time < '12:00') {
            $localDate = Carbon::parse($localDate)->addDay()->toDateString();
        }
        $timezone = in_array($location?->timezone, \DateTimeZone::listIdentifiers(), true) ? $location->timezone : 'UTC';
        if (Carbon::parse($localDate . ' ' . ($time ?? '00:00'), $timezone)->isAfter(now()->addHour())) {
            return 'That moment is in the future. Give the night (the evening date; for the Sun the day) and the local time of the observation.';
        }
        [$observedOn, $observedTime] = Observation::utcFromLocal($localDate, $time, $location?->timezone);

        return ['local_date' => $localDate, 'time' => $time, 'observed_on' => $observedOn, 'observed_time' => $observedTime];
    }

    /**
     * The night (evening date) and local time (H:i, null when unknown) of a
     * stored observation at its location; of the Sun, a halo by day, or with $byDay, its
     * local date.
     *
     * @return array{night: ?string, time: ?string}
     */
    public static function nightOf(Observation $observation, ?Location $location, ?bool $byDay = null): array
    {
        $local = $observation->localObservedAt($location);
        if ($local === null) {
            return ['night' => $observation->localDate($location), 'time' => null];
        }
        $time = $local->format('H:i');
        $byDay ??= Observation::morningIsOfTheDay($observation->target_table, $observation->target_key, $local->hour);

        return ['night' => (! $byDay && $time < '12:00' ? $local->copy()->subDay() : $local)->format('Y-m-d'), 'time' => $time];
    }

    /**
     * Why the target was below the horizon at the moment, or null when it
     * was not (or it cannot be told).
     *
     * @param  array{type: string, table: string, key: string, name: string}  $target
     * @param  array{local_date: string, time: ?string, observed_on: string, observed_time: ?string}  $moment
     */
    public static function belowHorizon(array $target, ?Location $location, array $moment): ?string
    {
        $altitude = TargetAltitude::forObservation($target, $location, $moment['observed_on'], $moment['observed_time']);
        if ($altitude === null || $altitude >= -TargetAltitude::TOLERANCE) {
            return null;
        }

        return $moment['observed_time'] !== null
            ? sprintf('%s was %.1f° below the horizon of %s at %s %s local time.', $target['name'], abs($altitude), McpData::plain($location->name), $moment['local_date'], $moment['time'])
            : sprintf('%s does not rise above the horizon of %s on %s.', $target['name'], McpData::plain($location->name), $moment['local_date']);
    }

    /**
     * The plain text of a description as the HTML the observation form
     * stores: a paragraph per blank line, line breaks kept.
     */
    public static function html(string $text): string
    {
        $paragraphs = preg_split('/\R\s*\R/u', str_replace("\r", '', $text)) ?: [$text];

        return implode('', array_map(
            fn ($paragraph) => '<p>' . nl2br(e(trim($paragraph)), false) . '</p>',
            array_filter($paragraphs, fn ($paragraph) => trim($paragraph) !== ''),
        ));
    }

    /**
     * The object type (objects.type) of a deep-sky target, null for the
     * other kinds.
     *
     * @param  array{type: string, table: string, key: string, name: string}  $target
     */
    public static function objectType(array $target): ?string
    {
        if ($target['type'] !== Observation::TYPE_DEEPSKY) {
            return null;
        }
        $type = DB::table('objects')->where('name', $target['key'])->value('type');

        return $type !== null ? strtoupper(trim((string) $type)) : null;
    }

    /**
     * Why a visibility does not fit the object (a double star has only 1 to
     * 3), or null when it fits.
     */
    public static function visibilityError(?string $objectType, mixed $visibility): ?string
    {
        if ($objectType === self::DOUBLE_STAR_TYPE && $visibility !== null && (int) $visibility > self::DOUBLE_STAR_VISIBILITY_MAX) {
            return 'A double star has a visibility scale of its own: 1 the pair was resolved, 2 it appeared as an 8, 3 it was not resolved.';
        }

        return null;
    }

    /**
     * The detail columns of the double star fields given (equal_brightness,
     * component1, component2).
     *
     * @param  array<string, mixed>  $given
     * @return array<string, int|null>
     */
    public static function doubleStarDetails(array $given): array
    {
        $details = [];
        if (isset($given['equal_brightness'])) {
            $details['equal_brightness'] = $given['equal_brightness'] ? 1 : 0;
        }
        foreach (['component1' => 'component1_color', 'component2' => 'component2_color'] as $column => $key) {
            if (isset($given[$key])) {
                $details[$column] = array_search($given[$key], self::COMPONENT_COLORS, true) ?: null;
            }
        }

        return $details;
    }

    /**
     * The observer's language for a description, two letters.
     */
    public static function language(User $user): string
    {
        return strtolower(substr((string) ($user->observationlanguage ?: ($user->language ?: 'en')), 0, 2));
    }

    /**
     * Write the given values of the detail row of a deep-sky or comet
     * observation, creating it when missing. The others have none: they keep
     * their magnification on the observation (Observation::magnificationTable()).
     *
     * @param  array<string, mixed>  $values  visibility, magnification and DETAIL_FLAGS
     */
    public static function writeDetails(Observation $observation, array $values): void
    {
        if ($observation->target_type === Observation::TYPE_DEEPSKY) {
            DB::table('deepsky_observation_details')->updateOrInsert(['observation_id' => $observation->id], $values);
        } elseif ($observation->target_type === Observation::TYPE_COMET) {
            DB::table('comet_observation_details')->updateOrInsert(
                ['observation_id' => $observation->id],
                array_intersect_key($values, ['magnification' => true]),
            );
        }
    }

    /**
     * The warnings for values that do not apply to the kind of observation.
     *
     * @param  array<string, mixed>  $validated
     * @return list<string>
     */
    public static function notApplying(string $type, ?string $objectType, array $validated, bool $isSun): array
    {
        $warnings = [];
        $given    = fn (array $keys) => array_keys(array_filter(array_intersect_key($validated, array_flip($keys)), fn ($value) => $value !== null));
        if ($type !== Observation::TYPE_DEEPSKY && $given(['visibility', ...self::DETAIL_FLAGS]) !== []) {
            $warnings[] = implode(', ', $given(['visibility', ...self::DETAIL_FLAGS])) . ' only apply to deep-sky observations and were left out.';
        }
        if ($objectType !== self::DOUBLE_STAR_TYPE && $given(self::DOUBLE_STAR_FIELDS) !== []) {
            $warnings[] = implode(', ', $given(self::DOUBLE_STAR_FIELDS)) . ' only apply to double stars and were left out.';
        }

        if (! $isSun && $given(SolarActivity::FIELDS) !== []) {
            $warnings[] = implode(', ', $given(SolarActivity::FIELDS)) . ' only apply to the Sun and were left out.';
        }

        return $warnings;
    }

    /**
     * The validation rules of a new observation.
     *
     * @return array<string, list<string>>
     */
    public static function createRules(): array
    {
        return [
            ...self::rules(),
            'object'      => ['required', 'string', 'max:100'],
            'night'       => ['nullable', 'date_format:Y-m-d', 'required_without:date', 'prohibits:date'],
            'description' => ['required', 'string', 'max:' . self::MAX_DESCRIPTION],
        ];
    }

    /**
     * Save a new observation of the observer, as the observation form does:
     * what was saved, or why it was refused. The caller clears the response
     * cache afterwards, as the detail rows are written without model events.
     *
     * @param  array<string, mixed>  $validated  valid by createRules()
     * @return array<string, mixed>|string
     */
    public static function create(User $user, array $validated, CsvObservationImporter $importer): array|string
    {
        $description = trim($validated['description']);
        if ($description === '') {
            return 'The description is empty: write down what the observer saw.';
        }

        $target = self::target($importer, $validated['object']);
        if (is_string($target)) {
            return $target;
        }
        // A halo or rainbow is seen without an instrument, unless they name one
        $isPhenomenon = $target['type'] === Observation::TYPE_ATMOSPHERIC;

        // The observer's own equipment and location only
        $instrument = $isPhenomenon && empty($validated['instrument_id']) ? null : McpData::instrument($user, $validated['instrument_id'] ?? null);
        if ($instrument === null && (! $isPhenomenon || ! empty($validated['instrument_id']))) {
            return (empty($validated['instrument_id'])
                ? 'The observer has no standard telescope: give instrument_id (get-my-profile lists the instruments). For the naked eye, they add an instrument of the type Naked Eye on the site.'
                : 'No instrument of the observer with that id. get-my-profile lists the instruments.');
        }
        $location = McpData::location($user, $validated['location_id'] ?? null);
        if ($location === null && ! empty($validated['location_id'])) {
            return 'No location of the observer with that id. get-my-profile lists the locations.';
        }
        $owned = self::equipment($user, $validated);
        if (is_string($owned)) {
            return $owned;
        }
        // As the form: the lens always used with the telescope
        $owned['lens_id'] ??= $instrument?->lens_id ? (int) $instrument->lens_id : null;

        $objectType = self::objectType($target);
        if (($error = self::visibilityError($objectType, $validated['visibility'] ?? null)) !== null) {
            return $error;
        }
        if (($error = self::eventError($validated['event'] ?? null, $target)) !== null) {
            return $error;
        }
        $isSun = SolarActivity::appliesTo($target['table'], $target['key']);
        if ($isSun && ($contradiction = SolarActivity::contradiction($validated)) !== null) {
            return $contradiction[1];
        }
        // The Sun is observed by day: its night is the day itself
        $byDay  = isset($validated['date'])
            || Observation::morningIsOfTheDay($target['table'], $target['key'], (int) substr($validated['time'] ?? '00', 0, 2));
        $moment = self::moment($validated['date'] ?? $validated['night'], $validated['time'] ?? null, $location, $byDay);
        if (is_string($moment)) {
            return $moment;
        }

        $warnings = [];
        $reason   = self::belowHorizon($target, $location, $moment);
        if ($reason !== null) {
            if (empty($validated['below_horizon_ok'])) {
                return $reason . ' Check the night, the local time and the location with the observer; set below_horizon_ok only when they confirm it is right.';
            }
            $warnings[] = $reason . ' Saved as the observer confirmed.';
        }

        $existing = $importer->findExistingObservation($target['type'], $target['key'], $moment['observed_on'], $moment['observed_time'], $instrument ? (int) $instrument->id : null);
        if ($existing !== null) {
            return "The observer already has an observation of {$target['name']} at that moment with that instrument (id {$existing->id}, " . $existing->detailUrl($user->slug) . '). It was not changed: update-observation changes it.';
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
                'language'           => $validated['language'] ?? self::language($user),
                'description'        => self::html($description),
                'seeing'             => $validated['seeing']       ?? null,
                'transparency'       => $validated['transparency'] ?? null,
                'sqm'                => isset($validated['sqm']) ? round((float) $validated['sqm'], 2) : null,
                'limiting_magnitude' => isset($validated['limiting_magnitude']) ? round((float) $validated['limiting_magnitude'], 2) : null,
                'observer_class'     => $validated['class'] ?? null,
                'observed_event'     => $validated['event'] ?? null,
                'magnification'      => Observation::magnificationTable($target['type']) === 'observations' ? $magnification : null,
                'has_drawing'        => false,
            ]);
            self::writeDetails($observation, [
                'visibility'    => $validated['visibility'] ?? null,
                'magnification' => $magnification,
                ...array_map(fn ($flag) => empty($validated[$flag]) ? 0 : 1, array_combine(self::DETAIL_FLAGS, self::DETAIL_FLAGS)),
                ...($objectType === self::DOUBLE_STAR_TYPE ? self::doubleStarDetails($validated) : []),
            ]);
            if ($isSun) {
                SolarActivity::saveFor((int) $observation->id, $validated);
            }

            return $observation;
        });

        $warnings = [...$warnings, ...self::notApplying($target['type'], $objectType, $validated, $isSun)];

        return array_filter([
            'id'            => $observation->id,
            'url'           => $observation->detailUrl($user->slug),
            'object'        => $target['name'],
            'kind'          => $target['type'],
            'night'         => self::nightOf($observation, $location)['night'],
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
        ], fn ($value) => $value !== null);
    }
}

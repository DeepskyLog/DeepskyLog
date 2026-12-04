<?php

namespace App\Mcp\Support;

use App\Models\Eyepiece;
use App\Models\Filter;
use App\Models\Lens;
use App\Models\Location;
use App\Models\Observation;
use App\Models\User;
use App\Services\Import\CsvObservationImporter;
use App\Services\Observations\TargetAltitude;
use App\Services\StruveSigmaNames;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/**
 * What the tools that log and edit observations (CreateObservation,
 * UpdateObservation) share: the fields, the observer's own equipment, the
 * object, the moment from the night and the local time, the horizon check,
 * the description and the detail rows, as the observation form has them.
 */
class McpObservations
{
    /** as the CSV import and the eyepiece's Quick note */
    public const MAX_DESCRIPTION = 10000;

    /** the yes/no details of a deep-sky observation */
    public const DETAIL_FLAGS = ['stellar', 'extended', 'resolved', 'mottled', 'unusual_shape', 'nice_field'];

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
            'language'           => ['nullable', 'string', 'regex:/^[a-z]{2}$/'],
            'below_horizon_ok'   => ['nullable', 'boolean'],
            ...array_fill_keys(self::DETAIL_FLAGS, ['nullable', 'boolean']),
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
            'night'              => $schema->string()->format('date')->description('The night of the observation: the date of its evening (Y-m-d).'),
            'time'               => $schema->string()->description('The local time at the location (H:i, 24 h); a time before 12:00 is the morning after the evening of night.'),
            'description'        => $schema->string()->description('What the observer saw, in their own words (plain text; blank lines separate paragraphs).'),
            'location_id'        => $schema->integer()->description('One of the observer\'s locations (get-my-profile).'),
            'instrument_id'      => $schema->integer()->description('One of the observer\'s instruments (get-my-profile).'),
            'eyepiece_id'        => $schema->integer()->description('One of the observer\'s eyepieces (list-my-instrument-sets).'),
            'lens_id'            => $schema->integer()->description('One of the observer\'s lenses (Barlow, reducer).'),
            'filter_id'          => $schema->integer()->description('One of the observer\'s filters.'),
            'magnification'      => $schema->number()->description('The magnification used.'),
            'visibility'         => $schema->integer()->min(1)->max(7)->description('Deep-sky objects only: 1 very simple, prominent object; 2 easily perceptible with direct vision; 3 perceptible with direct vision; 4 averted vision required; 5 barely perceptible with averted vision; 6 perception very questionable; 7 definitely not seen.'),
            'seeing'             => $schema->integer()->min(1)->max(5)->description('1 excellent, 2 good, 3 moderate, 4 poor, 5 bad.'),
            'transparency'       => $schema->integer()->min(1)->max(5)->description('1 prime, 2 good, 3 typical, 4 poor, 5 awful.'),
            'sqm'                => $schema->number()->description('The SQM reading of the sky (mag/arcsec²).'),
            'limiting_magnitude' => $schema->number()->description('The naked-eye limiting magnitude.'),
            'class'              => $schema->string()->enum(Observation::OBSERVER_CLASSES)->description('The observer\'s own grade: A top observation, B good, C a record that the object was seen.'),
            'language'           => $schema->string()->description('The language of the description, two letters ("en", "nl").'),
            'below_horizon_ok'   => $schema->boolean()->description('Save it although the object was below the horizon then, only after the observer confirmed the night, time and location.'),
            'stellar'            => $schema->boolean()->description('Deep-sky: the object looked stellar.'),
            'extended'           => $schema->boolean()->description('Deep-sky: the object looked extended.'),
            'resolved'           => $schema->boolean()->description('Deep-sky: the object was resolved into stars.'),
            'mottled'            => $schema->boolean()->description('Deep-sky: the object looked mottled.'),
            'unusual_shape'      => $schema->boolean()->description('Deep-sky: the object had an unusual shape.'),
            'nice_field'         => $schema->boolean()->description('Deep-sky: a nice field.'),
        ];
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
     * location, a time before noon the morning after: the local date and the
     * UT date and time that are stored, or the error of a moment to come.
     *
     * @return array{local_date: string, time: ?string, observed_on: string, observed_time: ?string}|string
     */
    public static function moment(string $night, ?string $time, ?Location $location): array|string
    {
        $localDate = $night;
        if ($time !== null && $time < '12:00') {
            $localDate = Carbon::parse($localDate)->addDay()->toDateString();
        }
        $timezone = in_array($location?->timezone, \DateTimeZone::listIdentifiers(), true) ? $location->timezone : 'UTC';
        if (Carbon::parse($localDate . ' ' . ($time ?? '00:00'), $timezone)->isAfter(now()->addHour())) {
            return 'That moment is in the future. Give the night (the evening date) and the local time of the observation.';
        }
        [$observedOn, $observedTime] = Observation::utcFromLocal($localDate, $time, $location?->timezone);

        return ['local_date' => $localDate, 'time' => $time, 'observed_on' => $observedOn, 'observed_time' => $observedTime];
    }

    /**
     * The night (evening date) and local time (H:i, null when unknown) of a
     * stored observation at its location.
     *
     * @return array{night: ?string, time: ?string}
     */
    public static function nightOf(Observation $observation, ?Location $location): array
    {
        $local = $observation->localObservedAt($location);
        if ($local === null) {
            return ['night' => $observation->localDate($location), 'time' => null];
        }
        $time = $local->format('H:i');

        return ['night' => ($time < '12:00' ? $local->copy()->subDay() : $local)->format('Y-m-d'), 'time' => $time];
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
    public static function notApplying(string $type, array $validated): array
    {
        $warnings = [];
        if ($type !== Observation::TYPE_DEEPSKY) {
            $given = array_keys(array_filter(array_intersect_key($validated, array_flip(['visibility', ...self::DETAIL_FLAGS])), fn ($value) => $value !== null));
            if ($given !== []) {
                $warnings[] = implode(', ', $given) . ' only apply to deep-sky observations and were left out.';
            }
        }

        return $warnings;
    }
}

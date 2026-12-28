<?php

namespace App\Mcp\Support;

use App\Models\Country;
use App\Models\Location;
use App\Models\Observation;
use App\Models\StarParty;
use App\Models\User;
use App\Services\LocationLookup;
use App\Services\TripPlanner;
use App\Support\Timezones;
use deepskylog\AstronomyLibrary\Magnitude;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * What create-location and update-location share: the fields, the sky as the
 * location form stores it, the lookup of what is not given and the check for
 * a location the observer already has.
 */
class McpLocations
{
    /** Another location of the observer this near is probably the same one. */
    public const NEAR_KM = 1.0;

    /** The SQM a location can have (the form's rule). */
    private const SQM_RANGE = [15.0, 22.0];

    /** The value of the sky columns without a value. */
    private const NO_SKY = -999;

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'elevation'          => ['nullable', 'numeric', 'between:-500,9000'],
            'country'            => ['nullable', 'string', 'max:100'],
            'timezone'           => ['nullable', 'string', 'max:64'],
            'sqm'                => ['nullable', 'numeric', 'between:' . implode(',', self::SQM_RANGE)],
            'limiting_magnitude' => ['nullable', 'numeric', 'between:0,8'],
            'bortle'             => ['nullable', 'integer', 'between:1,9'],
            'description'        => ['nullable', 'string', 'max:20000'],
            'hidden'             => ['nullable', 'boolean'],
            'standard'           => ['nullable', 'boolean'],
            'another_ok'         => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'name'               => $schema->string()->description('The name of the location, as the observer calls it.'),
            'latitude'           => $schema->number()->description('Decimal degrees, north positive.'),
            'longitude'          => $schema->number()->description('Decimal degrees, east positive (west is negative).'),
            'elevation'          => $schema->number()->description('Metres above sea level. Looked up when left out.'),
            'country'            => $schema->string()->description('English name or ISO code. Looked up when left out.'),
            'timezone'           => $schema->string()->description('IANA name, such as Europe/Brussels. Looked up when left out.'),
            'sqm'                => $schema->number()->description('Sky brightness in mag/arcsec², 15 to 22. The limiting magnitude follows from it unless given too. Only a value the observer gave or agreed to.'),
            'limiting_magnitude' => $schema->number()->description('Naked-eye limiting magnitude as the observer sees it. The SQM follows from it unless given too.'),
            'bortle'             => $schema->integer()->description('Bortle class, 1 to 9, only without sqm and limiting_magnitude, which follow from it.'),
            'description'        => $schema->string()->description('Plain text; a blank line starts a new paragraph. Replaces the old description.'),
            'hidden'             => $schema->boolean()->description('Hide the position and details from other observers. Without it everybody can see them: ask for a location at home.'),
            'standard'           => $schema->boolean()->description('true makes it the observer\'s standard location, which the planning uses and the contrast reserves are calculated for.'),
            'another_ok'         => $schema->boolean()->description('Save it although the observer has a location with the same name or within ' . self::NEAR_KM . ' km; only after asking.'),
        ];
    }

    /** The name as stored, or null when nothing is left of it. */
    public static function name(string $name): ?string
    {
        $name = trim(strip_tags($name));

        return $name === '' ? null : $name;
    }

    /**
     * The sky columns for the values given, as the location form fills them
     * in: the values not given follow from the other one, and the limiting
     * magnitude is stored without the observer's fstOffset. Nothing when no
     * value is given, the reason when they can't be stored.
     *
     * @param  array<string, mixed>  $given
     * @return array{skyBackground?: float, limitingMagnitude?: float}|string
     */
    public static function sky(array $given, User $user): array|string
    {
        $offset = (float) ($user->fstOffset ?? 0);
        $sqm    = isset($given['sqm']) ? (float) $given['sqm'] : null;
        $nelm   = isset($given['limiting_magnitude']) ? (float) $given['limiting_magnitude'] : null;
        if (isset($given['bortle'])) {
            if ($sqm !== null || $nelm !== null) {
                return 'Give the Bortle class only without sqm and limiting_magnitude.';
            }
            $sqm  = round(Magnitude::bortleToSqm((int) $given['bortle']), 2);
            $nelm = round(Magnitude::bortleToNelm((int) $given['bortle'], $offset), 1);
        }
        if ($sqm === null && $nelm === null) {
            return [];
        }
        $sqm ??= max(self::SQM_RANGE[0], min(self::SQM_RANGE[1], round(Magnitude::nelmToSqm($nelm, $offset), 2)));
        $nelm ??= round(Magnitude::sqmToNelm($sqm, $offset), 1);

        return ['skyBackground' => $sqm, 'limitingMagnitude' => round($nelm + $offset, 2)];
    }

    /**
     * @return array{skyBackground: float, limitingMagnitude: float}
     */
    public static function noSky(): array
    {
        return ['skyBackground' => self::NO_SKY, 'limitingMagnitude' => self::NO_SKY];
    }

    /**
     * The elevation, country and time zone of a place: those given, else
     * looked up. The reason when a given one is not known; not_found names
     * what the lookup did not give.
     *
     * @param  array<string, mixed>  $given
     * @param  bool  $lookup  false only takes what is given
     * @return array{columns: array<string, mixed>, not_found: list<string>}|string
     */
    public static function place(array $given, float $latitude, float $longitude, bool $lookup): array|string
    {
        $columns  = [];
        $notFound = [];

        if (isset($given['country'])) {
            $country = trim($given['country']);
            $country = (strlen($country) === 2 ? Country::nameForCode($country) : null) ?? $country;
            if (Country::codeFor($country) === null) {
                return "DeepskyLog does not know the country {$given['country']}. Give its English name or ISO code.";
            }
            $columns['country'] = Country::canonicalName($country);
        }
        if (isset($given['timezone'])) {
            if (! Timezones::isIdentifier($given['timezone'])) {
                return "{$given['timezone']} is not a time zone. Give an IANA name, such as Europe/Brussels.";
            }
            $columns['timezone'] = trim($given['timezone']);
        }
        if (isset($given['elevation'])) {
            $columns['elevation'] = (int) round((float) $given['elevation']);
        }
        if (! $lookup) {
            return ['columns' => $columns, 'not_found' => []];
        }

        if (! isset($columns['elevation'])) {
            $elevation            = LocationLookup::elevation($latitude, $longitude);
            $columns['elevation'] = (int) round($elevation ?? 0);
            if ($elevation === null) {
                $notFound[] = 'elevation';
            }
        }
        if (! isset($columns['country'])) {
            $country            = LocationLookup::country($latitude, $longitude);
            $known              = $country !== null && Country::codeFor($country) !== null;
            $columns['country'] = $known ? Country::canonicalName($country) : 'Unknown';
            if (! $known) {
                $notFound[] = 'country';
            }
        }
        if (! isset($columns['timezone'])) {
            $timezone            = LocationLookup::timezone($latitude, $longitude);
            $columns['timezone'] = $timezone ?? TripPlanner::guessTimezone($latitude, $longitude);
            if ($timezone === null) {
                $notFound[] = 'timezone';
            }
        }

        return ['columns' => $columns, 'not_found' => $notFound];
    }

    /**
     * Why the location is probably one the observer already has, or null.
     */
    public static function alreadyThere(User $user, string $name, float $latitude, float $longitude, ?int $except = null): ?string
    {
        foreach (Location::query()->where('user_id', $user->id)->when($except, fn ($query) => $query->whereKeyNot($except))->orderBy('id')->get() as $location) {
            $other = McpData::plain($location->name);
            $km    = $location->hasValidCoordinates() ? StarParty::distanceKm($latitude, $longitude, (float) $location->latitude, (float) $location->longitude) : null;
            if (mb_strtolower($other) === mb_strtolower($name) || ($km !== null && $km <= self::NEAR_KM)) {
                return "The observer already has the location {$other} (id {$location->id}" . ($km !== null ? ', ' . round($km, 1) . ' km away' : '')
                    . '). Ask whether to use or change that one (update-location), or save this one with another_ok.';
            }
        }

        return null;
    }

    /** The observations made at a location. */
    public static function observations(Location $location): int
    {
        return Observation::query()->where('location_id', $location->id)->count();
    }

    public static function makeStandard(Location $location, User $user): void
    {
        $user->forceFill(['stdlocation' => $location->id])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(Location $location, User $user): array
    {
        return McpData::locationRow($location, $user) + [
            'hidden'      => (bool) $location->getAttribute('hidden'),
            'description' => McpData::text($location->description),
            'url'         => route('location.show', [$user->slug, $location->slug]),
        ];
    }

    /**
     * What the observer should check of a location that was saved.
     *
     * @param  list<string>  $notFound
     * @return array{warnings?: list<string>}
     */
    public static function warnings(Location $location, array $notFound): array
    {
        $warnings = [];
        foreach ($notFound as $field) {
            $warnings[] = match ($field) {
                'elevation' => 'The elevation could not be looked up and is stored as 0 m.',
                'country'   => 'The country could not be looked up and is stored as Unknown.',
                default     => "The time zone could not be looked up; {$location->timezone} is a guess to check with the observer.",
            };
        }
        if ($location->getSqm() === null) {
            $warnings[] = 'The location has no sky brightness, so DeepskyLog can\'t calculate contrast reserves for it: ask the observer for the SQM, limiting magnitude or Bortle class.';
        }

        return $warnings === [] ? [] : ['warnings' => $warnings];
    }
}

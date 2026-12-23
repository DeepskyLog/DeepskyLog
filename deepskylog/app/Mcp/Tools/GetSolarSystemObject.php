<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\Location;
use App\Models\User;
use App\Services\AsteroidCoordinates;
use App\Services\CometCoordinates;
use App\Services\ListTargetPositions;
use App\Services\LocalHorizon;
use App\Services\Moon\LunarTerminator;
use App\Services\News\SkyPositions;
use App\Services\Planets\MarsFeatures;
use App\Services\Planets\MarsVenus;
use App\Services\Planets\PlanetDisk;
use App\Services\Planets\PlanetMoonEvents;
use App\Services\TonightsBest;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use deepskylog\AstronomyLibrary\Coordinates\EquatorialCoordinates;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The Moon, a planet, a planet\'s moon, a comet, an asteroid or a lunar feature in one night from one of the observer\'s locations: when it is high in a dark enough sky (local time), its highest moment, constellation and magnitude, and what there is to see: for the Moon its phase and the features at the terminator; for Jupiter and Saturn the transits, shadows and eclipses of the moons and the Great Red Spot; for Mars and Venus the disk, season and next opposition or elongation; for a comet its perihelion; for a lunar feature the coming nights with good light. With the observer\'s own observations of it.')]
#[IsReadOnly]
class GetSolarSystemObject extends Tool
{
    /** The search_index tables this tool covers, in the order a name is looked up. */
    private const TABLES = ['planets', 'moons', 'cometobjects', 'asteroids', 'lunar_features'];

    /** Seconds between two samples of the altitude. */
    private const STEP = 600;

    /**
     * Degrees: the lowest altitude an object counts as well placed at and the
     * highest the Sun may stand, as on the pages of the planets; Mercury is
     * never high in a dark sky, and the faint ones need a dark one.
     */
    private const LIMITS = [
        'mercury' => [5.0, -4.0],
        'venus'   => [MarsVenus::MIN_ALTITUDE, MarsVenus::SUN_ALTITUDE['venus']],
        'mars'    => [MarsVenus::MIN_ALTITUDE, MarsVenus::SUN_ALTITUDE['mars']],
        'jupiter' => [PlanetMoonEvents::MIN_ALTITUDE, PlanetMoonEvents::SUN_ALTITUDE],
        'saturn'  => [PlanetMoonEvents::MIN_ALTITUDE, PlanetMoonEvents::SUN_ALTITUDE],
        'faint'   => [10.0, -12.0],
    ];

    private const LUNAR_FEATURES = 12;

    private const FEATURE_NIGHTS = 30;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'name'        => ['required', 'string', 'max:100'],
            'night'       => ['nullable', 'date_format:Y-m-d'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $user     = $request->user();
        $location = McpData::location($user, $validated['location_id'] ?? null);
        if ($location === null || ! $location->hasValidCoordinates()) {
            return Response::error(match (true) {
                $location !== null               => 'The location has no valid coordinates.',
                isset($validated['location_id']) => 'That location is not one of the observer\'s. get-my-profile lists their locations.',
                default                          => 'The observer has no standard location; pass location_id.',
            });
        }

        $name    = trim($validated['name']);
        $matches = $this->find($name);
        if (count($matches) !== 1) {
            return Response::error($matches === []
                ? "No planet, moon, comet, asteroid or lunar feature called \"{$name}\" in DeepskyLog. Try search-objects; get-object has the deep-sky objects."
                : "\"{$name}\" can be: " . implode('; ', array_column(array_slice($matches, 0, 15), 'name')) . '. Ask for one of them.');
        }
        $row      = $matches[0];
        $timezone = EphemerisDate::timezone($location);
        $night    = $validated['night'] ?? McpData::tonight($location);
        $object   = DB::table($row->source_table)->where('id', (int) $row->source_pk)->first();
        if ($object === null && $row->source_table === 'lunar_features') {
            $object = DB::table('lunar_features')->where('slug', $row->source_pk)->first();
        }
        if ($object === null || in_array($object->slug, ['sun', 'earth'], true)) {
            return Response::error("This tool does not cover \"{$name}\".");
        }

        $isMoon = $row->source_table === 'moons' && $object->slug === 'moon';
        $data   = match (true) {
            $isMoon                                 => $this->moon($location, $night, $timezone),
            $row->source_table === 'lunar_features' => $this->lunarFeature($object, $location, $night, $timezone),
            $row->source_table === 'planets'        => $this->planet(mb_strtolower($object->slug), $object->name, $location, $night, $timezone),
            $row->source_table === 'moons'          => $this->planetMoon($object, $location, $night, $timezone),
            default                                 => $this->smallBody($row, $object, $location, $night, $timezone),
        };

        return Response::structured(array_filter([
            'name'     => McpData::plain($object->name),
            'kind'     => ['planets' => 'planet', 'moons' => 'moon', 'cometobjects' => 'comet', 'asteroids' => 'asteroid', 'lunar_features' => 'lunar feature'][$row->source_table],
            'url'      => McpData::objectUrl($object->slug),
            'night'    => $night,
            'location' => McpData::plain($location->name),
            'timezone' => $timezone,
        ] + $data + ['my_observations' => $this->myObservations($user, $row->source_table, $object)], fn ($value) => $value !== null));
    }

    /**
     * The objects a name can mean: the exact name (a planet before a lunar
     * feature of the same name), else the comets with that designation or
     * discoverer ("12P", "C/2023 A3", "1P/Halley") and "4 Vesta".
     *
     * @return list<object>
     */
    private function find(string $name): array
    {
        // "1P/Halley" and "comet Halley" are not the crater Halley
        $tables = preg_match('#^(comet\s|\d+[PDI]\b|[CPDXAI]/)#iu', $name) ? ['cometobjects'] : self::TABLES;
        $rows   = fn (callable $where) => $where(DB::table('search_index')->whereIn('source_table', $tables))
            ->orderBy('name')->limit(50)->get(['name', 'source_table', 'source_pk'])
            ->unique(fn ($row) => $row->source_table . '|' . $row->source_pk)
            ->sortBy(fn ($row) => array_search($row->source_table, self::TABLES, true))->values()->all();

        $names = [$name, preg_replace('/^the\s+/i', '', $name), preg_replace('/^comet\s+/i', '', $name)];
        if (preg_match('/^\(?\d+\)?\s+(\D.*)$/u', $name, $match)) {
            $names[] = $match[1];
        }
        if (preg_match('#^\d+[PDI]/(.+)$#iu', $name, $match)) {
            $names[] = $match[1];
        }
        $exact = $rows(fn ($query) => $query->whereIn('name', array_values(array_unique($names))));
        if ($exact !== []) {
            return [$exact[0]];
        }

        $comet = addcslashes(preg_replace('/^comet\s+/i', '', $name), '%_\\');
        if (mb_strlen($comet) < 2) {
            return [];
        }
        $starting = $rows(fn ($query) => $query->where('source_table', 'cometobjects')
            ->where(fn ($q) => $q->where('name', 'like', $comet . '/%')->orWhere('name', 'like', $comet . ' %')));

        return $starting !== [] || mb_strlen($comet) < 4
            ? $starting
            : $rows(fn ($query) => $query->where('source_table', 'cometobjects')->where('name', 'like', '%' . $comet . '%'));
    }

    /**
     * @return array<string, mixed>
     */
    private function planet(string $slug, string $name, Location $location, string $night, string $timezone): array
    {
        $visibility = $this->visibility($name, self::LIMITS[$slug] ?? self::LIMITS['faint'], $location, $night, $timezone);
        $at         = $visibility['moment'];
        $time       = fn (int $t) => $this->time($t, $timezone);
        $magnitude  = SkyPositions::planetMagnitude($slug, $at);
        $planet     = SkyPositions::planet($slug, $at);
        $sun        = SkyPositions::sun($at);

        $result = $visibility['result'] + [
            'magnitude'               => $magnitude !== null ? round($magnitude, 1) : null,
            'elongation_from_sun_deg' => (int) round(SkyPositions::separation($sun['lon'], $sun['lat'], $planet['lon'], $planet['lat'])),
            'sky'                     => SkyPositions::wrap180($planet['lon'] - $sun['lon']) >= 0 ? 'east of the Sun (evening sky)' : 'west of the Sun (morning sky)',
        ];

        if (isset(PlanetDisk::SEMIDIAMETER[$slug])) {
            $disk = PlanetDisk::at($slug, $at);
            $result += [
                'diameter_arcsec'     => round($disk['diameter'], 1),
                'illuminated_percent' => (int) round(100 * $disk['illuminated']),
                'ring_tilt_deg'       => $slug === 'saturn' ? round($disk['de'], 1) : null,
            ];
        }

        if ($slug === 'jupiter' || $slug === 'saturn') {
            $result['events'] = $this->moonEvents($slug, null, $location, $night, $timezone);
            $result['page']   = url('/jupiter-saturn') . '?night=' . $night . '&location=' . $location->id;
        }
        if ($slug === 'mars') {
            $result += [
                'season_northern_hemisphere' => MarsFeatures::season($disk['ls']),
                'dust_storm_season'          => MarsFeatures::dustStormSeason($disk['ls']),
                'features_on_the_meridian'   => array_map(
                    fn (array $hour) => ['time' => $time($hour['at']), 'central_meridian_deg' => (int) round($hour['cm']), 'features' => $hour['features']],
                    MarsVenus::meridianHours(MarsVenus::nightAt($location, $night, $timezone))
                ),
            ];
        }
        if ($slug === 'mars' || $slug === 'venus') {
            $result['next_events'] = array_map(
                fn (array $event) => ['kind' => $event['kind'], 'date' => Carbon::createFromTimestamp($event['at'], $timezone)->toDateString()]
                    + array_filter(['diameter_arcsec' => $event['diameter'] ?? null, 'elongation_deg' => $event['elongation'] ?? null, 'magnitude' => isset($event['magnitude']) ? round($event['magnitude'], 1) : null]),
                MarsVenus::events($night)[$slug]
            );
            $result['page'] = url('/mars-venus') . '?night=' . $night . '&location=' . $location->id;
        }

        return $result;
    }

    /**
     * A moon of a planet: where its planet is, and its own events.
     *
     * @return array<string, mixed>
     */
    private function planetMoon(object $moon, Location $location, string $night, string $timezone): array
    {
        $planet = DB::table('planets')->where('id', $moon->planet_id)->first(['name', 'slug']);
        $slug   = mb_strtolower((string) $planet?->slug);
        if ($planet === null || ! isset(TonightsBest::PLANETS[$slug])) {
            return ['note' => 'DeepskyLog has no position for this moon.'];
        }
        $visibility = $this->visibility($planet->name, self::LIMITS[$slug] ?? self::LIMITS['faint'], $location, $night, $timezone);
        $followed   = in_array(mb_strtolower($moon->slug), PlanetMoonEvents::MOONS[$slug] ?? [], true);

        return $visibility['result'] + [
            'planet' => $planet->name,
            'events' => $followed ? $this->moonEvents($slug, mb_strtolower($moon->slug), $location, $night, $timezone) : null,
            'note'   => 'The times and position are those of ' . $planet->name . '.' . ($followed ? '' : ' DeepskyLog does not calculate events of this moon.'),
        ];
    }

    /**
     * What the moons (or one of them) and the Great Red Spot do in the hours
     * the planet can be observed.
     *
     * @return list<array{time: string, event: string}>
     */
    private function moonEvents(string $planet, ?string $moon, Location $location, string $night, string $timezone): array
    {
        $events = array_filter(
            PlanetMoonEvents::nightAt($location, $night, $timezone)['events'],
            fn (array $event) => $event['planet'] === $planet && ($moon === null || $event['moon'] === $moon)
        );

        return array_values(array_map(fn (array $event) => ['time' => $this->time($event['at'], $timezone), 'event' => PlanetMoonEvents::label($event)], $events));
    }

    /**
     * @return array<string, mixed>
     */
    private function moon(Location $location, string $night, string $timezone): array
    {
        $moon      = LunarTerminator::nightAt($location, $night, $timezone);
        $ephemeris = $moon['ephemeris'];

        return $this->moonRow($moon, $timezone) + [
            'constellation'          => $this->constellation($ephemeris['ra'], $ephemeris['dec']),
            'distance_km'            => (int) round($ephemeris['distance']),
            'colongitude_deg'        => round($ephemeris['colongitude'], 1),
            'libration_deg'          => ['longitude' => round($ephemeris['libration_lon'], 1), 'latitude' => round($ephemeris['libration_lat'], 1)],
            'features_at_terminator' => $moon['best'] === null ? [] : array_map(fn (array $feature) => [
                'name'        => $feature['name'],
                'type'        => LunarTerminator::typeLabel($feature['type']),
                'diameter_km' => round($feature['diameter'], 1),
                'light'       => $feature['rising'] ? 'morning' : 'evening',
            ], LunarTerminator::features($ephemeris, self::LUNAR_FEATURES)),
            'page' => url('/moon') . '?night=' . $night . '&location=' . $location->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lunarFeature(object $row, Location $location, string $night, string $timezone): array
    {
        $moon    = LunarTerminator::nightAt($location, $night, $timezone);
        $feature = collect(LunarTerminator::catalogue())->firstWhere('id', (int) $row->id);
        $result  = ['type' => LunarTerminator::typeLabel((string) $row->feature_type), 'moon' => $this->moonRow($moon, $timezone)];
        if ($feature === null) {
            return $result + ['note' => 'DeepskyLog has no position or size for this feature.'];
        }
        $placement = LunarTerminator::placement($moon['ephemeris'], $feature);

        return $result + [
            'diameter_km'      => round($feature['diameter'], 1),
            'lunar_latitude'   => round($feature['lat'], 1),
            'lunar_longitude'  => round($feature['lon'], 1),
            'sun_altitude_deg' => round($placement['sun_altitude'], 1),
            'well_lit_tonight' => $moon['best'] !== null && $placement['well_placed'],
            'nights_well_lit'  => array_map(fn (array $entry) => [
                'night'            => $entry['night'],
                'best_time'        => $this->time($entry['best'], $timezone),
                'moon_altitude'    => (int) round($entry['best_altitude']),
                'sun_altitude_deg' => round($entry['sun_altitude'], 1),
                'light'            => $entry['rising'] ? 'morning' : 'evening',
            ], LunarTerminator::nightsFor($feature, $location, $night, $timezone, self::FEATURE_NIGHTS)),
        ];
    }

    /**
     * @param  array<string, mixed>  $moon  LunarTerminator::night()
     * @return array<string, mixed>
     */
    private function moonRow(array $moon, string $timezone): array
    {
        return [
            'well_placed'         => $moon['best'] !== null,
            'well_placed_hours'   => $moon['best'] === null ? [] : [['from' => $this->time($moon['up_from'], $timezone), 'until' => $this->time($moon['up_until'], $timezone)]],
            'best_time'           => $this->time($moon['best'], $timezone),
            'altitude_deg'        => $moon['best_altitude'] !== null ? (int) round($moon['best_altitude']) : null,
            'phase'               => LunarTerminator::phaseLabel($moon['phase']),
            'illuminated_percent' => (int) round(100 * $moon['ephemeris']['fraction']),
        ];
    }

    /**
     * A comet or asteroid.
     *
     * @return array<string, mixed>
     */
    private function smallBody(object $row, object $object, Location $location, string $night, string $timezone): array
    {
        $isComet  = $row->source_table === 'cometobjects';
        $midnight = Carbon::parse($night . ' 12:00', $timezone)->addHours(12)->utc();
        $elements = $isComet ? CometCoordinates::orbitalElements($object->name, $midnight) : AsteroidCoordinates::orbitalElements((int) $object->number);
        $target   = $elements === null ? null : ($isComet ? CometCoordinates::target($elements) : AsteroidCoordinates::target($elements));
        if (! $target) {
            return ['note' => 'DeepskyLog has no orbital elements of this object, so no position.'];
        }

        $magnitude = fn (Carbon $date) => ($value = $isComet ? CometCoordinates::magnitude($target, $date) : AsteroidCoordinates::magnitude($target, $date)) !== null ? round($value, 1) : null;

        return $this->visibility($object->name, self::LIMITS['faint'], $location, $night, $timezone)['result'] + [
            'predicted_magnitude'            => $magnitude($midnight->copy()),
            'predicted_magnitude_in_30_days' => $magnitude($midnight->copy()->addDays(30)),
            'perihelion'                     => $isComet ? CometCoordinates::perihelionDate($elements->Tp ?? null)?->toDateString() : null,
        ];
    }

    /**
     * When the object stands high enough in a dark enough sky, and above the
     * local horizon of the location, in the night (noon to noon). 'moment' is
     * its highest moment then, else local midnight, for the other values.
     *
     * @param  array{0: float, 1: float}  $limits  the lowest altitude and the highest of the Sun
     * @return array{moment: int, result: array<string, mixed>}
     */
    private function visibility(string $name, array $limits, Location $location, string $night, string $timezone): array
    {
        [$minAltitude, $sunLimit] = $limits;
        $noon                     = Carbon::parse($night . ' 12:00', $timezone)->getTimestamp();
        $latitude                 = (float) $location->latitude;
        $longitude                = (float) $location->longitude;

        // The Sun and planets move at most some two degrees a day: interpolated from noon to noon.
        $sun  = fn (int $t) => SkyPositions::toEquatorial(($s = SkyPositions::sun($t))['lon'], $s['lat'], $t);
        $body = fn (int $t) => ListTargetPositions::at([$name], $latitude, $longitude, Carbon::createFromTimestamp($t, 'UTC'))[$name] ?? null;
        $ends = [$body($noon), $body($noon + 86400)];
        $suns = [$sun($noon), $sun($noon + 86400)];
        if ($ends[0] === null || $ends[1] === null) {
            return ['moment' => $noon + 43200, 'result' => ['note' => 'DeepskyLog could not calculate the position.']];
        }
        $between = fn (array $pair, float $part) => [
            'ra'  => $pair[0]['ra']  + $part * SkyPositions::wrap180($pair[1]['ra'] - $pair[0]['ra']),
            'dec' => $pair[0]['dec'] + $part * ($pair[1]['dec'] - $pair[0]['dec']),
        ];

        $horizon   = LocalHorizon::forLocation($location);
        $intervals = [];
        $last      = null;
        $best      = null;
        $highest   = -90.0;
        $blocked   = false;
        for ($t = $noon; $t <= $noon + 86400; $t += self::STEP) {
            $part  = ($t - $noon) / 86400;
            $point = $between($suns, $part);
            if (SkyPositions::altitude($point['ra'], $point['dec'], $latitude, $longitude, $t) > $sunLimit) {
                continue;
            }
            $point                = $between($ends, $part);
            [$altitude, $azimuth] = LocalHorizon::horizontal($latitude, SkyPositions::siderealTime($t) + $longitude - $point['ra'], $point['dec']);
            if ($altitude < $minAltitude) {
                continue;
            }
            if ($horizon !== null && $altitude < $horizon->altitudeAt($azimuth)) {
                $blocked = true;

                continue;
            }
            if ($last !== null && $t - $last === self::STEP) {
                $intervals[count($intervals) - 1][1] = $t;
            } else {
                $intervals[] = [$t, $t];
            }
            $last = $t;
            if ($altitude > $highest) {
                [$highest, $best, $direction] = [$altitude, $t, $azimuth];
            }
        }

        $moment = $best ?? $noon + 43200;
        $point  = $between($ends, ($moment - $noon) / 86400);

        return ['moment' => $moment, 'result' => [
            'well_placed'                           => $best !== null,
            'well_placed_hours'                     => array_map(fn (array $interval) => ['from' => $this->time($interval[0], $timezone), 'until' => $this->time($interval[1], $timezone)], $intervals),
            'well_placed_means'                     => sprintf('at least %d° high with the Sun at %d° or lower%s; it says nothing about the brightness', $minAltitude, $sunLimit, $horizon !== null ? ', above the local horizon' : ''),
            'behind_local_horizon_part_of_the_time' => $blocked ? true : null,
            'best_time'                             => $this->time($best, $timezone),
            'altitude_deg'                          => $best !== null ? (int) round($highest) : null,
            'direction'                             => $best !== null ? ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'][(int) round($direction / 45) % 8] : null,
            'constellation'                         => $this->constellation($point['ra'], $point['dec']),
        ]];
    }

    private function constellation(float $ra, float $dec): ?string
    {
        $code = (new EquatorialCoordinates(SkyPositions::wrap($ra) / 15.0, $dec))->getConstellation();

        return DB::table('constellations')->where('id', $code)->value('name') ?? $code;
    }

    private function time(?int $timestamp, string $timezone): ?string
    {
        return $timestamp === null ? null : Carbon::createFromTimestamp($timestamp, $timezone)->format('Y-m-d H:i');
    }

    /**
     * @return array<string, mixed>
     */
    private function myObservations(User $user, string $table, object $object): array
    {
        $rows = DB::table('observations')
            ->leftJoin('instruments as i', 'i.id', '=', 'observations.instrument_id')
            ->where('observations.observer_username', $user->username)
            ->where('observations.target_table', $table)
            ->where('observations.target_key', $table === 'cometobjects' ? (string) $object->id : (string) $object->slug)
            ->orderByDesc('observations.observed_on')
            ->get(['observations.id', 'observations.observed_on', 'observations.has_drawing', 'i.name as instrument']);

        return [
            'count'    => $rows->count(),
            'drawings' => $rows->where('has_drawing', true)->count(),
            'latest'   => $rows->take(5)->map(fn ($row) => [
                'observation_id' => $row->id,
                'date'           => $row->observed_on,
                'instrument'     => McpData::plain($row->instrument) ?: null,
                'drawing'        => (bool) $row->has_drawing,
            ])->values()->all(),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name'        => $schema->string()->description('The object: "Moon", "Jupiter", "Io", "12P", "C/2023 A3", "Vesta", "Copernicus".')->required(),
            'night'       => $schema->string()->format('date')->description('The evening of the night (Y-m-d); default tonight.'),
            'location_id' => $schema->integer()->description('One of the observer\'s locations (default: the standard location).'),
        ];
    }
}

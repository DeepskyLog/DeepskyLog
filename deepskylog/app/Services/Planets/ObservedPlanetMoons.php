<?php

namespace App\Services\Planets;

use App\Models\GreatRedSpotPosition;
use App\Models\Instrument;
use App\Models\Observation;

/**
 * Where the moons of Jupiter or Saturn stood at the moment of an observation
 * of the planet or one of those moons, for its page: the planet drawn as on
 * /jupiter-saturn (PlanetMoonsRenderer) in every orientation, starting with
 * the one of the observer's instrument, and what the moons were doing.
 *
 * Nothing without a time: the moons change places within hours.
 */
class ObservedPlanetMoons
{
    /**
     * The Great Red Spot drifts irregularly, so it is only drawn within this
     * many days of a measurement of its longitude.
     */
    public const GRS_MAX_DAYS = 365;

    /** The planet whose moons an observation of this object shows, or null. */
    public static function planetOf(?string $table, ?string $key): ?string
    {
        $key = mb_strtolower((string) $key);

        return match (true) {
            $table === 'planets' && in_array($key, ['jupiter', 'saturn'], true)    => $key,
            $table === 'moons'   && in_array($key, PlanetMoons::JUPITER_MOONS, true) => 'jupiter',
            $table === 'moons'   && in_array($key, PlanetMoons::SATURN_MOONS, true) => 'saturn',
            default                                                                => null,
        };
    }

    /**
     * @return array{planet: string, time: string, orientation: string, views: array<string, array{svg: string, close_up: string}>, states: list<string>, grs_unknown: bool}|null
     */
    public static function for(Observation $observation): ?array
    {
        $planet = self::planetOf($observation->target_table, $observation->target_key);
        $local  = $planet === null ? null : $observation->localObservedAt();
        if ($local === null) {
            return null;
        }

        $moment    = $local->getTimestamp();
        $positions = $planet === 'jupiter' ? PlanetMoons::jupiter($moment) : PlanetMoons::saturn($moment);
        $grs       = $planet === 'jupiter' ? self::grsLongitude($moment) : null;

        $views = [];
        foreach (PlanetMoonsRenderer::ORIENTATIONS as $orientation) {
            $views[$orientation] = [
                'svg'      => (new PlanetMoonsRenderer($planet, $positions, $orientation, $grs))->svg(),
                'close_up' => PlanetMoonsRenderer::closeUp($planet, $positions, $orientation, $grs)->svg(),
            ];
        }

        return [
            'planet'      => $planet,
            'time'        => $local->format('H:i'),
            'orientation' => self::orientation($observation->instrument_id ? Instrument::find($observation->instrument_id) : null),
            'views'       => $views,
            'states'      => array_map(
                fn (array $state) => PlanetMoonEvents::stateLabel($planet, $state['moon'], $state['type']),
                PlanetMoonEvents::stateAt($planet, $moment)
            ),
            'grs_unknown' => $planet === 'jupiter' && $grs === null,
        ];
    }

    /** How the instrument shows the planet: both ways turned is south up, one way is mirrored. */
    public static function orientation(?Instrument $instrument): string
    {
        if ($instrument === null || $instrument->isBinocular()) {
            return 'north';
        }
        $flip = (bool) $instrument->flip_image;
        $flop = (bool) $instrument->flop_image;

        return $flip && $flop ? 'south' : ($flip || $flop ? 'mirror' : 'north');
    }

    /** The longitude of the spot from the measurement nearest to the moment, null when none is near enough. */
    private static function grsLongitude(int $moment): ?float
    {
        $distance = fn (GreatRedSpotPosition $position) => abs($position->measured_on->getTimestamp() - $moment);
        $nearest  = GreatRedSpotPosition::all()->sortBy($distance)->first();
        $limit    = self::GRS_MAX_DAYS * 86400;

        if ($nearest === null) {
            return abs(GreatRedSpotPosition::current()['epoch'] - $moment) <= $limit ? PlanetMoonEvents::grsLongitude($moment) : null;
        }

        return $distance($nearest) <= $limit ? $nearest->longitudeAt($moment) : null;
    }
}

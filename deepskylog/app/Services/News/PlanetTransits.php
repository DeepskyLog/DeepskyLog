<?php

namespace App\Services\News;

/**
 * The transits of Mercury and Venus across the Sun, seen from the centre of
 * the Earth: the planet closer to the centre of the Sun than the Sun's
 * semidiameter while it is between the Earth and the Sun. The contacts are
 * good to about a minute; seen from a place they differ by at most a few
 * minutes (the parallax).
 */
class PlanetTransits
{
    /** Degrees: the Sun's semidiameter at 1 AU. */
    private const SUN_SEMIDIAMETER = 959.63 / 3600;

    /** The planets' semidiameters at 1 AU, in degrees. */
    private const SEMIDIAMETERS = ['mercury' => 3.36 / 3600, 'venus' => 8.41 / 3600];

    /** The months in which the Earth is near a node of the planet's orbit. */
    private const MONTHS = ['mercury' => [5, 11], 'venus' => [6, 12]];

    /**
     * The transits whose middle falls between two moments, in the shape of
     * Eclipses::between().
     *
     * @return list<array{kind: string, at: int, data: array<string, mixed>}>
     */
    public static function between(int $from, int $to): array
    {
        $transits = [];
        foreach (self::MONTHS as $planet => $months) {
            $separations = [];
            for ($day = $from - 2 * 86400; $day <= $to + 2 * 86400; $day += 86400) {
                if (in_array((int) gmdate('n', $day), $months, true)) {
                    $separations[$day] = self::offset($planet, $day)['separation'];
                }
            }
            foreach ($separations as $day => $separation) {
                // The day nearest to the conjunction: closer than the days next to it
                if ($separation > 2.5 || $separation > ($separations[$day - 86400] ?? INF) || $separation >= ($separations[$day + 86400] ?? INF)) {
                    continue;
                }
                $transit = self::near($planet, $day);
                if ($transit !== null && $transit['at'] >= $from && $transit['at'] < $to) {
                    $transits[] = $transit;
                }
            }
        }
        usort($transits, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $transits;
    }

    /**
     * The transit within a day of a moment, or null.
     *
     * @return array{kind: string, at: int, data: array<string, mixed>}|null
     */
    private static function near(string $planet, int $around): ?array
    {
        $separation = fn (int $t): float => self::offset($planet, $t)['separation'];

        // The separation has one minimum in the two days around the conjunction
        [$lo, $hi] = [$around - 86400, $around + 86400];
        while ($hi - $lo > 4) {
            $third = intdiv($hi - $lo, 3);
            if ($separation($lo + $third) < $separation($hi - $third)) {
                $hi -= $third;
            } else {
                $lo += $third;
            }
        }
        $middle = intdiv($lo + $hi, 2);
        $offset = self::offset($planet, $middle);
        // In front of the Sun, not behind it
        if ($offset['distance'] >= $offset['sun_distance'] || $offset['separation'] >= $offset['sun'] + $offset['planet']) {
            return null;
        }

        // The moment on one side of the middle the planet's disk touches the Sun's
        $contact = function (int $side, int $sign) use ($planet, $middle): ?int {
            $inside = function (int $t) use ($planet, $sign): bool {
                $offset = self::offset($planet, $t);

                return $offset['separation'] < $offset['sun'] + $sign * $offset['planet'];
            };
            if (! $inside($middle)) {
                return null;
            }
            [$in, $out] = [0, 6 * 3600];
            while ($out - $in > 2) {
                $mid = intdiv($in + $out, 2);
                if ($inside($middle + $side * $mid)) {
                    $in = $mid;
                } else {
                    $out = $mid;
                }
            }

            return $middle + $side * $in;
        };

        return [
            'kind' => $planet . '_transit',
            'at'   => $middle,
            'data' => [
                'planet'     => $planet,
                'separation' => round($offset['separation'] * 60, 1),
                'diameter'   => round($offset['planet'] * 7200, 0),
                'contacts'   => [
                    't1'  => $contact(-1, 1),
                    't2'  => $contact(-1, -1),
                    'max' => $middle,
                    't3'  => $contact(1, -1),
                    't4'  => $contact(1, 1),
                ],
            ],
        ];
    }

    /**
     * The altitude of the Sun at each contact.
     *
     * @param  array<string, int|null>  $contacts
     * @return array<string, float|null>
     */
    public static function sunAltitudes(array $contacts, float $latitude, float $longitude): array
    {
        return array_map(function (?int $t) use ($latitude, $longitude): ?float {
            if ($t === null) {
                return null;
            }
            $sun        = SkyPositions::sun($t);
            $equatorial = SkyPositions::toEquatorial($sun['lon'], $sun['lat'], $t);

            return round(SkyPositions::altitude($equatorial['ra'], $equatorial['dec'], $latitude, $longitude, $t), 1);
        }, $contacts);
    }

    /**
     * @return array{separation: float, distance: float, sun_distance: float, sun: float, planet: float} degrees and AU
     */
    private static function offset(string $planet, int $t): array
    {
        $sun      = SkyPositions::sun($t);
        $position = SkyPositions::planet($planet, $t);

        return [
            'separation'   => SkyPositions::separation($sun['lon'], $sun['lat'], $position['lon'], $position['lat']),
            'distance'     => $position['distance'],
            'sun_distance' => $sun['distance'],
            'sun'          => self::SUN_SEMIDIAMETER /  $sun['distance'],
            'planet'       => self::SEMIDIAMETERS[$planet] / $position['distance'],
        ];
    }
}

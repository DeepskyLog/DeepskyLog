<?php

namespace App\Services\Planets;

use App\Models\GreatRedSpotPosition;
use App\Services\News\SkyPositions;
use Carbon\Carbon;

/**
 * Where Jupiter's Great Red Spot was in the past: its System II longitude
 * interpolated in database/great_red_spot.csv, the table of Project Pluto
 * (https://www.projectpluto.com/grs_lon.txt, from JUPOS, Sky & Telescope,
 * ALPO and Peek; 1831 to December 2025), and after it between the
 * measurements entered on /admin/great-red-spot.
 *
 * The drift changes from year to year, so carrying today's drift back in
 * time would be tens of degrees off. The longitudes of the table run on past
 * 0° and 360°, as the spot went around System II several times since 1831.
 * They are good to a few degrees since 1986, less before.
 */
class GreatRedSpotHistory
{
    /** @var list<array{0: int, 1: float}>|null the table: timestamp and longitude, oldest first */
    private static ?array $table = null;

    /**
     * The longitude (degrees, 0 to 360) at a moment before the newest
     * measurement; null before the table or after that measurement.
     */
    public static function longitude(int $timestamp): ?float
    {
        $points = self::table();
        if ($timestamp < $points[0][0]) {
            return null;
        }
        $inTable = $timestamp <= end($points)[0];
        if (! $inTable) {
            // Between the end of the table and the measurements entered since
            $points = [end($points), ...array_filter(GreatRedSpotPosition::history(), fn (array $point) => $point[0] > end($points)[0])];
        }

        [$low, $high] = [0, count($points) - 1];
        if ($timestamp > $points[$high][0]) {
            return null;
        }
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            $points[$middle][0] <= $timestamp ? $low = $middle : $high = $middle;
        }
        [$from, $to] = [$points[$low], $points[$high]];
        if ($to[0] === $from[0]) {
            return SkyPositions::wrap($to[1]);
        }
        // The table runs on past 0° and 360°; the measurements are within them, so they take the short way
        $change = $inTable ? $to[1] - $from[1] : SkyPositions::wrap180($to[1] - $from[1]);

        return SkyPositions::wrap($from[1] + $change * ($timestamp - $from[0]) / ($to[0] - $from[0]));
    }

    /** @return list<array{0: int, 1: float}> */
    public static function table(): array
    {
        if (self::$table === null) {
            $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), file(database_path('great_red_spot.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
            array_shift($rows);
            self::$table = array_map(fn (array $row) => [Carbon::parse($row[0], 'UTC')->getTimestamp(), (float) $row[1]], $rows);
        }

        return self::$table;
    }
}

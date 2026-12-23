<?php

namespace App\Services;

use App\Models\Location;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use deepskylog\AstronomyLibrary\Coordinates\EquatorialCoordinates;
use deepskylog\AstronomyLibrary\Coordinates\GeographicalCoordinates;
use deepskylog\AstronomyLibrary\Targets\Target;
use deepskylog\AstronomyLibrary\Time;

/**
 * The altitude graphs of an object during a night and a year. The astronomy
 * library needs about 0.2 s to draw them, half the time of an object page, so
 * the page holds img tags of images (/object-graphs/{graph}.png) that the
 * browser fetches when they come into view and keeps, instead of the drawings.
 */
class ObjectGraphs
{
    public const NIGHT = 'night';

    public const YEAR = 'year';

    /**
     * The img tag of a graph. The location is only in the address to make the
     * browser fetch the graph again for another location: the graph is always
     * drawn for the viewer's own (ObjectGraphController).
     */
    public static function img(string $graph, float $raDeg, float $decDeg, Carbon $date, Location $location): string
    {
        $date = $date->copy()->timezone(EphemerisDate::timezone($location));
        $url  = route('object.graph', [
            'graph' => $graph,
            'ra'    => round($raDeg, 3),
            'dec'   => round($decDeg, 3),
            // The year graph is the same on every day of the year
            'date'     => $graph === self::YEAR ? $date->year.'-01-01' : $date->toDateString(),
            'location' => $location->id.'-'.$location->updated_at?->getTimestamp(),
        ]);

        return '<img src="'.e($url).'" width="1000" height="400" loading="lazy" />';
    }

    /**
     * The graph as PNG data, null when it can't be drawn.
     *
     * @param  string  $date  Y-m-d, a date at the location
     */
    public static function png(string $graph, float $raDeg, float $decDeg, string $date, Location $location): ?string
    {
        $moment      = EphemerisDate::parse($date, EphemerisDate::timezone($location));
        $coordinates = new GeographicalCoordinates($location->longitude, $location->latitude);

        $target = new Target();
        $target->setEquatorialCoordinates(new EquatorialCoordinates($raDeg / 15.0, $decDeg));

        if ($graph === self::YEAR) {
            $html = $target->yearGraph($coordinates, $moment->copy());
        } else {
            $target->calculateEphemerides($coordinates, Time::apparentSiderialTimeGreenwich($moment->copy()), Time::deltaT($moment->copy()));
            $html = $target->altitudeGraph($coordinates, $moment->copy());
        }

        // The library returns an img tag with the image as a data address
        if (! preg_match("/base64,([^'\"]+)/", $html, $match)) {
            return null;
        }

        return base64_decode($match[1], true) ?: null;
    }
}

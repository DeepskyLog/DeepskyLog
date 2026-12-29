<?php

namespace App\Services\Planets;

use App\Models\Instrument;
use App\Models\Observation;
use Carbon\Carbon;

/**
 * The disk of Mars or Venus at the moment of an observation, for its page:
 * drawn as on /mars-venus (PlanetDiskRenderer) in every orientation, starting
 * with the one of the observer's instrument, with its phase and size.
 *
 * The phase hardly changes in a day, so an observation without a time shows
 * the disk at noon UT of its date; Mars then without the features and the
 * central meridian, which turn with the planet.
 */
class ObservedPlanetDisk
{
    /**
     * @return array{planet: string, time: ?string, orientation: string, views: array<string, string>, disk: array<string, mixed>, facing: list<string>}|null
     */
    public static function for(Observation $observation): ?array
    {
        $planet = mb_strtolower((string) $observation->target_key);
        if ($observation->target_table !== 'planets' || ! in_array($planet, PlanetDisk::PLANETS, true) || $observation->observed_on === null) {
            return null;
        }

        $local  = $observation->localObservedAt();
        $moment = ($local ?? Carbon::parse($observation->observed_on->toDateString() . ' 12:00', 'UTC'))->getTimestamp();
        $disk   = PlanetDisk::at($planet, $moment);

        $views = [];
        foreach (PlanetMoonsRenderer::ORIENTATIONS as $orientation) {
            $views[$orientation] = (new PlanetDiskRenderer($disk, $orientation, surface: $local !== null))->svg();
        }

        return [
            'planet'      => $planet,
            'time'        => $local?->format('H:i'),
            'orientation' => ObservedPlanetMoons::orientation($observation->instrument_id ? Instrument::find($observation->instrument_id) : null),
            'views'       => $views,
            'disk'        => $disk,
            'facing'      => $planet === 'mars' && $local !== null ? array_column(MarsFeatures::facing($disk), 'name') : [],
        ];
    }
}

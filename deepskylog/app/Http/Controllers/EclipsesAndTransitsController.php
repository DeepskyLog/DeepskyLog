<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\News\Eclipses;
use App\Services\Observations\ObservationCardData;
use App\Services\Observations\ObservedEvents;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * /eclipses-and-transits: the solar and lunar eclipses and the transits of
 * Mercury and Venus DeepskyLog has observations of, and the coming eclipses;
 * and the page of one of them, with its circumstances at the viewer's
 * location and everybody's descriptions and drawings (ObservedEvents).
 */
class EclipsesAndTransitsController extends Controller
{
    public const OBSERVATIONS_PER_PAGE = 25;

    public const DRAWINGS = 24;

    /** The coming eclipses listed are those of this many days. */
    public const COMING_DAYS = 730;

    public function index(): View
    {
        return view('eclipses-and-transits.index', [
            'observed' => ObservedEvents::observed(),
            'coming'   => Eclipses::between(time(), time() + self::COMING_DAYS * 86400),
            'location' => Location::forEphemerides(Auth::user()),
        ]);
    }

    public function show(string $event): View
    {
        $occurrence = ObservedEvents::fromSlug($event);
        abort_if($occurrence === null, 404);

        $query        = ObservedEvents::observationsOf($occurrence);
        $observations = (clone $query)->orderByDesc('observations.observed_on')->orderByDesc('observations.id')->paginate(self::OBSERVATIONS_PER_PAGE);
        $drawings     = (clone $query)->where('observations.has_drawing', true)
            ->orderBy('observations.observed_on')->orderBy('observations.observed_time')->orderBy('observations.id')
            ->limit(self::DRAWINGS)->get();
        ObservationCardData::instance()->preload(collect($observations->items())->concat($drawings));

        return view('eclipses-and-transits.show', [
            'occurrence'   => $occurrence,
            'item'         => ObservedEvents::newsItem($occurrence),
            'location'     => Location::forEphemerides(Auth::user()),
            'observations' => $observations,
            'drawings'     => $drawings,
            'observers'    => (clone $query)->distinct()->count('observations.observer_username'),
            'drawingCount' => (clone $query)->where('observations.has_drawing', true)->count(),
        ]);
    }
}

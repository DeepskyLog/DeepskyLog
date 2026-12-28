<?php

namespace App\Http\Controllers;

use App\Models\AtmosphericPhenomenon;
use App\Models\Observation;
use App\Services\Atmosphere\AtmosphericPhenomena;
use App\Services\Observations\ObservationCardData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * /atmospheric-phenomena: the halos, rainbows, twilight colours and aurora
 * observers can record, per kind with what they look like and how often they
 * were observed; and the page of one of them (/object/{slug}, through
 * ObjectController::show()).
 */
class AtmosphericPhenomenaController extends Controller
{
    public const OBSERVATIONS_PER_PAGE = 25;

    public const DRAWINGS = 24;

    public function index(): View
    {
        return view('atmospheric-phenomena.index', [
            'kinds' => AtmosphericPhenomena::KINDS,
            'counts' => $this->counts(),
            'mine' => Auth::check() ? $this->counts(Auth::user()->username) : collect(),
        ]);
    }

    public function show(string $slug): View
    {
        $phenomenon = AtmosphericPhenomenon::where('slug', $slug)->firstOrFail();

        $query = Observation::where('target_type', Observation::TYPE_ATMOSPHERIC)->where('target_key', $slug);
        $observations = (clone $query)->orderByDesc('observed_on')->orderByDesc('id')->paginate(self::OBSERVATIONS_PER_PAGE);
        $drawings = (clone $query)->where('has_drawing', true)->orderByDesc('observed_on')->orderByDesc('id')->limit(self::DRAWINGS)->get();
        ObservationCardData::instance()->preload(collect($observations->items())->concat($drawings));

        return view('atmospheric-phenomena.show', [
            'phenomenon' => $phenomenon,
            'observations' => $observations,
            'drawings' => $drawings,
            'observers' => (clone $query)->distinct()->count('observer_username'),
            'drawingCount' => (clone $query)->where('has_drawing', true)->count(),
            'others' => array_values(array_diff(AtmosphericPhenomena::KINDS[$phenomenon->kind] ?? [], [$slug])),
        ]);
    }

    /**
     * The numbers of observations (and drawings) per slug.
     *
     * @return Collection<string, Observation>
     */
    private function counts(?string $username = null): Collection
    {
        return Observation::where('target_type', Observation::TYPE_ATMOSPHERIC)
            ->when($username, fn ($query) => $query->where('observer_username', $username))
            ->groupBy('target_key')
            ->toBase()
            ->selectRaw('target_key, COUNT(*) as observations, SUM(CASE WHEN has_drawing = 1 THEN 1 ELSE 0 END) as drawings')
            ->get()
            ->keyBy('target_key');
    }
}

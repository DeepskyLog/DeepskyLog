<?php

namespace App\Http\Controllers;

use App\Models\Observation;
use App\Models\User;
use App\Services\Observations\ObservationCardData;
use App\Services\ObserverYear;
use App\Services\ObserverYearCards;
use App\Services\ObserverYearShareImage;

/**
 * The year in review of an observer: public, only for finished years in which
 * they have observations.
 */
class ObserverYearController extends Controller
{
    public function show(string $observer, int $year)
    {
        [$user, $years] = $this->find($observer, $year);
        $review         = new ObserverYear($user, $year);
        $summary        = $review->summary();

        $drawings = Observation::whereIn('id', $summary['drawing_ids'])->get()
            ->sortBy(fn (Observation $observation) => array_search($observation->id, $summary['drawing_ids'], true))
            ->values();
        ObservationCardData::instance()->preloadDetailUrls($drawings);

        return view('observers.year', [
            'user'     => $user,
            'year'     => $year,
            'years'    => $years,
            'summary'  => $summary,
            'drawings' => $drawings,
            'goals'    => $review->goals(auth()->user()),
            // Only the observer makes pictures of their own year.
            'cards' => auth()->id() === $user->id
                ? (new ObserverYearCards($user, $year, $summary, $drawings))->data()
                : null,
            'shareImage' => ObserverYearShareImage::url($user, $year, $summary),
        ]);
    }

    /**
     * The picture social media show for a link to the review.
     */
    public function shareImage(string $observer, int $year)
    {
        [$user]  = $this->find($observer, $year);
        $summary = (new ObserverYear($user, $year))->summary();
        $first   = $summary['drawing_ids'][0] ?? null;
        $file    = (new ObserverYearShareImage($user, $year, $summary))->render($first ? Observation::find($first)?->drawingUrl() : null);

        return response()->file($file, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=604800']);
    }

    /**
     * @return array{0: User, 1: \Illuminate\Support\Collection<int, int>} the observer and the years that can be reviewed
     */
    private function find(string $observer, int $year): array
    {
        $user  = User::where('slug', $observer)->firstOrFail();
        $years = ObserverYear::years($user);
        if (! ObserverYear::isShown($year) || ! $years->contains($year)) {
            abort(404);
        }

        return [$user, $years];
    }
}

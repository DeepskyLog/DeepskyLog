<?php

namespace App\Services;

use App\Models\Observation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The cards of the year in review an observer shares on social media: what
 * resources/js/year-cards draws in the browser as pictures (story and post
 * format) and as a reel. Only the texts and numbers are made here, in the
 * language of the reader, from ObserverYear::summary(); a card without
 * anything to show is left out.
 *
 * The cards never name a location: they leave the site, and a location often
 * is the observer's home (a drawing may have one written on it; the page says so).
 */
class ObserverYearCards
{
    /** The names of new objects on their card. */
    public const NAMES_SHOWN = 12;

    public const CATALOGS_SHOWN = 5;

    /** The numbers of drawings the card has a layout for, largest first. */
    public const DRAWING_LAYOUTS = [9, 4, 2, 1];

    /**
     * @param  array  $summary  ObserverYear::summary()
     * @param  Collection<int, Observation>  $drawings  those of the summary, in its order
     */
    public function __construct(
        private readonly User $observer,
        private readonly int $year,
        private readonly array $summary,
        private readonly Collection $drawings,
    ) {
    }

    /**
     * @return array{year: int, name: string, locale: string, cards: list<array<string, mixed>>}
     */
    public function data(): array
    {
        return [
            'year'   => $this->year,
            'name'   => (string) $this->observer->name,
            'locale' => str_replace('_', '-', app()->getLocale()),
            'cards'  => array_values(array_filter([
                $this->cover(),
                $this->totals(),
                $this->months(),
                $this->night(),
                $this->discoveries(),
                $this->extremes(),
                $this->catalogs(),
                $this->drawings(),
                $this->instruments(),
                $this->closing(),
            ])),
        ];
    }

    private function cover(): array
    {
        return ['kind' => 'cover', 'title' => __('My year under the stars')];
    }

    private function totals(): ?array
    {
        $totals = $this->summary['totals'];
        $gained = $totals['observations'] - $this->summary['previous']['observations'];

        return [
            'kind'  => 'totals',
            'title' => __('My year in numbers'),
            'hero'  => ['value' => $totals['observations'], 'label' => __('Observations')],
            // Only a better year than the last: a card to share is no place for a smaller one.
            'note' => $gained > 0 && $this->summary['previous']['observations'] > 0
                ? __(':difference compared with :year', ['difference' => '+' . $gained, 'year' => $this->year - 1])
                : null,
            'tiles' => collect([
                'nights'   => __('Nights'),
                'objects'  => __('Different objects'),
                'drawings' => __('Drawings'),
                'sessions' => __('Sessions'),
            ])
                ->filter(fn (string $label, string $key) => $totals[$key] > 0)
                ->map(fn (string $label, string $key) => ['value' => $totals[$key], 'label' => $label])
                ->values()
                ->all(),
        ];
    }

    private function months(): ?array
    {
        $counts = $this->summary['months']['observations'];
        if (max($counts) === 0) {
            return null;
        }

        $busiest = array_search(max($counts), $counts, true);
        $month   = fn (int $index, string $format) => Carbon::create($this->year, $index + 1, 1)->locale(app()->getLocale())->isoFormat($format);

        return [
            'kind'    => 'months',
            'title'   => __('My busiest month'),
            'heading' => \Illuminate\Support\Str::ucfirst($month($busiest, 'MMMM')),
            'note'    => trans_choice(':count observation|:count observations', max($counts), ['count' => max($counts)]),
            'busiest' => $busiest,
            'bars'    => collect($counts)
                ->map(fn (int $count, int $index) => ['value' => $count, 'label' => mb_strtoupper(mb_substr($month($index, 'MMM'), 0, 1))])
                ->all(),
        ];
    }

    private function night(): ?array
    {
        $night = $this->summary['best_night'];
        if ($night === null) {
            return null;
        }

        return [
            'kind'    => 'night',
            'title'   => __('My best night'),
            'heading' => Carbon::parse($night['date'])->locale(app()->getLocale())->isoFormat('LL'),
            'value'   => $night['objects'],
            'label'   => $this->words(':count different object|:count different objects', $night['objects']),
        ];
    }

    private function discoveries(): ?array
    {
        $new = $this->summary['new_objects'];
        if ($new['count'] === 0) {
            return null;
        }

        $names = collect($new['shown'])->pluck('name')->take(self::NAMES_SHOWN);

        return [
            'kind'  => 'discoveries',
            'title' => __('New to me'),
            'value' => $new['count'],
            'label' => $this->words(':count object seen for the first time|:count objects seen for the first time', $new['count']),
            'names' => $names->values()->all(),
            'more'  => $new['count'] > $names->count() ? __('and :count more', ['count' => $new['count'] - $names->count()]) : null,
        ];
    }

    private function extremes(): ?array
    {
        $rows     = [];
        $faintest = $this->summary['faintest'];
        $rarest   = $this->summary['rarest'];
        if ($faintest !== null) {
            $rows[] = [
                'label'   => __('Faintest object'),
                'heading' => $faintest['name'],
                'note'    => __('Magnitude :magnitude', ['magnitude' => number_format($faintest['magnitude'], 1)]),
            ];
        }
        if ($rarest !== null) {
            $rows[] = [
                'label'   => __('Rarest object'),
                'heading' => $rarest['name'],
                'note'    => trans_choice(
                    'Seen by :count observer on DeepskyLog|Seen by :count observers on DeepskyLog',
                    $rarest['observers'],
                    ['count' => $rarest['observers']],
                ),
            ];
        }

        return $rows === [] ? null : ['kind' => 'extremes', 'title' => __('My hardest catches'), 'rows' => $rows];
    }

    private function catalogs(): ?array
    {
        $rows = collect($this->summary['catalogs'])
            ->filter(fn (array $catalog) => $catalog['total'] > 0)
            ->take(self::CATALOGS_SHOWN)
            ->values();

        return $rows->isEmpty() ? null : [
            'kind'  => 'catalogs',
            'title' => __('My catalog progress'),
            'rows'  => $rows->map(fn (array $catalog) => [
                'name'   => $catalog['catalog'] === 'M' ? 'Messier' : $catalog['catalog'],
                'gained' => $catalog['gained'],
                'seen'   => $catalog['seen'],
                'total'  => $catalog['total'],
            ])->all(),
        ];
    }

    private function drawings(): ?array
    {
        $images = $this->drawings
            ->map(fn (Observation $drawing) => [
                // The preview of at most 1200 pixels: the originals can be many MB.
                'url'  => SharePreviewImage::for($drawing->drawingUrl())['url'] ?? null,
                'name' => html_entity_decode((string) $drawing->target_name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ])
            ->filter(fn (array $image) => $image['url'] !== null)
            ->values();
        if ($images->isEmpty()) {
            return null;
        }

        $sketches = [];
        foreach (['month' => ':count sketch of the month|:count sketches of the month', 'week' => ':count sketch of the week|:count sketches of the week'] as $kind => $text) {
            if ($this->summary['sketches'][$kind] > 0) {
                $sketches[] = trans_choice($text, $this->summary['sketches'][$kind], ['count' => $this->summary['sketches'][$kind]]);
            }
        }

        $count = collect(self::DRAWING_LAYOUTS)->first(fn (int $size) => $images->count() >= $size);
        $drawn = $this->summary['totals']['drawings'];

        return [
            'kind'  => 'drawings',
            'title' => __('At the eyepiece, with a pencil'),
            // A sketch of the week can be a drawing of an earlier year.
            'heading' => $drawn > 0 ? trans_choice(':count drawing|:count drawings', $drawn, ['count' => $drawn]) : null,
            'note'    => $sketches === [] ? null : implode(' · ', $sketches),
            'images'  => $images->take($count)->all(),
        ];
    }

    private function instruments(): ?array
    {
        $rows = $this->summary['instruments'];

        return $rows === [] ? null : [
            'kind'  => 'instruments',
            'title' => __('My most used instrument'),
            'rows'  => array_map(fn (array $used) => [
                'name'  => $used['name'],
                'value' => $used['count'],
                'note'  => trans_choice(':count observation|:count observations', $used['count'], ['count' => $used['count']]),
            ], $rows),
        ];
    }

    private function closing(): array
    {
        return [
            'kind'  => 'closing',
            'title' => __('Clear skies in :year!', ['year' => $this->year + 1]),
            'note'  => parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'deepskylog.org',
        ];
    }

    /**
     * A counted text without its number, which the card draws large above it.
     */
    private function words(string $key, int $count): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace('#', '', trans_choice($key, $count, ['count' => '#']))));
    }
}

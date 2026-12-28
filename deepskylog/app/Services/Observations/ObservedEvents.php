<?php

namespace App\Services\Observations;

use App\Models\Location;
use App\Models\NewsItem;
use App\Models\Observation;
use App\Services\News\Eclipses;
use App\Services\News\EventTexts;
use App\Services\News\PlanetTransits;
use App\Services\Planets\PlanetMoonEvents;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The eclipses, transits and occultations observations of the Sun, the Moon,
 * the planets and their moons can be of (observations.observed_event): which
 * an object can have (typesFor()), which one was going on at a moment
 * (suggest(), for the observation form), and the eclipses and the transits of
 * Mercury and Venus that have a page of their own with everybody's
 * observations (occurrence(), /eclipses-and-transits).
 *
 * An observation holds only the kind of event: which eclipse it is follows
 * from its date, as two of a kind are weeks apart.
 */
class ObservedEvents
{
    /** Every value of observations.observed_event. */
    public const TYPES = [
        'solar_eclipse', 'lunar_eclipse', 'mercury_transit', 'venus_transit', 'lunar_occultation',
        'moon_transit', 'shadow_transit', 'moon_eclipse', 'moon_occultation',
    ];

    /** Those with a page per eclipse or transit. */
    public const WITH_PAGE = ['solar_eclipse', 'lunar_eclipse', 'mercury_transit', 'venus_transit'];

    /** Those of a moon of Jupiter or Saturn. */
    private const OF_MOONS = ['moon_transit', 'shadow_transit', 'moon_eclipse', 'moon_occultation'];

    private const MOONS = [
        'io', 'europa', 'ganymede', 'callisto',
        'mimas', 'enceladus', 'tethys', 'dione', 'rhea', 'titan', 'hyperion', 'iapetus',
    ];

    /** Seconds around a moment in which an event is still suggested. */
    private const MARGIN = 900;

    /**
     * Days the date of an observation may differ from that of its eclipse: an
     * observation without a time has the local date, and an eclipse can
     * start before midnight.
     */
    private const DATE_MARGIN = 1;

    /** @var array<string, array{kind: string, at: int, data: array<string, mixed>}|null> */
    private static array $occurrences = [];

    /** The name of a kind of event in the language of the request. */
    public static function label(string $type): string
    {
        return match ($type) {
            'solar_eclipse'     => __('Solar eclipse'),
            'lunar_eclipse'     => __('Lunar eclipse'),
            'mercury_transit'   => __('Transit of Mercury'),
            'venus_transit'     => __('Transit of Venus'),
            'lunar_occultation' => __('Occultation by the Moon'),
            'moon_transit'      => __('Transit of a moon'),
            'shadow_transit'    => __('Shadow of a moon on the planet'),
            'moon_eclipse'      => __('Eclipse of a moon'),
            'moon_occultation'  => __('Occultation of a moon'),
            default             => $type,
        };
    }

    /** @return array<string, string> the labels of the kinds, by kind */
    public static function labels(array $types = self::TYPES): array
    {
        return array_combine($types, array_map(self::label(...), $types));
    }

    /**
     * The kinds of event an observation of this object can be of.
     *
     * @return list<string>
     */
    public static function typesFor(?string $table, ?string $key): array
    {
        $key = mb_strtolower((string) $key);

        return match (true) {
            $table === 'lunar_features', $table === 'moons' && $key === 'moon' => ['lunar_eclipse', 'lunar_occultation'],
            $table === 'moons' && in_array($key, self::MOONS, true) => self::OF_MOONS,
            $table !== 'planets'                                               => [],
            $key === 'sun'                                                     => ['solar_eclipse', 'mercury_transit', 'venus_transit'],
            $key === 'mercury', $key === 'venus' => [$key . '_transit', 'lunar_occultation'],
            $key === 'jupiter', $key === 'saturn' => [...self::OF_MOONS, 'lunar_occultation'],
            in_array($key, ['mars', 'uranus', 'neptune'], true) => ['lunar_occultation'],
            default                                             => [],
        };
    }

    /** The kind when the object can have it, else null. */
    public static function valid(?string $type, ?string $table, ?string $key): ?string
    {
        return in_array($type, self::typesFor($table, $key), true) ? $type : null;
    }

    /**
     * The events of the object going on at a local date and time (without a
     * time: on that date). An eclipse or a transit of Mercury or Venus is
     * `certain`, so the form chooses it; the moons of Jupiter do something
     * every night, which an observation need not be about.
     *
     * @return list<array{type: string, label: string, text: string, certain: bool}>
     */
    public static function suggest(string $table, string $key, string $date, ?string $time, ?Location $location): array
    {
        $types = self::typesFor($table, $key);
        if ($types === []) {
            return [];
        }
        [$day, $utTime] = Observation::utcFromLocal($date, $time, $location?->timezone);
        $at             = $utTime !== null ? Carbon::parse($day . ' ' . $utTime, 'UTC')->getTimestamp() : null;

        $suggestions = [];
        foreach (array_intersect($types, self::WITH_PAGE) as $type) {
            $occurrence = self::occurrence($type, $day);
            if ($occurrence === null || ! self::goingOn($occurrence, $at, $date, $location)) {
                continue;
            }
            $suggestions[] = [
                'type'    => $type,
                'label'   => self::label($type),
                'text'    => self::title($occurrence, $location),
                'certain' => ($occurrence['data']['type'] ?? '') !== 'penumbral',
            ];
        }

        if ($at !== null && in_array('shadow_transit', $types, true)) {
            $planet = in_array($key, ['jupiter', 'io', 'europa', 'ganymede', 'callisto'], true) ? 'jupiter' : 'saturn';
            $found  = [];
            foreach ([0, -self::MARGIN, self::MARGIN] as $offset) {
                foreach (PlanetMoonEvents::stateAt($planet, $at + $offset) as $state) {
                    if ($table === 'planets' || $state['moon'] === $key) {
                        $found[$state['type'] . $state['moon']] = $state;
                    }
                }
            }
            foreach ($found as $state) {
                $suggestions[] = [
                    'type'    => $state['type'],
                    'label'   => self::label($state['type']),
                    'text'    => PlanetMoonEvents::stateLabel($planet, $state['moon'], $state['type']),
                    'certain' => false,
                ];
            }
        }

        return $suggestions;
    }

    /**
     * The eclipse or transit an observation of this kind on this UT date is
     * of, or null when there was none.
     *
     * @return array{kind: string, at: int, data: array<string, mixed>}|null
     */
    public static function occurrence(string $type, string $date): ?array
    {
        if (! in_array($type, self::WITH_PAGE, true)) {
            return null;
        }
        $key = $type . $date;
        if (! array_key_exists($key, self::$occurrences)) {
            $noon   = Carbon::parse($date, 'UTC')->getTimestamp() + 43200;
            $span   = 43200 + self::DATE_MARGIN * 86400;
            $events = str_ends_with($type, '_eclipse')
                ? Eclipses::between($noon - $span, $noon + $span)
                : PlanetTransits::between($noon - $span, $noon + $span);

            self::$occurrences[$key] = collect($events)->firstWhere('kind', $type);
        }

        return self::$occurrences[$key];
    }

    /**
     * The eclipses and transits of a year that are over, the latest first.
     *
     * @return list<array{kind: string, at: int, data: array<string, mixed>}>
     */
    public static function pastInYear(int $year): array
    {
        [$from, $to] = [gmmktime(0, 0, 0, 1, 1, $year), gmmktime(0, 0, 0, 1, 1, $year + 1)];
        $events      = Cache::remember("eclipses-and-transits:{$year}", now()->addDays(30), fn () => [...Eclipses::between($from, $to), ...PlanetTransits::between($from, $to)]);
        $events      = array_filter($events, fn (array $event) => $event['at'] <= now()->getTimestamp());
        usort($events, fn (array $a, array $b) => $b['at'] <=> $a['at']);

        return $events;
    }

    /** The last part of the address of an eclipse or transit: solar-eclipse-2026-08-12. */
    public static function slug(array $occurrence): string
    {
        return str_replace('_', '-', $occurrence['kind']) . '-' . gmdate('Y-m-d', $occurrence['at']);
    }

    /**
     * @return array{kind: string, at: int, data: array<string, mixed>}|null
     */
    public static function fromSlug(string $slug): ?array
    {
        if (! preg_match('/^((?:solar|lunar)-eclipse|(?:mercury|venus)-transit)-((\d{4})-(\d{2})-(\d{2}))$/', $slug, $match)
            || ! checkdate((int) $match[4], (int) $match[5], (int) $match[3])
            || (int) $match[3] < 1600 || (int) $match[3] > 2200) {
            return null;
        }
        $occurrence = self::occurrence(str_replace('-', '_', $match[1]), $match[2]);

        // One address per event
        return $occurrence !== null && self::slug($occurrence) === $slug ? $occurrence : null;
    }

    /** The page of the eclipse or transit an observation is of, or null. */
    public static function urlFor(?string $type, mixed $observedOn): ?string
    {
        if ($type === null || $observedOn === null || ! in_array($type, self::WITH_PAGE, true)) {
            return null;
        }
        $occurrence = self::occurrence($type, Carbon::parse($observedOn)->toDateString());

        return $occurrence === null ? null : route('eclipses-and-transits.show', self::slug($occurrence));
    }

    /** "Total solar eclipse on 12 August 2026", the date that of the location. */
    public static function title(array $occurrence, ?Location $location = null): string
    {
        $item = self::newsItem($occurrence);

        return match ($occurrence['kind']) {
            'mercury_transit' => __('Transit of Mercury on :date', ['date' => EventTexts::date($item->event_at, $location)]),
            'venus_transit'   => __('Transit of Venus on :date', ['date' => EventTexts::date($item->event_at, $location)]),
            default           => EventTexts::title($item, $location),
        };
    }

    /** The event as an unsaved news item, for the views and circumstances of the news. */
    public static function newsItem(array $occurrence): NewsItem
    {
        return new NewsItem([
            'kind'      => $occurrence['kind'],
            'event_key' => 'observed:' . self::slug($occurrence),
            'event_at'  => Carbon::createFromTimestamp($occurrence['at'], 'UTC'),
            'data'      => $occurrence['data'],
        ]);
    }

    /** Everybody's observations of an eclipse or transit. */
    public static function observationsOf(array $occurrence): Builder
    {
        $date = Carbon::createFromTimestamp($occurrence['at'], 'UTC')->startOfDay();

        return Observation::query()
            ->where('observations.observed_event', $occurrence['kind'])
            ->whereBetween('observations.observed_on', [
                $date->copy()->subDays(self::DATE_MARGIN)->toDateString(),
                $date->copy()->addDays(self::DATE_MARGIN)->toDateString(),
            ]);
    }

    /**
     * The eclipses and transits with observations, the latest first, each
     * with its numbers of observations and drawings.
     *
     * @return list<array{occurrence: array<string, mixed>, observations: int, drawings: int}>
     */
    public static function observed(): array
    {
        $rows = Observation::query()->toBase()
            ->whereIn('observed_event', self::WITH_PAGE)
            ->whereNotNull('observed_on')
            ->selectRaw('observed_event, observed_on, COUNT(*) as observations, SUM(CASE WHEN has_drawing = 1 THEN 1 ELSE 0 END) as drawings')
            ->groupBy('observed_event', 'observed_on')
            ->get();

        $events = [];
        foreach ($rows as $row) {
            $occurrence = self::occurrence($row->observed_event, substr((string) $row->observed_on, 0, 10));
            if ($occurrence === null) {
                continue;
            }
            $slug = self::slug($occurrence);
            $events[$slug] ??= ['occurrence' => $occurrence, 'observations' => 0, 'drawings' => 0];
            $events[$slug]['observations'] += (int) $row->observations;
            $events[$slug]['drawings'] += (int) $row->drawings;
        }
        usort($events, fn (array $a, array $b) => $b['occurrence']['at'] <=> $a['occurrence']['at']);

        return $events;
    }

    /**
     * Whether an eclipse or transit is going on at the moment (without a
     * moment: on that local date) and, with a location, can be seen there.
     */
    private static function goingOn(array $occurrence, ?int $at, string $date, ?Location $location): bool
    {
        [$from, $until] = self::period($occurrence);
        $placed         = $location !== null && $location->hasValidCoordinates();
        if ($placed && $occurrence['kind'] === 'solar_eclipse') {
            $local = Eclipses::localSolar($occurrence['at'], (float) $location->latitude, (float) $location->longitude);
            if ($local === null || ! $local['visible']) {
                return false;
            }
            [$from, $until] = [$local['begin'], $local['end']];
        }
        if ($at !== null) {
            return $at >= $from - self::MARGIN && $at <= $until + self::MARGIN;
        }
        $timezone = $location?->timezone ?: 'UTC';
        $local    = fn (int $t) => Carbon::createFromTimestamp($t, 'UTC')->setTimezone($timezone)->toDateString();

        return $local($from) <= $date && $date <= $local($until);
    }

    /** @return array{0: int, 1: int} the begin and end of an eclipse or transit */
    public static function period(array $occurrence): array
    {
        $contacts = array_filter($occurrence['data']['contacts'] ?? []);

        // A solar eclipse is on its way over the Earth for up to about six hours
        return $contacts === [] ? [$occurrence['at'] - 3 * 3600, $occurrence['at'] + 3 * 3600] : [min($contacts), max($contacts)];
    }
}

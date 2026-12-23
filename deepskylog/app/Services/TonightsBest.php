<?php

namespace App\Services;

use App\Models\Instrument;
use App\Models\Location;
use App\Models\Observation;
use App\Models\ObservingList;
use App\Models\User;
use App\Services\FieldViews\FieldViewBuilder;
use App\Services\Moon\LunarEphemeris;
use App\Services\Moon\LunarTerminator;
use App\Services\Weather\NightForecast;
use App\Services\Weather\SeeingForecast;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use deepskylog\AstronomyLibrary\Coordinates\GeographicalCoordinates;
use deepskylog\AstronomyLibrary\Magnitude;
use deepskylog\AstronomyLibrary\Targets\Jupiter;
use deepskylog\AstronomyLibrary\Targets\Mars;
use deepskylog\AstronomyLibrary\Targets\Mercury;
use deepskylog\AstronomyLibrary\Targets\Neptune;
use deepskylog\AstronomyLibrary\Targets\Saturn;
use deepskylog\AstronomyLibrary\Targets\Uranus;
use deepskylog\AstronomyLibrary\Targets\Venus;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The objects worth observing in a night, well placed in the dark part of
 * it: "Tonight's best" of the home page, and the observing lists made for a
 * night (Livewire NightListWizard), which choose the options().
 *
 * An observer with a standard telescope and location gets a personal list
 * from their contrast reserves (user_object_metrics): mostly objects they
 * have not seen with that telescope yet, easy ones and a few challenging
 * ones, and a few they have; the objects of the chosen catalogs and lists
 * first, then the most observed ones (by all observers). When the Moon is
 * up or the night stays in twilight (a nautical NightWindow), the sky at
 * each object is brightened with MoonlightSky, its contrast reserve
 * recalculated with that sky and its best moment the one it stands out best
 * against it (MoonlightSky::bestMoment()).
 * With another of their instruments or locations (for()'s $chosen) the
 * contrast reserves are calculated for the night (calculatedReserves()), not
 * stored: only those of the standard equipment are kept up to date.
 * Guests (and observers without that equipment) get the most observed
 * objects that are well placed at the location of the ephemerides. Both get
 * the planets and the bright comets as well, unless left out. The deep-sky
 * objects are spread over the hours chosen (pick()).
 * An observer who chose to use their own detection threshold gets
 * DetectionThreshold::offsetFor() added to the contrast reserves of the
 * deep-sky objects.
 *
 * A standard telescope with a wide field (binoculars, a rich-field telescope
 * with its lowest magnification: at least WIDE_FIELD_DEG) shows large objects
 * best: the objects that fill that field and are easy to see come first
 * (rank()), so M 57 does not top the list of a pair of binoculars.
 *
 * Planets and close double stars need steady air (SeeingForecast, the
 * seeing of the dark hours of the night). On a steady night the close double
 * stars the telescope splits are added on top of the deep-sky objects (so
 * they never push those out) and every planet that is up is on the list; on
 * a poor night chosen double stars closer than CLOSE_DOUBLE_ARCSEC are left
 * out. Planets and close double stars are marked with the seeing.
 *
 * When a Moon lit at least MOON_FRACTION stands at least
 * MIN_SOLAR_SYSTEM_ALTITUDE high in the hours chosen, the deep-sky objects
 * suffer, but the Moon itself is worth a look: up to LUNAR_FEATURES features
 * at the terminator (LunarTerminator::features(), the showpieces first) at
 * the moment the Moon stands highest come on top of the list.
 *
 * Objects behind the local horizon of the location (LocalHorizon) are only
 * taken while they stand above it, at their highest moment there.
 *
 * The list is cached per observer, equipment, night and options; for an
 * observer until they record a new observation.
 */
class TonightsBest
{
    /** Deep-sky objects must get this high (degrees) during the hours chosen. */
    public const MIN_ALTITUDE = 30.0;

    public const MIN_SOLAR_SYSTEM_ALTITUDE = 10.0;

    /** Comets are diffuse: they need more altitude than planets. */
    public const MIN_COMET_ALTITUDE = 20.0;

    /** The number of deep-sky objects of the home page. */
    public const DEEPSKY_COUNT = 15;

    public const MIN_COUNT = 5;

    public const MAX_COUNT = 100;

    /** At most this many deep-sky objects of one type in a list of DEEPSKY_COUNT, for variety. */
    public const MAX_PER_TYPE = 4;

    public const SOLAR_SYSTEM_COUNT = 5;

    public const MAX_COMETS = 2;

    /** The lunar features at the terminator on the list when the Moon is up. */
    public const LUNAR_FEATURES = 5;

    /** A Moon lit at least this much brightens the sky enough to look at it instead. */
    public const MOON_FRACTION = NightForecast::MOON_FRACTION;

    /** The faintest comet on the list without a telescope to judge by. */
    public const POPULAR_COMET_LIMIT = 10.0;

    public const PERIODS = ['night', 'evening', 'midnight', 'morning', 'custom'];

    /** 'none': only objects not seen yet; 'few': a fifth may have been seen; 'any': seen or not. */
    public const SEEN_OPTIONS = ['none', 'few', 'any'];

    /** 'mixed': a third of the new objects challenging, the rest easy. */
    public const DIFFICULTIES = ['mixed', 'easy', 'challenging'];

    /**
     * Types left out unless they are chosen: stars and double stars (a
     * point would top every list; a chosen double star is taken when the
     * telescope splits it, doubleStars()), point sources and supernovae of
     * the past.
     */
    public const EXCLUDED_TYPES = ['AA1STAR', 'DS', 'QUASR', 'SNOVA'];

    /** Catalog errors, never on a list. */
    private const NONEXISTENT_TYPE = 'NONEX';

    /** The objects are spread over parts of the night of about this many hours, */
    private const SLICE_HOURS = 2.0;

    /** and at most this many parts. */
    private const MAX_SLICES = 5;

    /** Below this many personal deep-sky objects, popular ones fill the list. */
    private const MIN_PERSONAL = 10;

    /** Contrast reserves above which an object is easy, or at least visible (ContrastReserveCalculator). */
    private const EASY_ABOVE = 0.5;

    private const VISIBLE_ABOVE = 0.1;

    /**
     * A double star has no contrast reserve: the verdict of
     * DoubleStarResolvability stands in for it, so a chosen double star is
     * easy or challenging like the other objects.
     */
    private const DOUBLE_STAR_RESERVES = ['easy' => 1.1, 'split' => 0.6, 'difficult' => 0.3];

    /**
     * Double stars closer than this (arcseconds) need steady air: on a steady
     * night the ones the telescope splits are added, on a poor night they are
     * left out.
     */
    public const CLOSE_DOUBLE_ARCSEC = 3.0;

    /** On a steady night, one close double star per this many deep-sky objects is added. */
    private const STEADY_DOUBLES_PER = 5;

    /** A widest true field of view (degrees) from which large objects are favoured. */
    public const WIDE_FIELD_DEG = 2.0;

    /**
     * An object whose major axis is less than this part of the field is a
     * small one in it; from FILLS_FIELD up to the whole field it fills it.
     */
    private const SMALL_IN_FIELD = 0.05;

    public const FILLS_FIELD = 0.25;

    /**
     * In a wide field, the weight of filling the field and of a contrast
     * reserve (up to BRIGHT_CAP) against the log10 of the number of
     * observations: a large, easy object observed 30 times comes before a
     * small one observed 1000 times.
     */
    private const FIELD_WEIGHT = 2.0;

    private const BRIGHT_WEIGHT = 0.5;

    private const BRIGHT_CAP = 1.0;

    /** The objects whose contrast reserve is recalculated under the Moon or in the twilight. */
    private const MOON_POOL = 300;

    private const MOON_POOL_CHALLENGING = 150;

    /** The most observed objects considered for a popular list (and the objects of the chosen sources). */
    private const POPULAR_POOL = 2000;

    /** A sky this bright (magnitudes per square arcsecond) only shows bright popular objects. */
    private const BRIGHT_SKY = 20.0;

    private const BRIGHT_SKY_MAX_MAGNITUDE = 9.0;

    private const CACHE_SECONDS = 3600;

    /** While metrics are being calculated, the list is made again soon. */
    private const PENDING_CACHE_SECONDS = 300;

    public const PLANETS = [
        'mercury' => Mercury::class,
        'venus'   => Venus::class,
        'mars'    => Mars::class,
        'jupiter' => Jupiter::class,
        'saturn'  => Saturn::class,
        'uranus'  => Uranus::class,
        'neptune' => Neptune::class,
    ];

    /**
     * The options, completed with the defaults of the home page and limited
     * to valid values.
     *
     * The deep-sky objects are of the types given, else of all types but the
     * EXCLUDED_TYPES; 'count' is their number, the planets and comets
     * (SOLAR_SYSTEM_COUNT at most) and the lunar features ('moon',
     * LUNAR_FEATURES at most) come on top. 'exclude' holds deep-sky
     * objects (objects.name) to leave out: those of the earlier nights of a
     * starparty, so each night gets a list of its own.
     *
     * @return array{night: ?string, period: string, from: ?string, until: ?string, types: list<string>,
     *     sources: list<string>, sources_only: bool, seen: string, difficulty: string, count: int,
     *     deepsky: bool, planets: bool, comets: bool, moon: bool, exclude: list<string>}
     */
    public static function options(array $options = []): array
    {
        $time  = fn ($value) => is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
        $night = $options['night'] ?? null;

        return [
            'night'        => is_string($night) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $night) && strtotime($night) !== false ? $night : null,
            'period'       => in_array($options['period'] ?? null, self::PERIODS, true) ? $options['period'] : 'night',
            'from'         => $time($options['from'] ?? null),
            'until'        => $time($options['until'] ?? null),
            'types'        => array_values(array_unique(array_filter(array_map('strval', (array) ($options['types'] ?? [])), fn (string $type) => $type !== '' && $type !== self::NONEXISTENT_TYPE))),
            'sources'      => array_values(array_unique(array_filter(array_map('strval', (array) ($options['sources'] ?? [])), fn (string $key) => preg_match('/^(catalog:.+|list:\d+)$/', $key) === 1))),
            'sources_only' => (bool) ($options['sources_only'] ?? false),
            'seen'         => in_array($options['seen'] ?? null, self::SEEN_OPTIONS, true) ? $options['seen'] : 'few',
            'difficulty'   => in_array($options['difficulty'] ?? null, self::DIFFICULTIES, true) ? $options['difficulty'] : 'mixed',
            'count'        => max(self::MIN_COUNT, min(self::MAX_COUNT, (int) ($options['count'] ?? self::DEEPSKY_COUNT))),
            'deepsky'      => (bool) ($options['deepsky'] ?? true),
            'planets'      => (bool) ($options['planets'] ?? true),
            'comets'       => (bool) ($options['comets'] ?? true),
            'moon'         => (bool) ($options['moon'] ?? true),
            'exclude'      => array_values(array_unique(array_filter(array_map('strval', (array) ($options['exclude'] ?? [])), fn (string $name) => $name !== ''))),
        ];
    }

    /**
     * The list for the observer (null for a guest), or null when there is no
     * location to calculate it for: the location given (the site of a
     * starparty, which need not be stored), else that of the ephemerides.
     * With an instrument of the observer chosen, a personal list for it from
     * that location, also when they are not the standard ones.
     *
     * @param  array<string, mixed>  $options  see options()
     * @return array{mode: string, night: string, location: ?string, instrument: ?string, latitude: float, field: ?float,
     *     seeing: ?array{index: float, class: string, arcsec: string}, steady_doubles: int,
     *     dark: ?array{from: string, until: string, twilight: string}, period: ?array{from: string, until: string},
     *     moon: ?array{fraction: float, from: string, until: string}, objects: list<array<string, mixed>>, pending: bool}|null
     */
    public static function for(?User $user, array $options = [], ?Location $location = null, ?Instrument $chosen = null): ?array
    {
        $location ??= Location::forEphemerides($user);
        if (! $location || ! $location->hasValidCoordinates()) {
            return null;
        }
        $options    = self::options($options);
        $timezone   = EphemerisDate::timezone($location);
        $night      = $options['night'] ?? EphemerisDate::chosen($timezone) ?? EphemerisDate::today($timezone);
        $instrument = $user ? self::instrument($user, $location) : null;
        $lensId     = $instrument ? $user->standardLensId() : null;
        // other equipment than the standard one, whose contrast reserves are stored
        $calculate = $user && $chosen && (float) $chosen->aperture_mm > 0 && (int) $chosen->id !== (int) $instrument?->id;
        if ($calculate) {
            $instrument = $chosen;
            $lensId     = $chosen->lens_id ? (int) $chosen->lens_id : null;
        }
        $field = $instrument ? self::wideField($instrument, $user, $lensId) : null;
        // the observer's own detection threshold, when they chose to use it
        $offset = $instrument ? DetectionThreshold::offsetFor($user) : 0.0;
        // a seeing forecast not cached yet is fetched after the response, and changes the key
        $seeing = SeeingForecast::forNight((float) $location->latitude, (float) $location->longitude, $night, $timezone, fetch: false);

        // v2: a magnitude of 0 is unknown (ContrastReserveCalculator::target()); v4: the field of view; v5: the seeing; v6: the twilight; v7: the lunar features
        $key = 'tonights_best:v8:'.md5(json_encode([
            $user?->id, $instrument?->id, $location->id, (float) $location->latitude, (float) $location->longitude, $location->horizon, $lensId, $field, $seeing, $night, $timezone, $options, $offset,
            // a new observation changes what the observer has seen
            $user ? DB::table('observations')->where('observer_username', $user->username)->max('id') : null,
            // a change of the instrument or the sky changes the contrast reserves calculated here
            ...($calculate ? [[$instrument->aperture_mm, $instrument->focal_length_mm, $instrument->fixedMagnification, $instrument->instrument_type_id, $location->getSqm()]] : []),
        ]));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $result = (new self($user, $location, $instrument, $lensId, $field, $seeing, $night, $timezone, $options, $offset, $calculate))->build();
        Cache::put($key, $result, $result['pending'] ? self::PENDING_CACHE_SECONDS : self::CACHE_SECONDS);

        return $result;
    }

    /**
     * Make an observing list of the observer with the objects of a result of
     * for(), in the order to observe them: the deep-sky objects, planets,
     * comets and lunar features, under the names the list tables match on (search_index.name),
     * each with its moment. Null when there are none.
     */
    public static function createList(User $owner, array $result, ?string $name = null, bool $public = false): ?ObservingList
    {
        $names = collect($result['objects'] ?? [])->map(fn (array $object) => $object['list_name'] ?? $object['name']);
        if ($names->isEmpty()) {
            return null;
        }
        // the moment to observe each object, when the result knows its time zone
        $timezone = $result['timezone'] ?? null;
        $details  = $timezone === null ? [] : collect($result['objects'])
            ->mapWithKeys(fn (array $object) => [($object['list_name'] ?? $object['name']) => ['at' => $object['timestamp'] ?? null]])
            ->all();

        return ObservingList::createWithObjects($owner, trim((string) $name) ?: self::listName($result), $names, self::listDescription($result), $public, $details, [
            'night'       => $timezone === null ? null : $result['night'],
            'timezone'    => $timezone,
            'location_id' => $result['location_id'] ?? null,
        ]);
    }

    /**
     * The default name of a list made for the night of the result.
     */
    public static function listName(array $result): string
    {
        return __('Night of :date', ['date' => Carbon::parse($result['night'])->locale(app()->getLocale())->isoFormat('LL')]);
    }

    /**
     * What a list made for the night of the result was made for.
     */
    public static function listDescription(array $result): string
    {
        $parts = [__('Made for the night of :date.', ['date' => Carbon::parse($result['night'])->locale(app()->getLocale())->isoFormat('LL')])];
        if ($result['period'] ?? null) {
            $parts[] = __('The objects are well placed between :from and :until.', $result['period']);
        }
        $parts[] = $result['mode'] === 'personal'
            ? __('Chosen for :instrument from :location.', ['instrument' => $result['instrument'], 'location' => $result['location']])
            : __('Chosen for a latitude of :latitude°.', ['latitude' => $result['latitude']]);
        if ($result['field'] ?? null) {
            $parts[] = __('Large objects that fill the field of view of :field° come first.', ['field' => $result['field']]);
        }
        if ($result['seeing'] ?? null) {
            $parts[] = __('Seeing forecast: :seeing (:arcsec).', ['seeing' => SeeingForecast::label($result['seeing']['class']), 'arcsec' => $result['seeing']['arcsec']]);
        }
        if ($result['moon'] ?? null) {
            $parts[] = __('The Moon is :fraction% illuminated.', ['fraction' => (int) round($result['moon']['fraction'] * 100)]);
        }

        return implode(' ', $parts);
    }

    /**
     * The widest true field of view (degrees) of the telescope with the
     * observer's eyepieces (ContrastReserveCalculator::fields(), else
     * estimated from the magnification), or its own field (binoculars,
     * finders), when it is at least WIDE_FIELD_DEG. Null for a telescope
     * without eyepieces: its generic magnifications say nothing of its field.
     */
    public static function wideField(Instrument $instrument, User $user, ?int $lensId): ?float
    {
        $lensFactor     = ContrastReserveCalculator::lensFactor($lensId);
        $magnifications = ContrastReserveCalculator::magnifications($instrument, $user, $lensFactor);
        if (array_merge(...array_values($magnifications)) === [] && (float) $instrument->fixedMagnification <= 0 && ! $instrument->isBinocular()) {
            return null;
        }
        $fields = ContrastReserveCalculator::fields($instrument, $magnifications, $lensFactor);
        $widest = 0.0;
        foreach (array_keys($magnifications) as $magnification) {
            $widest = max($widest, $fields[$magnification] ?? $instrument->apparentFieldOfViewDeg() / max(1, (int) $magnification));
        }

        return $widest >= self::WIDE_FIELD_DEG ? $widest : null;
    }

    /**
     * The standard telescope, when the list can be made for it: the
     * location is the observer's standard location and the telescope has an
     * aperture.
     */
    public static function instrument(User $user, Location $location): ?Instrument
    {
        $instrument = $user->standardInstrument;

        return $instrument && $location->exists && (int) $user->stdlocation === (int) $location->id && (float) $instrument->aperture_mm > 0
            ? $instrument
            : null;
    }

    /** The dark hours of the night. */
    private ?NightWindow $dark;

    /** The hours chosen of them. */
    private ?NightWindow $window = null;

    private ?MoonlightSky $moon = null;

    private float $darkSqm;

    /** @var array<string, string> 'table|key' (lower case) => 'seen' or 'seen_other' */
    private array $seen = [];

    /** @var array<string, true> the objects of the chosen catalogs and lists */
    private array $priority = [];

    /** @var array<string, true> the objects to leave out (options 'exclude') */
    private array $excluded = [];

    private bool $pending = false;

    /** The local horizon of the location. */
    private ?LocalHorizon $horizon = null;

    private function __construct(
        private ?User $user,
        private Location $location,
        private ?Instrument $instrument,
        private ?int $lensId,
        /** The widest true field of view (degrees) of the telescope, when at least WIDE_FIELD_DEG. */
        private ?float $field,
        /** The seeing of the dark hours (SeeingForecast::forNight()), when forecast. */
        private ?array $seeing,
        private string $night,
        private string $timezone,
        private array $options,
        /** Added to the contrast reserves of the deep-sky objects: DetectionThreshold::offsetFor(). */
        private float $offset = 0.0,
        /** Whether the contrast reserves are calculated here, as the equipment is not the standard one. */
        private bool $calculate = false,
    ) {
        $this->dark     = NightWindow::for((float) $location->latitude, (float) $location->longitude, $night, $timezone);
        $this->horizon  = LocalHorizon::forLocation($location);
        $sqm            = $location->getSqm();
        $this->darkSqm  = is_numeric($sqm) && (float) $sqm > 0 ? (float) $sqm : Magnitude::nelmToSqm(FieldViewBuilder::DEFAULT_NELM);
        $this->excluded = array_fill_keys($options['exclude'], true);
    }

    private function build(): array
    {
        $result = [
            'mode'           => $this->instrument ? 'personal' : 'popular',
            'night'          => $this->night,
            'location'       => $this->instrument ? html_entity_decode((string) $this->location->name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
            'instrument'     => $this->instrument ? html_entity_decode((string) $this->instrument->name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
            'latitude'       => round((float) $this->location->latitude),
            'timezone'       => $this->timezone,
            'location_id'    => $this->location->id,
            'field'          => $this->field !== null ? round($this->field, 1) : null,
            'seeing'         => $this->seeing,
            'steady_doubles' => 0,
            'dark'           => null,
            'period'         => null,
            'moon'           => null,
            'objects'        => [],
            'pending'        => false,
        ];
        if ($this->dark === null) {
            return $result;
        }
        $result['dark'] = ['from' => $this->time($this->dark->start), 'until' => $this->time($this->dark->end), 'twilight' => $this->dark->twilight];
        if ($this->dark->astronomical) {
            $result['dark'] += ['dark_from' => $this->time($this->dark->astronomical[0]), 'dark_until' => $this->time($this->dark->astronomical[1])];
        }

        $this->window = $this->period();
        if ($this->window === null) {
            return $result;
        }
        $result['period'] = ['from' => $this->time($this->window->start), 'until' => $this->time($this->window->end)];

        $this->moon = new MoonlightSky($this->window, (float) $this->location->longitude, (float) ($this->location->elevation ?? 0.0));
        if ($up = $this->moon->upBetween()) {
            $result['moon'] = ['fraction' => round($this->moon->illuminatedFraction(), 2), 'from' => $this->time($up[0]), 'until' => $this->time($up[1])];
        }
        $moonlight = $this->moon;
        if (! $this->moon->brightens()) {
            $this->moon = null;
        }
        $this->seen     = $this->seenTargets();
        $this->priority = $this->sourceObjects();

        $count   = $this->options['count'];
        $deepsky = $this->instrument && $this->options['deepsky'] ? $this->personalDeepsky() : [];
        // with calculated contrast reserves every object was judged: none to fill in
        if ($this->options['deepsky'] && ! $this->calculate && (count($deepsky) < min($count, self::MIN_PERSONAL) || ($this->pending && count($deepsky) < $count))) {
            $chosen  = array_column($deepsky, 'name');
            $popular = array_filter($this->popularDeepsky(), fn (array $object) => ! in_array($object['name'], $chosen, true));
            if ($this->instrument) {
                // Objects with a contrast reserve were judged already: only the ones still being calculated fill in.
                $judged = DB::table('user_object_metrics as m')
                    ->where(fn (Builder $query) => $this->joinMetricsWhere($query))
                    ->whereIn('m.object_name', array_column($popular, 'name'))
                    ->pluck('m.object_name')
                    ->flip();
                // Double stars were judged by whether the telescope splits them (doubleStars())
                $popular = array_filter($popular, fn (array $object) => ! isset($judged[$object['name']]) && ContrastReserveCalculator::appliesTo($object['type_code']));
            }
            $deepsky = array_merge($deepsky, $this->pick(array_values($popular), $count - count($deepsky), $deepsky));
        }
        // On a steady night close double stars, on top of the deep-sky objects
        // of all kinds (chosen double stars are among those already).
        if ($this->seeingClass() === 'steady' && $this->instrument && $this->options['deepsky'] && $this->options['types'] === [] && ! $this->options['sources_only']) {
            $doubles                  = $this->steadyDoubles($deepsky);
            $deepsky                  = array_merge($deepsky, $doubles);
            $result['steady_doubles'] = count($doubles);
        }

        $objects = array_merge(
            $deepsky,
            $this->options['planets'] || $this->options['comets'] ? $this->solarSystem() : [],
            $this->options['moon'] ? $this->lunarFeatures($moonlight) : [],
        );
        // in the order to observe them
        usort($objects, fn (array $a, array $b) => [$a['timestamp'], $a['name']] <=> [$b['timestamp'], $b['name']]);
        // the moment for the field views
        $result['objects'] = array_map(fn (array $object) => [...$object, 'moment' => Carbon::createFromTimestamp($object['timestamp'], $this->timezone)->format('Y-m-d\TH:i')], $objects);
        $result['pending'] = $this->pending;

        return $result;
    }

    /**
     * The hours chosen of the dark part of the night: all of it, a third of
     * it (evening, around midnight, morning), or from and until a time.
     */
    private function period(): ?NightWindow
    {
        $dark  = $this->dark;
        $third = intdiv($dark->end - $dark->start, 3);

        return match ($this->options['period']) {
            'evening'  => $dark->between($dark->start, $dark->start + $third),
            'midnight' => $dark->between($dark->start + $third, $dark->end - $third),
            'morning'  => $dark->between($dark->end - $third, $dark->end),
            'custom'   => $dark->between($this->moment($this->options['from'], $dark->start), $this->moment($this->options['until'], $dark->end)),
            default    => $dark,
        };
    }

    /**
     * The timestamp of a time of the night: times after noon fall on the
     * evening of the night, earlier times on the next morning.
     */
    private function moment(?string $time, int $default): int
    {
        if ($time === null) {
            return $default;
        }
        $date = (int) substr($time, 0, 2) >= 12 ? $this->night : Carbon::parse($this->night)->addDay()->toDateString();

        return Carbon::parse($date.' '.$time, $this->timezone)->getTimestamp();
    }

    /**
     * The deep-sky objects of the observer's list, from their contrast
     * reserves with the telescope; queues the missing ones of the standard
     * telescope.
     *
     * @return list<array<string, mixed>>
     */
    private function personalDeepsky(): array
    {
        $candidates = $this->calculate ? $this->calculatedReserves() : [];
        $rows       = $this->calculate ? [] : $this->objectQuery()
            ->join('user_object_metrics as m', fn (JoinClause $join) => $this->joinMetrics($join))
            ->leftJoin('object_observation_stats as s', 's.object_name', '=', 'o.name')
            ->where('m.contrast_reserve', '>', self::VISIBLE_ABOVE - $this->offset)
            ->get(['o.name', 'o.slug', 'o.type', 'o.ra', 'o.decl', 'o.mag', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation', 'm.contrast_reserve', 's.observations']);
        foreach ($rows as $row) {
            if (! isset($candidates[$row->name]) && $this->allowed($row->name) && ($object = $this->placed($row))) {
                $object['contrast_reserve'] = (float) $row->contrast_reserve + $this->offset;
                $candidates[$row->name]     = $object;
            }
        }
        if (in_array('DS', $this->options['types'], true)) {
            foreach ($this->doubleStars() as $name => $object) {
                $candidates[$name] ??= $object;
            }
        }
        if (! $this->calculate) {
            $this->queueMissingMetrics();
        }

        $candidates = array_values($candidates);
        if ($this->moon) {
            $candidates = $this->underTheMoon($candidates);
        }
        foreach ($candidates as &$object) {
            $object['category'] = ContrastReserveCalculator::category($object['contrast_reserve']);
        }
        unset($object);

        // The objects of the chosen sources first, then the ones observed
        // most by all observers (the showpieces); in a wide field the large,
        // easy ones (rank()).
        usort($candidates, $this->byPriority(...));
        $count      = $this->options['count'];
        $difficulty = $this->options['difficulty'];
        $maxSeen    = $this->maxSeen();
        $new        = array_values(array_filter($candidates, fn (array $object) => $this->options['seen'] === 'any' || $object['status'] !== 'seen'));
        $seen       = array_values(array_filter($candidates, fn (array $object) => $object['status'] === 'seen' && $object['contrast_reserve'] > self::EASY_ABOVE));
        $easy       = array_values(array_filter($new, fn (array $object) => $object['contrast_reserve'] > self::EASY_ABOVE));
        $hard       = array_values(array_filter($new, fn (array $object) => $object['contrast_reserve'] <= self::EASY_ABOVE));
        $allowed    = match ($difficulty) {
            'easy'        => $easy,
            'challenging' => $hard,
            default       => $new,
        };

        $newCount  = $count - $maxSeen;
        $hardCount = $difficulty === 'mixed' ? (int) round($newCount / 3) : 0;
        $picked    = $this->pick($difficulty === 'challenging' ? $hard : $easy, $newCount - $hardCount, []);
        $picked    = array_merge($picked, $this->pick($hard, $hardCount, $picked));
        $picked    = array_merge($picked, $this->pick($allowed, $newCount - count($picked), $picked));
        $picked    = array_merge($picked, $this->pick($seen, $maxSeen, $picked));

        // Too few seen objects: more new ones.
        return array_merge($picked, $this->pick($allowed, $count - count($picked), $picked));
    }

    /**
     * The well placed objects the telescope shows from the location, with
     * the contrast reserve the stored metrics would have (at the highest
     * altitude they reach, under the location's dark sky).
     *
     * @return array<string, array<string, mixed>>
     */
    private function calculatedReserves(): array
    {
        $candidates     = [];
        $magnifications = ContrastReserveCalculator::magnifications($this->instrument, $this->user, ContrastReserveCalculator::lensFactor($this->lensId));
        $rows           = $this->objectQuery()
            ->where('o.type', '<>', 'DS')
            // without a magnitude an object has no contrast reserve
            ->where('o.mag', '!=', 0)
            ->where('o.mag', '<', 99)
            ->leftJoin('object_observation_stats as s', 's.object_name', '=', 'o.name')
            ->get(['o.name', 'o.slug', 'o.type', 'o.ra', 'o.decl', 'o.mag', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation', 's.observations']);
        foreach ($rows as $row) {
            if (isset($candidates[$row->name]) || ! $this->allowed($row->name) || ! ($object = $this->placed($row))) {
                continue;
            }
            $reserve = ContrastReserveCalculator::calculate(
                ContrastReserveCalculator::target($row->diam1, $row->diam2, $row->mag),
                $this->instrument,
                $this->location,
                $this->user,
                1.0,
                $magnifications,
                $this->darkSqm,
                ContrastReserveCalculator::highestAltitude($row->decl, $this->location)
            )['contrast_reserve'];
            if ($reserve !== null && $reserve > self::VISIBLE_ABOVE - $this->offset) {
                $object['contrast_reserve'] = $reserve + $this->offset;
                $candidates[$row->name]     = $object;
            }
        }

        return $candidates;
    }

    /**
     * The most observed deep-sky objects that are well placed, for guests
     * and observers without a standard telescope, and the objects of the
     * chosen sources.
     *
     * @return list<array<string, mixed>>
     */
    private function popularDeepsky(): array
    {
        $columns = ['o.name', 'o.slug', 'o.type', 'o.ra', 'o.decl', 'o.mag', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation', 's.observations'];
        $rows    = $this->options['sources_only'] ? collect() : $this->objectQuery()
            ->join('object_observation_stats as s', 's.object_name', '=', 'o.name')
            ->orderByDesc('s.observations')
            ->orderBy('o.name')
            ->limit(self::POPULAR_POOL)
            ->get($columns);
        foreach (array_chunk(array_slice(array_keys($this->priority), 0, self::POPULAR_POOL), 500) as $names) {
            $rows = $rows->concat($this->objectQuery()
                ->leftJoin('object_observation_stats as s', 's.object_name', '=', 'o.name')
                ->whereIn('o.name', $names)
                ->get($columns));
        }

        $candidates = [];
        foreach ($rows as $row) {
            if (isset($candidates[$row->name]) || ! $this->allowed($row->name) || ! ($object = $this->placed($row))) {
                continue;
            }
            if ($this->moon) {
                $object = $this->bestMoment($object);
                $bright = (float) $row->mag > 0 && (float) $row->mag <= self::BRIGHT_SKY_MAX_MAGNITUDE;
                if ($object === null || ($object['sqm'] < self::BRIGHT_SKY && ! $bright)) {
                    continue;
                }
            }
            $candidates[$row->name] = $object;
        }

        $candidates = array_values($candidates);
        usort($candidates, $this->byPriority(...));
        $count   = $this->options['count'];
        $maxSeen = $this->maxSeen();
        $new     = array_values(array_filter($candidates, fn (array $object) => $this->options['seen'] === 'any' || $object['status'] !== 'seen'));
        $seen    = array_values(array_filter($candidates, fn (array $object) => $object['status'] === 'seen'));
        $picked  = $this->pick($new, $count - $maxSeen, []);
        $picked  = array_merge($picked, $this->pick($seen, $maxSeen, $picked));

        return array_merge($picked, $this->pick($new, $count - count($picked), $picked));
    }

    /**
     * How many objects the observer has seen may be on the list (with 'any'
     * they are new ones).
     */
    private function maxSeen(): int
    {
        return $this->options['seen'] === 'few' && $this->user ? max(1, (int) round($this->options['count'] / 5)) : 0;
    }

    /**
     * Whether the object may be on the list: not one to leave out, and with
     * sources_only, only the objects of the chosen sources.
     */
    private function allowed(string $name): bool
    {
        return ! isset($this->excluded[$name]) && (! $this->options['sources_only'] || isset($this->priority[$name]));
    }

    /**
     * The objects that can get high enough at the latitude, of the chosen
     * types (or the $types given), with their type and constellation.
     *
     * @param  list<string>|null  $types
     */
    private function objectQuery(?array $types = null): Builder
    {
        $latitude = (float) $this->location->latitude;
        $types ??= $this->options['types'];

        return DB::table('objects as o')
            ->leftJoin('deepskytypes as t', 't.code', '=', 'o.type')
            ->leftJoin('constellations as c', 'c.id', '=', 'o.con')
            ->when(
                $types !== [],
                fn (Builder $query) => $query->whereIn('o.type', $types),
                fn (Builder $query) => $query->whereNotIn('o.type', [...self::EXCLUDED_TYPES, self::NONEXISTENT_TYPE])
            )
            ->whereBetween('o.decl', [$latitude - (90.0 - self::MIN_ALTITUDE), $latitude + (90.0 - self::MIN_ALTITUDE)]);
    }

    private function joinMetrics(JoinClause $join): JoinClause
    {
        return $this->joinMetricsWhere($join->on('m.object_name', '=', 'o.name'));
    }

    /**
     * The metrics (m) of the observer's equipment.
     */
    private function joinMetricsWhere(Builder $query): Builder
    {
        return $query
            ->where('m.user_id', $this->user->id)
            ->where('m.instrument_id', $this->instrument->id)
            ->where('m.location_id', $this->location->id)
            ->when($this->lensId === null, fn ($query) => $query->whereNull('m.lens_id'), fn ($query) => $query->where('m.lens_id', $this->lensId));
    }

    /**
     * The double stars the standard telescope splits, with the contrast
     * reserve of their verdict (DOUBLE_STAR_RESERVES); with $close only
     * those closer than CLOSE_DOUBLE_ARCSEC. A close pair is marked with the
     * seeing, and left out on a poor night.
     *
     * @return array<string, array<string, mixed>>
     */
    private function doubleStars(bool $close = false): array
    {
        $candidates = [];
        $rows       = $this->objectQuery(['DS'])
            ->when($close, fn (Builder $query) => $query->where('o.diam1', '>', 0)->where('o.diam1', '<', self::CLOSE_DOUBLE_ARCSEC))
            ->leftJoin('object_observation_stats as s', 's.object_name', '=', 'o.name')
            ->get(['o.name', 'o.slug', 'o.type', 'o.ra', 'o.decl', 'o.mag', 'o.subr', 'o.pa', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation', 's.observations']);
        $magnifications = ContrastReserveCalculator::magnifications($this->instrument, $this->user, ContrastReserveCalculator::lensFactor($this->lensId));
        foreach ($rows as $row) {
            if (isset($candidates[$row->name]) || ! $this->allowed($row->name) || ! ($object = $this->placed($row))) {
                continue;
            }
            $split   = DoubleStarResolvability::forObject($row, $this->instrument, $this->location, $this->user, 1.0, $magnifications);
            $reserve = self::DOUBLE_STAR_RESERVES[$split['verdict'] ?? ''] ?? null;
            $isClose = $split !== null && $split['separation'] < self::CLOSE_DOUBLE_ARCSEC;
            if ($reserve === null || ($isClose && $this->seeingClass() === 'poor')) {
                continue;
            }
            $object['contrast_reserve'] = $reserve;
            $object['seeing']           = $isClose ? $this->seeingMark() : null;
            $candidates[$row->name]     = $object;
        }

        return $candidates;
    }

    /**
     * The close double stars added on a steady night: one per
     * STEADY_DOUBLES_PER deep-sky objects, of the difficulty chosen, those
     * not seen yet first, then the objects of the chosen sources and the most
     * observed; spread over the night like the others (pick()).
     *
     * @param  list<array<string, mixed>>  $chosen  the deep-sky objects
     * @return list<array<string, mixed>>
     */
    private function steadyDoubles(array $chosen): array
    {
        $doubles = array_filter($this->doubleStars(close: true), fn (array $object) => match (true) {
            $this->options['seen']       === 'none' && $object['status'] === 'seen' => false,
            $this->options['difficulty'] === 'easy'                                 => $object['contrast_reserve'] > self::EASY_ABOVE,
            $this->options['difficulty'] === 'challenging'                          => $object['contrast_reserve'] <= self::EASY_ABOVE,
            default                                                                 => true,
        });
        $doubles = array_map(fn (array $object) => [...$object, 'category' => ContrastReserveCalculator::category($object['contrast_reserve'])], array_values($doubles));
        usort($doubles, fn (array $a, array $b) => [$b['status'] !== 'seen', $b['priority'], $b['observations']] <=> [$a['status'] !== 'seen', $a['priority'], $a['observations']]);

        return $this->pick($doubles, max(1, (int) round($this->options['count'] / self::STEADY_DOUBLES_PER)), $chosen);
    }

    /** The class of the seeing forecast of the night (SeeingForecast::CLASSES), or null. */
    private function seeingClass(): ?string
    {
        return $this->seeing['class'] ?? null;
    }

    /**
     * The mark of the objects that need steady air (planets, close double
     * stars): 'steady' or 'poor', null on an average night or without a
     * forecast.
     */
    private function seeingMark(): ?string
    {
        return in_array($this->seeingClass(), ['steady', 'poor'], true) ? $this->seeingClass() : null;
    }

    /**
     * Queue the metrics of the objects that are well placed in the hours
     * chosen but have none for this equipment yet.
     */
    private function queueMissingMetrics(): void
    {
        $missing = $this->objectQuery()
            ->where('o.type', '<>', 'DS')
            ->leftJoin('user_object_metrics as m', fn (JoinClause $join) => $this->joinMetrics($join))
            ->whereNull('m.id')
            ->get(['o.name', 'o.ra', 'o.decl'])
            ->filter(fn ($row) => $this->allowed($row->name) && $this->highest((float) $row->ra * 15.0, (float) $row->decl, self::MIN_ALTITUDE) !== null)
            ->pluck('name');
        if ($missing->isEmpty()) {
            return;
        }

        $token         = ObjectMetricsQueue::queueMissing($this->user->id, $this->instrument->id, $this->location->id, $this->lensId, $missing);
        $this->pending = ObjectMetricsQueue::pending($token);
    }

    /**
     * The objects (objects.name) of the chosen catalogs and observing lists;
     * only lists the observer may see.
     *
     * @return array<string, true>
     */
    private function sourceObjects(): array
    {
        $catalogs = [];
        $lists    = [];
        foreach ($this->options['sources'] as $key) {
            [$type, $value] = explode(':', $key, 2);
            if ($type === 'catalog') {
                $catalogs[] = $value;
            } else {
                $lists[] = (int) $value;
            }
        }

        $names = collect();
        if ($catalogs !== []) {
            $names = $names->concat(DB::table('objectnames')->whereIn('catalog', $catalogs)->distinct()->pluck('objectname'));
        }
        if ($lists !== []) {
            $visible = DB::table('observing_lists')
                ->whereIn('id', $lists)
                ->where(fn (Builder $query) => $query->where('public', true)->when($this->user, fn (Builder $query) => $query->orWhere('owner_user_id', $this->user->id)))
                ->pluck('id');
            $names = $names->concat(DB::table('observing_list_items')->whereIn('observing_list_id', $visible)->distinct()->pluck('object_name'));
        }

        return $names->mapWithKeys(fn ($name) => [(string) $name => true])->all();
    }

    /**
     * The highest altitude of the point in the hours chosen and its moment,
     * while it stands at least $minAltitude high and above the local
     * horizon; null when it never does.
     *
     * @return array{altitude: float, timestamp: int}|null
     */
    private function highest(float $raDeg, float $decDeg, float $minAltitude): ?array
    {
        if ($this->horizon?->blocksAbove($minAltitude)) {
            return $this->horizon->highest($this->window, $raDeg, $decDeg, $minAltitude);
        }
        $highest = $this->window->highest($raDeg, $decDeg);

        return $highest['altitude'] >= $minAltitude ? $highest : null;
    }

    /**
     * The entry of a deep-sky object at its highest moment of the hours
     * chosen, or null when it does not get high enough.
     */
    private function placed(object $row): ?array
    {
        $ra      = (float) $row->ra * 15.0;
        $highest = $this->highest($ra, (float) $row->decl, self::MIN_ALTITUDE);
        if ($highest === null) {
            return null;
        }

        return [
            'kind'             => 'deepsky',
            'name'             => (string) $row->name,
            'slug'             => (string) ($row->slug ?: Str::slug((string) $row->name)),
            'type'             => $row->type_name ?: (string) $row->type,
            'type_code'        => (string) $row->type,
            'constellation'    => $row->constellation,
            'magnitude'        => is_numeric($row->mag) && (float) $row->mag > 0 && (float) $row->mag < 99 ? round((float) $row->mag, 1) : null,
            'raw_magnitude'    => $row->mag,
            'ra'               => $ra,
            'decl'             => (float) $row->decl,
            'diam1'            => $row->diam1 ?? null,
            'diam2'            => $row->diam2 ?? null,
            'field_fraction'   => $this->fieldFraction($row),
            'altitude'         => (int) round($highest['altitude']),
            'timestamp'        => $highest['timestamp'],
            'time'             => $this->time($highest['timestamp']),
            'sqm'              => null,
            'contrast_reserve' => null,
            'category'         => null,
            'observations'     => (int) ($row->observations ?? 0),
            'priority'         => isset($this->priority[$row->name]),
            'status'           => $this->status('objects', (string) $row->name),
            'seeing'           => null,
        ];
    }

    /**
     * The part of the wide field (WIDE_FIELD_DEG) the major axis of the
     * object takes up; null without a wide field or a size, and for a double
     * star, whose diam1 is its separation.
     */
    private function fieldFraction(object $row): ?float
    {
        if ($this->field === null || ! ContrastReserveCalculator::appliesTo((string) $row->type)) {
            return null;
        }
        $size = max((float) ($row->diam1 ?? 0), (float) ($row->diam2 ?? 0)) / 3600.0;

        return $size > 0 ? $size / $this->field : null;
    }

    /**
     * How well an object of that part of the field fills it: 0 for a small
     * one (up to SMALL_IN_FIELD), rising to 1 at FILLS_FIELD, 1 up to the
     * whole field, then down to 0.5 for an object twice as large as the
     * field, of which only a part is seen.
     */
    private static function fieldFit(?float $fraction): float
    {
        return match (true) {
            $fraction === null || $fraction <= self::SMALL_IN_FIELD => 0.0,
            $fraction < self::FILLS_FIELD                           => ($fraction - self::SMALL_IN_FIELD) / (self::FILLS_FIELD - self::SMALL_IN_FIELD),
            $fraction <= 1.0                                        => 1.0,
            default                                                 => max(0.5, 1.0 - 0.5 * ($fraction - 1.0)),
        };
    }

    /**
     * The candidates with the Moon up or in a twilight night: of the best
     * ones, the contrast reserve at their best moment, recalculated for the
     * sky the Moon and the twilight light. Objects that are no longer
     * visible drop out.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function underTheMoon(array $candidates): array
    {
        usort($candidates, $this->byPriority(...));
        $pool = array_slice($candidates, 0, self::MOON_POOL);
        $hard = array_values(array_filter(array_slice($candidates, self::MOON_POOL), fn (array $object) => $object['contrast_reserve'] <= self::EASY_ABOVE));
        $pool = array_merge($pool, array_slice($hard, 0, self::MOON_POOL_CHALLENGING));

        $magnifications = ContrastReserveCalculator::magnifications($this->instrument, $this->user, ContrastReserveCalculator::lensFactor($this->lensId));
        $visible        = [];
        foreach ($pool as $object) {
            $object = $this->bestMoment($object);
            if ($object === null) {
                continue;
            }
            if ($object['sqm'] < $this->darkSqm - 0.05 && ContrastReserveCalculator::appliesTo($object['type_code'])) {
                $reserve = ContrastReserveCalculator::calculate(
                    ContrastReserveCalculator::target($object['diam1'], $object['diam2'], $object['raw_magnitude']),
                    $this->instrument,
                    $this->location,
                    $this->user,
                    1.0,
                    $magnifications,
                    $object['sqm'],
                    $object['altitude']
                )['contrast_reserve'];
                if ($reserve === null) {
                    continue;
                }
                $object['contrast_reserve'] = $reserve + $this->offset;
            }
            if ($object['contrast_reserve'] > self::VISIBLE_ABOVE) {
                $visible[] = $object;
            }
        }

        return $visible;
    }

    /**
     * The objects of the chosen sources first, then the most observed
     * objects, then the highest contrast reserve; in a wide field by rank().
     */
    private function byPriority(array $a, array $b): int
    {
        if ($this->field !== null) {
            return [$b['priority'], $this->rank($b), $b['observations']] <=> [$a['priority'], $this->rank($a), $a['observations']];
        }

        return [$b['priority'], $b['observations'], $b['contrast_reserve']] <=> [$a['priority'], $a['observations'], $a['contrast_reserve']];
    }

    /**
     * How good an object is for a wide field: the log10 of its number of
     * observations, plus FIELD_WEIGHT for filling the field (fieldFit()) and
     * BRIGHT_WEIGHT per unit of contrast reserve (up to BRIGHT_CAP).
     */
    private function rank(array $object): float
    {
        return log10(1 + $object['observations'])
            + self::FIELD_WEIGHT  * self::fieldFit($object['field_fraction'] ?? null)
            + self::BRIGHT_WEIGHT * min(self::BRIGHT_CAP, max(0.0, (float) ($object['contrast_reserve'] ?? 0)));
    }

    /**
     * The object at the moment it stands out best against the sky while it
     * is high enough (MoonlightSky::bestMoment()), with the sky brightness
     * then.
     */
    private function bestMoment(array $object): ?array
    {
        $best = $this->moon->bestMoment($object['ra'], $object['decl'], $this->darkSqm, self::MIN_ALTITUDE, $this->horizon);
        if ($best === null) {
            return null;
        }

        return [...$object, 'timestamp' => $best['timestamp'], 'time' => $this->time($best['timestamp']), 'sqm' => $best['sqm'], 'altitude' => (int) round($best['altitude'])];
    }

    /**
     * Up to $count objects of the list, leaving out the ones already chosen
     * and the types that have their share already: MAX_PER_TYPE of
     * DEEPSKY_COUNT objects, no limit when only one type was chosen or for
     * the objects of the chosen sources.
     *
     * The objects are spread over the hours chosen: each next one comes from
     * the part of the night (slice()) with the fewest objects so far, the
     * first of the list there. Without this, the most observed objects that
     * stand highest at the start of the dark hours would fill the list.
     *
     * @param  list<array<string, mixed>>  $objects
     * @param  list<array<string, mixed>>  $chosen
     * @return list<array<string, mixed>>
     */
    private function pick(array $objects, int $count, array $chosen): array
    {
        $perType = count($this->options['types']) === 1
            ? PHP_INT_MAX
            : max(self::MAX_PER_TYPE, (int) ceil($this->options['count'] * self::MAX_PER_TYPE / self::DEEPSKY_COUNT));
        $names  = array_flip(array_column($chosen, 'name'));
        $types  = array_count_values(array_column($chosen, 'type_code'));
        $filled = array_fill(0, $this->slices(), 0);
        foreach ($chosen as $object) {
            $filled[$this->slice($object['timestamp'])]++;
        }

        // The objects of each part of the night, in the order of the list.
        $queues = [];
        foreach ($objects as $object) {
            if (! isset($names[$object['name']])) {
                $queues[$this->slice($object['timestamp'])][] = $object;
            }
        }

        $picked = [];
        while (count($picked) < $count && $queues !== []) {
            $slice = null;
            foreach (array_keys($queues) as $candidate) {
                if ($slice === null || $filled[$candidate] < $filled[$slice]) {
                    $slice = $candidate;
                }
            }
            $object = array_shift($queues[$slice]);
            if ($queues[$slice] === []) {
                unset($queues[$slice]);
            }
            // the objects of the chosen sources do not count for the variety
            if (isset($names[$object['name']]) || (! ($object['priority'] ?? false) && ($types[$object['type_code']] ?? 0) >= $perType)) {
                continue;
            }
            $picked[]                    = $object;
            $names[$object['name']]      = true;
            $types[$object['type_code']] = ($types[$object['type_code']] ?? 0) + 1;
            $filled[$slice]++;
        }

        return $picked;
    }

    /**
     * The number of parts the hours chosen are cut in to spread the objects:
     * about SLICE_HOURS each, at most MAX_SLICES.
     */
    private function slices(): int
    {
        $hours = ($this->window->end - $this->window->start) / 3600.0;

        return max(1, min(self::MAX_SLICES, (int) round($hours / self::SLICE_HOURS)));
    }

    /** The part of the hours chosen a moment (timestamp) falls in. */
    private function slice(int $timestamp): int
    {
        $slices = $this->slices();
        $length = max(1, $this->window->end - $this->window->start) / $slices;

        return max(0, min($slices - 1, (int) floor(($timestamp - $this->window->start) / $length)));
    }

    /**
     * The planets and the bright comets above MIN_SOLAR_SYSTEM_ALTITUDE
     * (MIN_COMET_ALTITUDE) in the hours chosen, of the kinds chosen (with
     * sources_only, only the ones of the chosen lists): the brightest comets
     * first, then the planets from bright to faint; on a steady night all
     * planets that are up.
     *
     * @return list<array<string, mixed>>
     */
    private function solarSystem(): array
    {
        $cometLimit = self::POPULAR_COMET_LIMIT;
        if ($this->instrument) {
            $nelm = $this->location->getNelm((float) ($this->user->fstOffset ?? 0));
            $nelm = is_numeric($nelm) && $nelm > 0 ? (float) $nelm : FieldViewBuilder::DEFAULT_NELM;
            // a comet is diffuse: some magnitudes brighter than the faintest star
            $cometLimit = TelescopicLimitingMagnitude::forInstrument($nelm, $this->instrument) - 3.0;
        }

        $comets  = [];
        $planets = [];
        foreach (self::bodies($this->night) as $body) {
            if (! $this->options[$body['kind'] === 'comet' ? 'comets' : 'planets'] || ! $this->allowed($body['list_name'])) {
                continue;
            }
            if ($body['kind'] === 'comet' && ($body['magnitude'] === null || $body['magnitude'] > $cometLimit)) {
                continue;
            }
            $highest = $this->highest($body['ra'], $body['decl'], $body['kind'] === 'comet' ? self::MIN_COMET_ALTITUDE : self::MIN_SOLAR_SYSTEM_ALTITUDE);
            if ($highest === null) {
                continue;
            }
            $object = [
                'kind'             => $body['kind'],
                'name'             => $body['name'],
                'list_name'        => $body['list_name'],
                'slug'             => $body['slug'],
                'type'             => $body['kind'] === 'comet' ? 'Comet' : 'Planet',
                'type_code'        => $body['kind'],
                'constellation'    => null,
                'magnitude'        => $body['magnitude'] === null ? null : round($body['magnitude'], 1),
                'altitude'         => (int) round($highest['altitude']),
                'timestamp'        => $highest['timestamp'],
                'time'             => $this->time($highest['timestamp']),
                'sqm'              => null,
                'contrast_reserve' => null,
                'category'         => null,
                'status'           => $this->status($body['kind'] === 'comet' ? 'cometobjects' : 'planets', (string) $body['key']),
                'seeing'           => $body['kind'] === 'planet' ? $this->seeingMark() : null,
            ];
            if ($body['kind'] === 'comet') {
                $comets[] = $object;
            } else {
                $planets[] = $object;
            }
        }
        $byMagnitude = fn (array $a, array $b) => ($a['magnitude'] ?? 99) <=> ($b['magnitude'] ?? 99);
        usort($comets, $byMagnitude);
        usort($planets, $byMagnitude);

        if ($this->seeingClass() === 'steady') {
            return array_merge(array_slice($comets, 0, self::MAX_COMETS), $planets);
        }

        $chosen = array_slice($comets, 0, self::MAX_COMETS);
        $chosen = array_merge($chosen, array_slice($planets, 0, self::SOLAR_SYSTEM_COUNT - count($chosen)));

        return array_merge($chosen, array_slice($comets, self::MAX_COMETS, self::SOLAR_SYSTEM_COUNT - count($chosen)));
    }

    /**
     * The lunar features at the terminator (LunarTerminator::features(), the
     * showpieces first) at the moment the Moon stands highest in the hours
     * chosen, LUNAR_FEATURES at most, when it is lit at least MOON_FRACTION
     * and stands at least MIN_SOLAR_SYSTEM_ALTITUDE high then: a Moon that
     * spoils the deep-sky objects. With sources_only, only the features of
     * the chosen lists.
     *
     * @return list<array<string, mixed>>
     */
    private function lunarFeatures(MoonlightSky $moonlight): array
    {
        $highest = $moonlight->highest();
        if ($highest === null || $highest['altitude'] < self::MIN_SOLAR_SYSTEM_ALTITUDE || $moonlight->illuminatedFraction() < self::MOON_FRACTION) {
            return [];
        }

        $features = [];
        foreach (LunarTerminator::features(LunarEphemeris::at($highest['timestamp'])) as $feature) {
            if (! $this->allowed($feature['name'])) {
                continue;
            }
            $features[] = [
                'kind'      => 'lunar',
                'name'      => $feature['name'],
                'list_name' => $feature['name'],
                'slug'      => $feature['slug'] ?: $feature['name'],
                // the English label of LunarTerminator::typeLabel(), translated by the views
                'type'             => in_array($feature['type'], ['crater', 'mare', 'mountain', 'valley'], true) ? ucfirst($feature['type']) : 'Other',
                'type_code'        => 'lunar',
                'constellation'    => null,
                'magnitude'        => null,
                'altitude'         => (int) round($highest['altitude']),
                'timestamp'        => $highest['timestamp'],
                'time'             => $this->time($highest['timestamp']),
                'sqm'              => null,
                'contrast_reserve' => null,
                'category'         => null,
                'status'           => $feature['slug'] ? $this->status('lunar_features', (string) $feature['slug']) : ($this->user ? 'new' : null),
                // the relief at the terminator needs steady air as much as the planets
                'seeing' => $this->seeingMark(),
            ];
            if (count($features) >= self::LUNAR_FEATURES) {
                break;
            }
        }

        return $features;
    }

    /**
     * The planets and the comets brighter than magnitude 13 with their
     * positions (degrees) and magnitudes at midnight (UT) of the night, the
     * same for every location and cached for the night.
     *
     * list_name is the name an observing list holds it under.
     *
     * @return list<array{kind: string, name: string, list_name: string, slug: string, key: string, ra: float, decl: float, magnitude: ?float}>
     */
    public static function bodies(string $night): array
    {
        return Cache::remember('tonights_best:bodies:v3:'.$night, 6 * 3600, function () use ($night) {
            $date   = Carbon::parse($night, 'UTC')->addDay()->startOfDay();
            $geo    = new GeographicalCoordinates(0.0, 0.0);
            $bodies = [];

            $slugs = DB::table('planets')->pluck('slug', 'name')->mapWithKeys(fn ($slug, $name) => [mb_strtolower((string) $slug) => [(string) $name, (string) $slug]]);
            foreach (self::PLANETS as $slug => $class) {
                try {
                    $planet = new $class();
                    $planet->calculateEquatorialCoordinates($date->copy(), $geo, 0.0);
                    $coordinates       = $planet->getEquatorialCoordinatesToday();
                    [$name, $pageSlug] = $slugs[$slug] ?? [ucfirst($slug), $slug];
                    $bodies[]          = [
                        'kind'      => 'planet',
                        'name'      => $name,
                        'list_name' => $name,
                        'slug'      => $pageSlug,
                        'key'       => $pageSlug,
                        'ra'        => (float) $coordinates->getRA()->getCoordinate() * 15.0,
                        'decl'      => (float) $coordinates->getDeclination()->getCoordinate(),
                        'magnitude' => (float) $planet->magnitude($date->copy()),
                    ];
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            foreach (DB::table('cometobjects')->get(['id', 'name', 'slug']) as $comet) {
                try {
                    $elements = CometCoordinates::orbitalElements($comet->name);
                    $target   = $elements ? CometCoordinates::target($elements) : null;
                    if (! $target) {
                        continue;
                    }
                    $magnitude = CometCoordinates::magnitude($target, $date);
                    if ($magnitude === null || $magnitude > 13.0) {
                        continue;
                    }
                    $coordinates = CometCoordinates::calculate($target, $date, $geo);
                    if (! is_finite((float) $coordinates->getRA()->getCoordinate()) || ! is_finite((float) $coordinates->getDeclination()->getCoordinate())) {
                        continue;
                    }
                    $bodies[] = [
                        'kind'      => 'comet',
                        'name'      => html_entity_decode((string) $comet->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'list_name' => (string) $comet->name,
                        'slug'      => (string) ($comet->slug ?: Str::slug((string) $comet->name)),
                        'key'       => (string) $comet->id,
                        'ra'        => (float) $coordinates->getRA()->getCoordinate() * 15.0,
                        'decl'      => (float) $coordinates->getDeclination()->getCoordinate(),
                        'magnitude' => $magnitude,
                    ];
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $bodies;
        });
    }

    /**
     * What the observer has seen, per target: with the telescope of the
     * list ('seen'), or only with other instruments ('seen_other'; without a
     * telescope every observation counts as 'seen'). Observations of objects
     * that were not seen do not count.
     *
     * @return array<string, string>
     */
    private function seenTargets(): array
    {
        if (! $this->user) {
            return [];
        }
        $instrumentId = $this->instrument?->id;
        $rows         = DB::table('observations')
            ->where('observer_username', $this->user->username)
            ->whereIn('target_table', ['objects', 'cometobjects', 'planets', 'lunar_features'])
            ->whereNotExists(function (Builder $details) {
                $details->selectRaw('1')
                    ->from('deepsky_observation_details')
                    ->whereColumn('deepsky_observation_details.observation_id', 'observations.id')
                    ->where('deepsky_observation_details.visibility', Observation::VISIBILITY_NOT_SEEN);
            })
            ->groupBy('target_table', 'target_key')
            ->selectRaw('target_table, target_key, MAX(CASE WHEN instrument_id = ? THEN 1 ELSE 0 END) as with_instrument', [$instrumentId ?? 0])
            ->get();

        $seen = [];
        foreach ($rows as $row) {
            $seen[$row->target_table.'|'.mb_strtolower((string) $row->target_key)] = $instrumentId === null || $row->with_instrument ? 'seen' : 'seen_other';
        }

        return $seen;
    }

    /**
     * 'seen', 'seen_other' or 'new' for an observer, null for a guest.
     */
    private function status(string $table, string $key): ?string
    {
        if (! $this->user) {
            return null;
        }

        return $this->seen[$table.'|'.mb_strtolower($key)] ?? 'new';
    }

    private function time(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, $this->timezone)->format('H:i');
    }
}

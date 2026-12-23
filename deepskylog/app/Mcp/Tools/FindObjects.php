<?php

namespace App\Mcp\Tools;

use App\Livewire\NightListWizard;
use App\Mcp\Support\McpData;
use App\Models\Instrument;
use App\Models\Location;
use App\Models\User;
use App\Services\ContrastReserveCalculator;
use App\Services\DoubleStarResolvability;
use App\Services\EquipmentGain;
use App\Services\ObjectSources;
use App\Services\SeasonalVisibility;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The deep-sky objects that meet criteria (search-objects finds them by
 * name). The cheap criteria go first, in the query and on the names; only
 * what is left gets a contrast reserve, calculated here as get-object does
 * (at the highest altitude, a dark sky) and not read from
 * user_object_metrics, which only holds the standard equipment. All 50,000
 * objects take a few seconds, a constellation or a catalogue far less.
 */
#[Description('Find deep-sky objects by criteria: type, constellation, catalogue or observing list, magnitude, size, separation (double stars), seen or drawn by the observer, the month they are well placed in, and how well one of the observer\'s telescopes shows them (contrast reserve, or for a double star whether it is split). Each object comes with that contrast reserve, best magnification and whether it was seen. Use this instead of calling get-object for many objects; search-objects finds an object by its name, get-tonights-best picks objects for one night. create-observing-list saves the result as a list.')]
#[IsReadOnly]
class FindObjects extends Tool
{
    public const MAX_LIMIT = 100;

    public const DEFAULT_LIMIT = 25;

    /** the contrast reserve above which an object is at most this difficult (ContrastReserveCalculator's categories) */
    public const VISIBLE = ['questionable' => -0.2, 'difficult' => EquipmentGain::VISIBLE_ABOVE, 'quite_difficult' => 0.35, 'easy' => 0.5, 'very_easy' => 1.0];

    /** the verdicts of a double star that count as shown, per value of visible */
    private const SPLIT = [
        'questionable'    => ['easy', 'split', 'difficult'],
        'difficult'       => ['easy', 'split', 'difficult'],
        'quite_difficult' => ['easy', 'split'],
        'easy'            => ['easy', 'split'],
        'very_easy'       => ['easy'],
    ];

    public const SEEN = ['any', 'unseen', 'seen', 'undrawn'];

    public const SORTS = ['popularity', 'magnitude', 'contrast_reserve', 'size', 'name'];

    /** never found: errors of the old catalogues, and rows without a type */
    private const EXCLUDED_TYPES = ['NONEX', ''];

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'types'             => ['nullable', 'array'],
            'types.*'           => ['string', 'in:' . implode(',', array_keys(self::types()))],
            'constellations'    => ['nullable', 'array', 'max:88'],
            'constellations.*'  => ['string', 'max:40'],
            'catalog'           => ['nullable', 'string', 'max:40', 'prohibits:list_id'],
            'list_id'           => ['nullable', 'integer'],
            'magnitude_min'     => ['nullable', 'numeric'],
            'magnitude_max'     => ['nullable', 'numeric'],
            'size_min_arcmin'   => ['nullable', 'numeric', 'min:0'],
            'size_max_arcmin'   => ['nullable', 'numeric', 'min:0'],
            'separation_min'    => ['nullable', 'numeric', 'min:0'],
            'separation_max'    => ['nullable', 'numeric', 'min:0'],
            'seen'              => ['nullable', 'string', 'in:' . implode(',', self::SEEN)],
            'well_placed_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'visible'           => ['nullable', 'string', 'in:' . implode(',', array_keys(self::VISIBLE))],
            'instrument_id'     => ['nullable', 'integer'],
            'location_id'       => ['nullable', 'integer'],
            'sort'              => ['nullable', 'string', 'in:' . implode(',', self::SORTS)],
            'limit'             => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_LIMIT],
            'offset'            => ['nullable', 'integer', 'min:0'],
        ]);
        $user    = $request->user();
        $visible = $validated['visible']           ?? null;
        $month   = $validated['well_placed_month'] ?? null;
        $sort    = $validated['sort']              ?? 'popularity';
        $limit   = (int) ($validated['limit'] ?? self::DEFAULT_LIMIT);
        $offset  = (int) ($validated['offset'] ?? 0);

        $instrument = McpData::instrument($user, $validated['instrument_id'] ?? null);
        $location   = McpData::location($user, $validated['location_id'] ?? null);
        if (($validated['instrument_id'] ?? null) && ! $instrument) {
            return Response::error('That instrument is not one of the observer\'s. get-my-profile lists their instruments.');
        }
        if (($validated['location_id'] ?? null) && ! $location) {
            return Response::error('That location is not one of the observer\'s. get-my-profile lists their locations.');
        }
        $calculates = $instrument !== null && $location !== null && $location->hasValidCoordinates()
                                           && (float) $instrument->aperture_mm > 0 && is_numeric($location->getSqm());
        if (($visible !== null || $sort === 'contrast_reserve') && ! $calculates) {
            return Response::error('This needs a telescope with an aperture and a location with coordinates and a sky brightness; pass instrument_id and location_id, or leave out visible and the sort on contrast_reserve.');
        }
        if ($month !== null && ! $location?->hasValidCoordinates()) {
            return Response::error('well_placed_month needs a location with coordinates; pass location_id.');
        }

        [$constellations, $unknown] = $this->constellations($validated['constellations'] ?? []);
        if ($unknown !== []) {
            return Response::error('Unknown constellation: ' . implode(', ', $unknown) . '. Use the three-letter code ("LEO") or the English name.');
        }

        $designations = null;
        if (! empty($validated['catalog']) || ! empty($validated['list_id'])) {
            $source = ObjectSources::find(! empty($validated['list_id'])
                ? 'list:' . (int) $validated['list_id']
                : 'catalog:' . mb_strtolower(trim($validated['catalog'])), $user);
            if ($source === null) {
                return Response::error(! empty($validated['list_id'])
                    ? 'That observing list is not one of the observer\'s or one they subscribed to.'
                    : 'DeepskyLog has no catalogue called "' . $validated['catalog'] . '". Catalogue names are the prefixes of object names, such as M, NGC, IC, Caldwell, H400, Arp, Hickson, Sh 2, Abell.');
            }
            $designations = ObjectSources::objects($source)->mapWithKeys(fn (array $row) => [mb_strtolower($row['object_name']) => $row['display_name']]);
        }

        // keyed on the name, as unique() compares every row with every other (5 s for all objects)
        $rows = $this->query($validated, $constellations)->get()->keyBy('name');
        if ($designations !== null) {
            $rows = $rows->filter(fn ($row) => $designations->has(mb_strtolower($row->name)));
        }

        $seen  = EquipmentGain::seenObjectNames($user);
        $drawn = ($validated['seen'] ?? null) === 'undrawn' ? $this->drawnNames($user) : [];
        $rows  = $rows->filter(fn ($row) => match ($validated['seen'] ?? 'any') {
            'unseen'  => ! isset($seen[mb_strtolower($row->name)]),
            'seen'    => isset($seen[mb_strtolower($row->name)]),
            'undrawn' => ! isset($drawn[mb_strtolower($row->name)]),
            default   => true,
        });

        if ($month !== null) {
            $timezone = EphemerisDate::timezone($location);
            $today    = Carbon::now($timezone);
            $seasons  = SeasonalVisibility::for($location, $today->year, $today->month, $timezone);
            $rows     = $rows->filter(fn ($row) => is_numeric($row->ra) && is_numeric($row->decl)
                                                                        && $seasons->isWellPlaced((float) $row->ra * 15.0, (float) $row->decl, (int) $month));
        }

        $shown     = null;
        $uncertain = 0;
        if ($visible !== null || $sort === 'contrast_reserve') {
            $shown = $this->visibilities($rows, $instrument, $location, $user);
            if ($visible !== null) {
                $uncertain = $rows->filter(fn ($row) => $shown[$row->name] === null)->count();
                $rows      = $rows->filter(fn ($row) => $this->isShown($shown[$row->name], $visible));
            }
        }

        $rows = $this->sorted($rows, $sort, $shown ?? [])->values();
        $page = $rows->slice($offset, $limit)->values();
        $shown ??= $calculates ? $this->visibilities($page, $instrument, $location, $user) : [];

        return Response::structured(array_filter([
            'total'      => $rows->count(),
            'offset'     => $offset,
            'returned'   => $page->count(),
            'instrument' => $calculates ? McpData::plain($instrument->fullName()) : null,
            'location'   => $calculates || $month !== null ? McpData::plain($location->name) : null,
            'note'       => $uncertain > 0 ? "{$uncertain} other objects meet the other criteria but have no known magnitude, size or separation, so DeepskyLog can't say whether the telescope shows them." : null,
            'objects'    => $page->map(fn ($row) => $this->present($row, $shown[$row->name] ?? null, isset($seen[mb_strtolower($row->name)]), $designations))->all(),
        ], fn ($value) => $value !== null));
    }

    /**
     * The kinds of objects and their type codes: those of the night list
     * wizard, and the ones it leaves out.
     *
     * @return array<string, list<string>>
     */
    public static function types(): array
    {
        return NightListWizard::TYPE_GROUPS + ['stars' => ['AA1STAR'], 'quasars' => ['QUASR'], 'supernovae' => ['SNOVA']];
    }

    /**
     * @param  list<string>  $names
     * @return array{0: list<string>, 1: list<string>}  the codes, and the names that are no constellation
     */
    private function constellations(array $names): array
    {
        if ($names === []) {
            return [[], []];
        }
        $known = [];
        foreach (DB::table('constellations')->get(['id', 'name']) as $row) {
            $known[mb_strtolower($row->id)] = $known[mb_strtolower($row->name)] = $row->id;
        }
        $codes = $unknown = [];
        foreach ($names as $name) {
            $code                       = $known[mb_strtolower(trim($name))] ?? null;
            $code === null ? $unknown[] = $name : $codes[] = $code;
        }

        return [array_values(array_unique($codes)), $unknown];
    }

    private function query(array $criteria, array $constellations): \Illuminate\Database\Query\Builder
    {
        $types = array_merge(...array_map(fn (string $type) => self::types()[$type], array_values($criteria['types'] ?? [])) ?: [[]]);
        $given = fn (string $key) => isset($criteria[$key]);

        return DB::table('objects as o')
            ->leftJoin('deepskytypes as t', 't.code', '=', 'o.type')
            ->leftJoin('constellations as c', 'c.id', '=', 'o.con')
            ->leftJoin('object_observation_stats as s', 's.object_name', '=', 'o.name')
            ->whereNotIn('o.type', self::EXCLUDED_TYPES)
            ->when($types !== [], fn ($q) => $q->whereIn('o.type', $types))
            ->when($constellations !== [], fn ($q) => $q->whereIn('o.con', $constellations))
            // 99.9 is a magnitude that is not known
            ->when($given('magnitude_min') || $given('magnitude_max'), fn ($q) => $q->where('o.mag', '<', 99))
            ->when($given('magnitude_min'), fn ($q) => $q->where('o.mag', '>=', $criteria['magnitude_min']))
            ->when($given('magnitude_max'), fn ($q) => $q->where('o.mag', '<=', $criteria['magnitude_max']))
            // diam1 is in arcseconds: the size of an object (some have the major axis in diam2), the separation of a double star
            ->when($given('size_min_arcmin') || $given('size_max_arcmin'), fn ($q) => $q->where('o.type', '!=', 'DS')->where('o.diam1', '>', 0))
            ->when($given('size_min_arcmin'), fn ($q) => $q->where(fn ($size) => $size->where('o.diam1', '>=', $criteria['size_min_arcmin'] * 60)->orWhere('o.diam2', '>=', $criteria['size_min_arcmin'] * 60)))
            ->when($given('size_max_arcmin'), fn ($q) => $q->where('o.diam1', '<=', $criteria['size_max_arcmin'] * 60)
                ->where(fn ($size) => $size->whereNull('o.diam2')->orWhere('o.diam2', '<=', $criteria['size_max_arcmin'] * 60)))
            ->when($given('separation_min') || $given('separation_max'), fn ($q) => $q->where('o.type', 'DS')->where('o.diam1', '>', 0))
            ->when($given('separation_min'), fn ($q) => $q->where('o.diam1', '>=', $criteria['separation_min']))
            ->when($given('separation_max'), fn ($q) => $q->where('o.diam1', '<=', $criteria['separation_max']))
            ->select(['o.name', 'o.slug', 'o.type', 'o.ra', 'o.decl', 'o.mag', 'o.subr', 'o.pa', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation', 's.observations']);
    }

    /**
     * How the telescope shows each object, by name: the contrast reserve, or
     * the verdict of a double star; null when it can't be calculated.
     *
     * @return array<string, array<string, mixed>|null>
     */
    private function visibilities(Collection $rows, Instrument $instrument, Location $location, User $user): array
    {
        $lensFactor     = ContrastReserveCalculator::lensFactor($instrument->lens_id);
        $magnifications = ContrastReserveCalculator::magnifications($instrument, $user, $lensFactor);
        $result         = [];
        foreach ($rows as $row) {
            if (! ContrastReserveCalculator::appliesTo($row->type)) {
                $split              = DoubleStarResolvability::forObject($row, $instrument, $location, $user, $lensFactor, $magnifications);
                $result[$row->name] = $split === null ? null : [
                    'verdict'       => ($split['not_visible'] ?? false) ? 'never_rises' : $split['verdict'],
                    'magnification' => $split['magnification'],
                ];

                continue;
            }
            $altitude = ContrastReserveCalculator::highestAltitude($row->decl, $location);
            $calc     = ContrastReserveCalculator::calculate(
                ContrastReserveCalculator::target($row->diam1, $row->diam2, $row->mag),
                $instrument,
                $location,
                $user,
                $lensFactor,
                $magnifications,
                altitude: $altitude
            );
            $result[$row->name] = $calc['category'] === null ? null : $calc;
        }

        return $result;
    }

    private function isShown(?array $visibility, string $visible): bool
    {
        if ($visibility === null) {
            return false;
        }
        if (isset($visibility['verdict'])) {
            return in_array($visibility['verdict'], self::SPLIT[$visible], true);
        }

        return $visibility['contrast_reserve'] !== null && $visibility['contrast_reserve'] > self::VISIBLE[$visible];
    }

    /**
     * What is not known goes last; equal values by popularity, then name.
     */
    private function sorted(Collection $rows, string $sort, array $shown): Collection
    {
        $value = fn ($row) => match ($sort) {
            'magnitude'        => is_numeric($row->mag) && (float) $row->mag < 99 ? (float) $row->mag : INF,
            'contrast_reserve' => -($shown[$row->name]['contrast_reserve'] ?? -INF),
            // the separation of a double star is no size
            'size'  => $row->type === 'DS' ? 0 : -max((float) $row->diam1, (float) $row->diam2),
            default => 0,
        };
        $keys = $rows->mapWithKeys(fn ($row) => [$row->name => [$value($row), $sort === 'name' ? 0 : -(int) $row->observations]])->all();

        return $rows->sort(fn ($a, $b) => $keys[$a->name] <=> $keys[$b->name] ?: strnatcasecmp($a->name, $b->name));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row, ?array $visibility, bool $seen, ?Collection $designations): array
    {
        $isDouble    = ! ContrastReserveCalculator::appliesTo($row->type);
        $magnitude   = fn ($value) => is_numeric($value) && (float) $value < 99 ? round((float) $value, 1) : null;
        $designation = $designations?->get(mb_strtolower($row->name));

        return array_filter([
            'name'                       => $row->name,
            'designation'                => $designation !== $row->name ? $designation : null,
            'type'                       => $row->type_name ?: $row->type,
            'constellation'              => $row->constellation,
            'magnitude'                  => $magnitude($row->mag),
            'companion_magnitude'        => $isDouble ? $magnitude($row->subr) : null,
            'separation_arcsec'          => $isDouble && (float) $row->diam1 > 0 ? round((float) $row->diam1, 1) : null,
            'size_arcmin'                => $isDouble ? null : McpData::size($row->diam1, $row->diam2),
            'contrast_reserve'           => isset($visibility['contrast_reserve']) ? round($visibility['contrast_reserve'], 2) : null,
            'difficulty'                 => $visibility['category']      ?? null,
            'split'                      => $visibility['verdict']       ?? null,
            'best_magnification'         => $visibility['magnification'] ?? null,
            'seen_by_me'                 => $seen,
            'observations_in_deepskylog' => (int) $row->observations,
            'url'                        => McpData::objectUrl($row->slug),
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, true>
     */
    private function drawnNames(User $user): array
    {
        return McpData::seen(McpData::observations($user))
            ->where('observations.target_type', 'deepsky')
            ->where('observations.has_drawing', true)
            ->distinct()->pluck('observations.target_name')
            ->mapWithKeys(fn ($name) => [mb_strtolower((string) $name) => true])->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'types'             => $schema->array()->items($schema->string()->enum(array_keys(self::types())))->description('Only these kinds of objects (default: all).'),
            'constellations'    => $schema->array()->items($schema->string())->description('Only in these constellations: three-letter codes ("LEO") or English names.'),
            'catalog'           => $schema->string()->description('Only objects of this catalogue ("M", "NGC", "Caldwell", "H400", "Arp", "Hickson").'),
            'list_id'           => $schema->integer()->description('Or only the objects of this observing list (from list-my-observing-lists).'),
            'magnitude_min'     => $schema->number()->description('Not brighter than this magnitude.'),
            'magnitude_max'     => $schema->number()->description('Not fainter than this magnitude.'),
            'size_min_arcmin'   => $schema->number()->min(0)->description('Major axis of at least this many arcminutes (leaves double stars out).'),
            'size_max_arcmin'   => $schema->number()->min(0)->description('Major axis of at most this many arcminutes (leaves double stars out).'),
            'separation_min'    => $schema->number()->min(0)->description('Only double stars at least this many arcseconds apart.'),
            'separation_max'    => $schema->number()->min(0)->description('Only double stars at most this many arcseconds apart.'),
            'seen'              => $schema->string()->enum(self::SEEN)->description('unseen: not seen by the observer yet; seen; undrawn: seen or not, but never drawn; any (default).'),
            'well_placed_month' => $schema->integer()->min(1)->max(12)->description('Only objects well placed in the dark hours of this month (1-12) at the location.'),
            'visible'           => $schema->string()->enum(array_keys(self::VISIBLE))->description('Only objects the telescope shows at least this well at their highest under a dark sky without Moon: "difficult" is everything that is visible, "easy" what is easy or very easy. For double stars: difficult includes barely split pairs, easy only clearly split ones.'),
            'instrument_id'     => $schema->integer()->description('One of the observer\'s instruments (default: the standard telescope).'),
            'location_id'       => $schema->integer()->description('One of the observer\'s locations (default: the standard location).'),
            'sort'              => $schema->string()->enum(self::SORTS)->description('popularity (default): most observed in DeepskyLog first; magnitude: brightest first; contrast_reserve: easiest first (double stars last); size: largest first; name.'),
            'limit'             => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('At most this many (default ' . self::DEFAULT_LIMIT . '); total says how many there are.'),
            'offset'            => $schema->integer()->min(0)->description('Skip this many, to page through the results.'),
        ];
    }
}

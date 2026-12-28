<?php

namespace App\Livewire;

use App\Support\SchemaColumns;
use App\Livewire\Concerns\LimitsExportRows;
use App\Models\SearchIndex;
use App\Models\Atlas;
use App\Models\DeepskyType;
use App\Models\ObservingList;
use App\Services\ActiveObservingListService;
use App\Services\ObjectObservationStatistics;
use App\Services\ObservationComparison;
use App\Services\DoubleStarResolvability;
use App\Services\SeasonalVisibility;
use App\Services\Observations\SketchChoices;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Components\SetUp\Exportable;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;
use App\Jobs\ComputeContrastReserveForObject;

#[Lazy]
class AdvancedObjectSearchTable extends PowerGridComponent
{
    use \App\Livewire\Concerns\ExportsInTableOrder;
    use LimitsExportRows;

    public string $tableName = 'advanced-search-results-table';
    public string $primaryKey = 'search_index_id';
    public string $sortField = 'display_name';
    public bool $showAddColumn = true;

    // ── Filter parameters passed from the results page ────────────────────
    public array $constellations = [];
    public array $objectTypes = [];
    public array $objectCategories = [];
    public array $catalogsInclude = [];
    public array $catalogsExclude = [];
    public string $magMin = '';
    public string $magMax = '';
    public string $subrMin = '';
    public string $subrMax = '';
    // Also match objects whose magnitude / surface brightness is unknown.
    public bool $magUnknown = false;
    public bool $subrUnknown = false;
    public string $diam1Min = '';
    public string $diam1Max = '';
    public string $diam2Min = '';
    public string $diam2Max = '';
    public string $ratioMin = '';
    public string $ratioMax = '';
    public string $contrastReserveMin = '';
    public string $contrastReserveMax = '';
    public string $raMin = '';
    public string $raMax = '';
    public string $declMin = '';
    public string $declMax = '';
    public string $observingStatus = 'all';
    public array $observingLists = [];
    public string $observingListsMode = 'in';
    // [the chosen ids joined, the ones the viewer may see] of viewableObservingListIds()
    private ?array $viewableListIds = null;
    public array $nameSearchCatalogs = [];
    public string $nameSearchNumber = '';
    public string $nameText = '';
    public string $descriptionText = '';
    public string $descriptionMode = 'and';
    public string $atlasCode = '';
    public string $atlasPageSpec = '';
    public string $atlasPageMin = '';
    public string $atlasPageMax = '';
    // Compare my observations (see ObservationComparison)
    public string $compareBy = '';
    public string $compareSeen = '';
    public string $compareNotSeen = '';
    public string $compareSqm = '';
    public string $compareSkyDirection = ObservationComparison::SKY_POOR_NOT_DARK;
    // Observing list only: the month (1–12) its objects have to be well placed in (SeasonalVisibility), 0 = any
    public int $wellPlacedMonth = 0;
    // Double stars the observer's standard telescope splits ('split') or does not split yet ('not_split'), '' = any
    public string $doubleStars = '';
    // Objects with a sketch of the week and/or month (SketchChoices kinds), or 'none', '' = any
    public string $sketches = '';

    // ── CR / best-mag dedup flags ─────────────────────────────────────────
    public bool $bestMagUpsertedThisLoad = false;
    public bool $crUpsertedThisLoad = false;
    public bool $hasPendingCalculations = false;
    private ?bool $canModifyActiveListCached = null;

    private ?array $cachedEyepieces = null;
    // [list id, SeasonalVisibility or null] of seasons(); PowerGrid's mount() asks before the list is set
    private ?array $seasons = null;
    // The slugs of doubleStarSlugs(), once per request
    private ?array $doubleStarSlugs = null;
    // [list id, planned times or null] of plannedTimes()
    private ?array $plannedTimes = null;
    public int $refreshTick = 0;

    public function mount(array $filters = [], ?bool $showAddColumn = null): void
    {
        if ($showAddColumn !== null) {
            $this->showAddColumn = $showAddColumn;
        }

        $this->constellations = array_map('strval', (array) ($filters['constellations'] ?? []));
        $this->objectTypes = array_map('strval', (array) ($filters['object_types'] ?? []));
        $this->objectCategories = array_map('strval', (array) ($filters['object_categories'] ?? []));
        $this->catalogsInclude = array_map('strval', (array) ($filters['catalogs_include'] ?? []));
        $this->catalogsExclude = array_map('strval', (array) ($filters['catalogs_exclude'] ?? []));
        $this->magMin = (string) ($filters['mag_min'] ?? '');
        $this->magMax = (string) ($filters['mag_max'] ?? '');
        $this->subrMin = (string) ($filters['subr_min'] ?? '');
        $this->subrMax = (string) ($filters['subr_max'] ?? '');
        $this->magUnknown = (bool) ($filters['mag_unknown'] ?? false);
        $this->subrUnknown = (bool) ($filters['subr_unknown'] ?? false);
        $this->diam1Min = (string) ($filters['diam1_min'] ?? '');
        $this->diam1Max = (string) ($filters['diam1_max'] ?? '');
        $this->diam2Min = (string) ($filters['diam2_min'] ?? '');
        $this->diam2Max = (string) ($filters['diam2_max'] ?? '');
        $this->ratioMin = (string) ($filters['ratio_min'] ?? '');
        $this->ratioMax = (string) ($filters['ratio_max'] ?? '');
        $this->contrastReserveMin = (string) ($filters['cr_min'] ?? '');
        $this->contrastReserveMax = (string) ($filters['cr_max'] ?? '');
        $this->raMin = (string) ($filters['ra_min'] ?? '');
        $this->raMax = (string) ($filters['ra_max'] ?? '');
        $this->declMin = (string) ($filters['decl_min'] ?? '');
        $this->declMax = (string) ($filters['decl_max'] ?? '');
        $this->observingStatus = (string) ($filters['observing_status'] ?? 'all');
        $this->observingLists = array_values(array_filter(array_map('strval', (array) ($filters['observing_lists'] ?? []))));
        $listsMode = (string) ($filters['observing_lists_mode'] ?? 'in');
        $this->observingListsMode = in_array($listsMode, ['in', 'not_in'], true) ? $listsMode : 'in';

        $rawNameCatalogs = $filters['name_search_catalogs'] ?? ($filters['name_search_catalog'] ?? []);
        if (!is_array($rawNameCatalogs)) {
            $rawNameCatalogs = [$rawNameCatalogs];
        }
        $this->nameSearchCatalogs = array_values(array_filter(array_map('strval', $rawNameCatalogs), fn($v) => $v !== ''));
        $this->nameSearchNumber = (string) ($filters['name_search_number'] ?? '');
        $this->nameText = (string) ($filters['name_text'] ?? '');
        $this->descriptionText = (string) ($filters['description_text'] ?? '');
        $mode = (string) ($filters['description_mode'] ?? 'and');
        $this->descriptionMode = in_array($mode, ['and', 'or'], true) ? $mode : 'and';
        $this->atlasCode = (string) ($filters['atlas_code'] ?? '');
        $this->atlasPageSpec = (string) ($filters['atlas_page_spec'] ?? '');
        $this->atlasPageMin = (string) ($filters['atlas_page_min'] ?? '');
        $this->atlasPageMax = (string) ($filters['atlas_page_max'] ?? '');
        $this->compareBy = (string) ($filters['compare_by'] ?? '');
        $this->compareSeen = (string) ($filters['compare_seen'] ?? '');
        $this->compareNotSeen = (string) ($filters['compare_not_seen'] ?? '');
        $this->compareSqm = (string) ($filters['compare_sqm'] ?? '');
        $direction = (string) ($filters['compare_sky_direction'] ?? '');
        $this->compareSkyDirection = in_array($direction, ObservationComparison::SKY_DIRECTIONS, true)
            ? $direction
            : ObservationComparison::SKY_POOR_NOT_DARK;
        $month = (int) ($filters['well_placed_month'] ?? 0);
        $this->wellPlacedMonth = $month >= 1 && $month <= 12 ? $month : 0;
        $doubleStars = (string) ($filters['double_stars'] ?? '');
        $this->doubleStars = in_array($doubleStars, ['split', 'not_split'], true) ? $doubleStars : '';
        $sketches = (string) ($filters['sketches'] ?? '');
        $this->sketches = SketchChoices::isKind($sketches) || $sketches === 'none' ? $sketches : '';

        // PowerGrid makes the columns here, which depend on the list (Months, Time).
        parent::mount();

        // A list made for one night is shown in the order of its times; the
        // sorting persisted from such a list does not apply to other lists.
        if ($this->plannedTimes() !== null) {
            $this->sortField = 'list_planned_at';
            $this->sortDirection = 'asc';
        } elseif ($this->sortField === 'list_planned_at') {
            $this->sortField = 'display_name';
        }
    }

    #[On('advanced-add-all-to-active-list')]
    public function addAllToActiveList(): \Illuminate\Http\RedirectResponse
    {
        $user = auth()->user();
        if (!$user) {
            return redirect()->back()->with('error', __('Please login first.'));
        }

        /** @var ActiveObservingListService $svc */
        $svc = app(ActiveObservingListService::class);
        $activeList = $svc->getActiveList($user);

        if (!$activeList) {
            return redirect()->back()->with('error', __('No active observing list set. Please set one first.'));
        }

        if (!$user->can('addItem', $activeList)) {
            return redirect()->back()->with('error', __('You cannot modify this list.'));
        }

        $rows = $this->datasource()?->get() ?? collect();
        $objectNames = $rows
            ->map(function ($row) {
                return trim((string) ($row->obj_name ?? $row->name ?? $row->display_name ?? ''));
            })
            ->filter(fn($name) => $name !== '')
            ->unique()
            ->values();

        $added = 0;
        $addedNames = [];
        foreach ($objectNames as $name) {
            $item = $activeList->items()->firstOrCreate(
                ['object_name' => $name],
                [
                    'source_mode' => 'manual',
                    'added_by_user_id' => $user->id,
                ]
            );
            if ($item->wasRecentlyCreated) {
                $added++;
                $addedNames[] = $name;
            }
        }

        if (count($addedNames) === 1) {
            return redirect()->back()->with('success', __(':object added to :list.', [
                'object' => $addedNames[0],
                'list' => $activeList->name,
            ]));
        }

        return redirect()->back()->with('success', __(':count object(s) added to :list.', [
            'count' => $added,
            'list' => $activeList->name,
        ]));
    }

    public function setUp(): array
    {
        $this->persist(['columns', 'filters', 'sorting']);

        return [
            PowerGrid::header()->showSearchInput()->showToggleColumns(),
            PowerGrid::footer()->showPerPage(25)->showRecordCount(),
            PowerGrid::responsive()->fixedColumns('display_name'),
            PowerGrid::exportable('export')
                ->striped()
                ->type(Exportable::TYPE_XLS, Exportable::TYPE_CSV),
        ];
    }

    public function rendered(): void
    {
        $listId = $this->currentObservingListId();
        if ($listId === null) {
            return;
        }

        $this->dispatch(
            'observing-list-table-visible-objects-updated',
            listId: $listId,
            objectNames: $this->currentVisibleObjectNames()
        );
    }

    public function datasource(): ?Builder
    {
        // ── Allowed source_table values ──────────────────────────────────────
        $allowedCategories = ['objects', 'cometobjects', 'planets', 'moons', 'asteroids', 'lunar_features', 'atmospheric_phenomena'];

        // Determine which categories to include
        $categories = array_values(array_intersect($this->objectCategories, $allowedCategories));

        // ── Pre-fetch observing list object names (before building $sub) ─────────────
        // Fetching object names from new observing_list_items table.
        // null = no filter; 'zero' = match nothing; [$mode, $names] = filter.
        $preloadedListFilter = null;
        if (!empty($this->observingLists)) {
            $listIds = $this->viewableObservingListIds();

            if (empty($listIds)) {
                $preloadedListFilter = 'zero';
            } else {
                // Query new observing_list_items table for object names in selected lists
                $listNames = DB::table('observing_list_items')
                    ->whereIn('observing_list_id', $listIds)
                    ->distinct()
                    ->pluck('object_name')
                    ->toArray();

                if (empty($listNames)) {
                    $preloadedListFilter = 'zero';
                } else {
                    $preloadedListFilter = [$this->observingListsMode, $listNames];
                }
            }
        }

        // ── Pre-fetch object slugs for objects-table filters ──────────────────
        // Filters on objects columns (type, constellation, mag, subr, diam, ratio)
        // are applied on the outer $query after a full-scan derived table. By pre-
        // fetching matching slugs and adding whereIn('source_pk', $slugs) on $sub
        // BEFORE the GROUP BY, MySQL can use search_index_source_pk_index instead
        // of scanning all 83K rows.
        $hasObjectsFilter = (
            !empty($this->objectTypes) ||
            !empty($this->constellations) ||
            ($this->magMin !== '' && is_numeric($this->magMin)) ||
            ($this->magMax !== '' && is_numeric($this->magMax)) ||
            ($this->subrMin !== '' && is_numeric($this->subrMin)) ||
            ($this->subrMax !== '' && is_numeric($this->subrMax)) ||
            ($this->diam1Min !== '' && is_numeric($this->diam1Min)) ||
            ($this->diam1Max !== '' && is_numeric($this->diam1Max)) ||
            ($this->diam2Min !== '' && is_numeric($this->diam2Min)) ||
            ($this->diam2Max !== '' && is_numeric($this->diam2Max)) ||
            ($this->ratioMin !== '' && is_numeric($this->ratioMin)) ||
            ($this->ratioMax !== '' && is_numeric($this->ratioMax))
        );

        $preloadedObjectSlugs = null; // null = no filter; [] = match nothing; array = restrict to these slugs
        if ($hasObjectsFilter) {
            $objQ = DB::table('objects');

            if (!empty($this->objectTypes)) {
                $objQ->whereIn('type', array_map('strval', $this->objectTypes));
            }
            if (!empty($this->constellations)) {
                $objQ->whereIn('con', array_map('strval', $this->constellations));
            }
            $this->applyBrightnessRange($objQ, 'mag', $this->magMin, $this->magMax, $this->magUnknown);
            $this->applyBrightnessRange($objQ, 'subr', $this->subrMin, $this->subrMax, $this->subrUnknown);
            // Diameters are entered in arcmin; the objects table stores arcsec.
            if ($this->diam1Min !== '' && is_numeric($this->diam1Min)) {
                $objQ->where('diam1', '>=', floatval($this->diam1Min) * 60);
            }
            if ($this->diam1Max !== '' && is_numeric($this->diam1Max)) {
                $objQ->where('diam1', '<=', floatval($this->diam1Max) * 60);
            }
            if ($this->diam2Min !== '' && is_numeric($this->diam2Min)) {
                $objQ->where('diam2', '>=', floatval($this->diam2Min) * 60);
            }
            if ($this->diam2Max !== '' && is_numeric($this->diam2Max)) {
                $objQ->where('diam2', '<=', floatval($this->diam2Max) * 60);
            }
            if (($this->ratioMin !== '' && is_numeric($this->ratioMin)) || ($this->ratioMax !== '' && is_numeric($this->ratioMax))) {
                $objQ->whereNotNull('diam1')->where('diam1', '>', 0)
                    ->whereNotNull('diam2')->where('diam2', '>', 0);
                if ($this->ratioMin !== '' && is_numeric($this->ratioMin)) {
                    $objQ->whereRaw('(diam1 / diam2) >= ?', [floatval($this->ratioMin)]);
                }
                if ($this->ratioMax !== '' && is_numeric($this->ratioMax)) {
                    $objQ->whereRaw('(diam1 / diam2) <= ?', [floatval($this->ratioMax)]);
                }
            }

            $preloadedObjectSlugs = $objQ->pluck('slug')->toArray();
        }

        // ── Double stars the standard telescope splits (or not yet) ─────────
        if ($this->doubleStars !== '') {
            $doubleSlugs = $this->doubleStarSlugs();
            $preloadedObjectSlugs = $preloadedObjectSlugs === null
                ? $doubleSlugs
                : array_values(array_intersect($preloadedObjectSlugs, $doubleSlugs));
        }

        // The search_index rows to list, one per canonical name (see below).
        // When categories are specified we restrict to those source_tables;
        // otherwise we include all source_tables.
        $rows = DB::table('search_index')->where('source_type', '<>', 'alias');

        if (!empty($categories)) {
            $rows->whereIn('source_table', $categories);
        }

        // ── Catalog include/exclude via objectnames ───────────────────────────
        if (!empty($this->catalogsInclude)) {
            $include = array_map('strval', $this->catalogsInclude);
            $rows->whereIn('name', function ($q) use ($include) {
                $q->from('objectnames')->whereIn('catalog', $include)->select('objectname');
            });
        }
        if (!empty($this->catalogsExclude)) {
            $exclude = array_map('strval', $this->catalogsExclude);
            $rows->whereNotIn('name', function ($q) use ($exclude) {
                $q->from('objectnames')->whereIn('catalog', $exclude)->select('objectname');
            });
        }

        // ── Name search (catalog + number) ────────────────────────────────
        if (!empty($this->nameSearchCatalogs) || $this->nameSearchNumber !== '') {
            $catalogs = array_values(array_filter(array_map('trim', $this->nameSearchCatalogs), fn($v) => $v !== ''));
            $number = trim((string) $this->nameSearchNumber);

            $rows->whereIn('name', function ($q) use ($catalogs, $number) {
                $q->from('objectnames')->select('objectname');

                if (!empty($catalogs)) {
                    $q->whereIn('catalog', $catalogs);
                }
                if ($number !== '') {
                    $q->where('catindex', $number);
                }
            });
        }

        // ── Compare my observations (deep-sky objects only) ─────────────────
        if ($this->compareBy !== '') {
            ObservationComparison::restrict(
                $rows,
                Auth::user()?->username,
                $this->compareBy,
                $this->compareSeen,
                $this->compareNotSeen,
                $this->compareSqm,
                $this->compareSkyDirection
            );
        }

        // ── Apply observing list pre-filter to $rows (before GROUP BY) ────────
        // This lets MySQL use search_index_name_index instead of a full scan.
        if ($preloadedListFilter !== null) {
            if ($preloadedListFilter === 'zero') {
                $rows->whereRaw('1 = 0');
            } else {
                [$listMode, $listNames] = $preloadedListFilter;

                // Resolve object names to slugs via the objects table so that
                // objects whose primary search_index entry may be missing are
                // still matched by their source_pk (slug).
                $objectSlugsForList = !empty($listNames)
                    ? DB::table('objects')
                        ->whereIn('name', $listNames)
                        ->pluck('slug')
                        ->toArray()
                    : [];

                if ($listMode === 'not_in') {
                    if (!empty($listNames)) {
                        $rows->whereNotIn('name', $listNames);
                    }
                    if (!empty($objectSlugsForList)) {
                        $rows->whereNotIn('source_pk', $objectSlugsForList);
                    }
                    // Empty list in not_in mode = no restriction (keep all objects).
                } else {
                    // 'in' mode
                    if (empty($listNames)) {
                        $rows->whereRaw('1 = 0');
                    } elseif ($this->wellPlacedMonth > 0) {
                        // Only the deep-sky objects of the list that are well
                        // placed in the month; the others move or have no position.
                        $seasons = $this->seasons();
                        $slugs = !$seasons ? [] : DB::table('objects')
                            ->whereIn('name', $listNames)
                            ->get(['slug', 'ra', 'decl'])
                            ->filter(fn($o) => is_numeric($o->ra) && is_numeric($o->decl)
                                && $seasons->isWellPlaced((float) $o->ra * 15.0, (float) $o->decl, $this->wellPlacedMonth))
                            ->pluck('slug')
                            ->all();
                        $rows->where('source_table', 'objects');
                        empty($slugs) ? $rows->whereRaw('1 = 0') : $rows->whereIn('source_pk', $slugs);
                    } else {
                        // Match by name (for all source types including comets/planets)
                        // OR by slug/source_pk (for DSO objects missing from search_index).
                        $rows->where(function ($q) use ($listNames, $objectSlugsForList) {
                            $q->whereIn('name', $listNames);
                            if (!empty($objectSlugsForList)) {
                                $q->orWhereIn('source_pk', $objectSlugsForList);
                            }
                        });
                    }
                }
            }
        }

        // ── Apply objects-table pre-filter to $rows (before GROUP BY) ──────────
        // Restricts $rows to matching source_pks so MySQL uses search_index_source_pk_index
        // instead of scanning all 83K rows + filesort.
        if ($preloadedObjectSlugs !== null) {
            // These filters only apply to deep-sky objects.
            $rows->where('source_table', 'objects');

            if (empty($preloadedObjectSlugs)) {
                $rows->whereRaw('1 = 0');
            } else {
                $rows->whereIn('source_pk', $preloadedObjectSlugs);
            }
        }

        // Rows sharing a canonical name are merged into one, preferring the
        // deep-sky object's values. Only the few rows whose name another row
        // has as well need a GROUP BY (name_unique, see
        // SearchIndex::markUniqueNames()); grouping the whole index took about
        // 2.5 s per sort or page click. A group filtered down to one row gives
        // that row's own values, so this lists the same as grouping everything.
        $key = SearchIndex::NAME_KEY;
        $unique = (clone $rows)
            ->where('name_unique', true)
            ->selectRaw("id as search_index_id, {$key} as canonical_name_norm, source_table, source_pk, display_name, name, ra, decl, source_type, metadata");
        $merged = (clone $rows)
            ->where('name_unique', false)
            ->selectRaw(
                'MIN(id) as search_index_id, '
                . "{$key} as canonical_name_norm, "
                . "COALESCE(MIN(CASE WHEN source_table = 'objects' THEN source_table END), MIN(source_table)) as source_table, "
                . "COALESCE(MIN(CASE WHEN source_table = 'objects' THEN source_pk END), MIN(source_pk)) as source_pk, "
                . "COALESCE(MIN(CASE WHEN source_table = 'objects' THEN display_name END), COALESCE(MIN(CASE WHEN source_type <> 'alias' THEN display_name END), MIN(display_name))) as display_name, "
                . "COALESCE(MIN(CASE WHEN source_table = 'objects' THEN name END), COALESCE(MIN(CASE WHEN source_type <> 'alias' THEN name END), MIN(name))) as name, "
                . 'MAX(ra) as ra, MAX(decl) as decl, '
                . "COALESCE(MIN(CASE WHEN source_type <> 'alias' THEN source_type END), MIN(source_type)) as source_type, "
                . "COALESCE(MIN(CASE WHEN source_type <> 'alias' THEN metadata END), MIN(metadata)) as metadata"
            )
            ->groupBy(DB::raw($key));
        $sub = $unique->unionAll($merged);

        $query = SearchIndex::query()->fromSub($sub, 'search_index')
            ->leftJoin('objects', function ($join) {
                $join->on('search_index.source_pk', '=', 'objects.slug')
                    ->where('search_index.source_table', '=', 'objects');
            })
            ->leftJoin('deepskytypes', 'deepskytypes.code', '=', 'objects.type')
            ->leftJoin('constellations', 'constellations.id', '=', 'objects.con');

        // ── The times of a list made for one night ────────────────────────────
        if ($planned = $this->plannedTimes()) {
            $query->leftJoin('observing_list_items as list_items', function ($join) use ($planned) {
                $join->where('list_items.observing_list_id', '=', $planned['list_id'])
                    ->where(function ($on) {
                        $on->whereColumn('list_items.object_name', 'search_index.name')
                            ->orWhereColumn('list_items.object_name', 'objects.name');
                    });
            })->addSelect([
                'list_items.planned_at as list_planned_at',
                'list_items.planned_from as list_planned_from',
                'list_items.planned_until as list_planned_until',
            ]);
        }

        // ── Object type filter ────────────────────────────────────────────────
        if (!empty($this->objectTypes)) {
            $types = array_map('strval', $this->objectTypes);
            $query->whereIn('objects.type', $types);
        }

        // ── Constellation filter ──────────────────────────────────────────────
        if (!empty($this->constellations)) {
            // constellations values are string abbreviation IDs stored in objects.con (e.g. 'LEO', 'VIR')
            $conIds = array_map('strval', $this->constellations);
            $query->whereIn('objects.con', $conIds);
        }

        // ── Name text filter (full/partial name) ────────────────────────────
        $nameNeedle = trim((string) $this->nameText);
        if ($nameNeedle !== '') {
            $needle = mb_strtolower($nameNeedle);
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('COALESCE(search_index.display_name, \'\') LIKE ?', ['%' . $needle . '%'])
                    ->orWhereRaw('COALESCE(search_index.name, \'\') LIKE ?', ['%' . $needle . '%'])
                    ->orWhereRaw('COALESCE(objects.name, \'\') LIKE ?', ['%' . $needle . '%'])
                    ->orWhereExists(function ($sq) use ($needle) {
                        // Match aliases stored in search_index rows for the same canonical source item.
                        $sq->selectRaw('1')
                            ->from('search_index as si_alias')
                            ->whereRaw('si_alias.source_table = search_index.source_table')
                            ->whereRaw('si_alias.source_pk = search_index.source_pk')
                            ->whereRaw('COALESCE(si_alias.display_name, \'\') LIKE ?', ['%' . $needle . '%']);
                    })
                    ->orWhereIn('objects.name', function ($sq) use ($needle) {
                        // Match alternative names from objectnames (e.g. "Jupiter\'s Ghost").
                        $sq->from('objectnames')
                            ->select('objectname')
                            ->whereRaw('COALESCE(altname, \'\') LIKE ?', ['%' . $needle . '%']);
                    });
            });
        }

        // ── Observing lists filter is now handled in $sub above (pre-fetched) ─

        // ── Description text filter (deep-sky objects only) ──────────────────
        $descriptionNeedle = trim((string) $this->descriptionText);
        if ($descriptionNeedle !== '') {
            $terms = preg_split('/\s+/', $descriptionNeedle) ?: [];
            $terms = array_values(array_unique(array_filter(array_map('trim', $terms), fn($t) => $t !== '')));

            $query->where('search_index.source_table', 'objects');

            if (!empty($terms)) {
                if ($this->descriptionMode === 'or') {
                    $query->where(function ($q) use ($terms) {
                        foreach ($terms as $term) {
                            $q->orWhereRaw('COALESCE(objects.description, \'\') LIKE ?', ['%' . $term . '%']);
                        }
                    });
                } else {
                    foreach ($terms as $term) {
                        $query->whereRaw('COALESCE(objects.description, \'\') LIKE ?', ['%' . $term . '%']);
                    }
                }
            }
        }

        // ── Magnitude and surface brightness filters ──────────────────────────
        $this->applyBrightnessRange($query, 'objects.mag', $this->magMin, $this->magMax, $this->magUnknown);
        $this->applyBrightnessRange($query, 'objects.subr', $this->subrMin, $this->subrMax, $this->subrUnknown);

        // ── Diameter 1 filter (entered in arcmin, stored in arcsec) ───────────
        if ($this->diam1Min !== '' && is_numeric($this->diam1Min)) {
            $query->where('objects.diam1', '>=', floatval($this->diam1Min) * 60);
        }
        if ($this->diam1Max !== '' && is_numeric($this->diam1Max)) {
            $query->where('objects.diam1', '<=', floatval($this->diam1Max) * 60);
        }

        // ── Diameter 2 filter (entered in arcmin, stored in arcsec) ───────────
        if ($this->diam2Min !== '' && is_numeric($this->diam2Min)) {
            $query->where('objects.diam2', '>=', floatval($this->diam2Min) * 60);
        }
        if ($this->diam2Max !== '' && is_numeric($this->diam2Max)) {
            $query->where('objects.diam2', '<=', floatval($this->diam2Max) * 60);
        }

        // ── Diam1/Diam2 ratio filter ──────────────────────────────────────────
        if (
            ($this->ratioMin !== '' && is_numeric($this->ratioMin)) ||
            ($this->ratioMax !== '' && is_numeric($this->ratioMax))
        ) {
            // Ratio only makes sense when both diameters are present and non-zero
            $query->whereNotNull('objects.diam1')
                ->where('objects.diam1', '>', 0)
                ->whereNotNull('objects.diam2')
                ->where('objects.diam2', '>', 0);
            if ($this->ratioMin !== '' && is_numeric($this->ratioMin)) {
                $query->whereRaw('(objects.diam1 / objects.diam2) >= ?', [floatval($this->ratioMin)]);
            }
            if ($this->ratioMax !== '' && is_numeric($this->ratioMax)) {
                $query->whereRaw('(objects.diam1 / objects.diam2) <= ?', [floatval($this->ratioMax)]);
            }
        }

        // ── RA filter (hours, 0-24) ───────────────────────────────────────────
        if ($this->raMin !== '' && is_numeric($this->raMin)) {
            $query->whereRaw('COALESCE(objects.ra, search_index.ra) >= ?', [floatval($this->raMin)]);
        }
        if ($this->raMax !== '' && is_numeric($this->raMax)) {
            $query->whereRaw('COALESCE(objects.ra, search_index.ra) <= ?', [floatval($this->raMax)]);
        }

        // ── Declination filter (degrees) ──────────────────────────────────────
        if ($this->declMin !== '' && is_numeric($this->declMin)) {
            $query->whereRaw('COALESCE(objects.decl, search_index.decl) >= ?', [floatval($this->declMin)]);
        }
        if ($this->declMax !== '' && is_numeric($this->declMax)) {
            $query->whereRaw('COALESCE(objects.decl, search_index.decl) <= ?', [floatval($this->declMax)]);
        }

        // ── Atlas page filter (deep-sky objects only) ──────────────────────
        $atlasCode = trim((string) $this->atlasCode);
        $atlasSpec = trim((string) $this->atlasPageSpec);
        $atlasMin = trim((string) $this->atlasPageMin);
        $atlasMax = trim((string) $this->atlasPageMax);
        if ($atlasCode !== '' || $atlasSpec !== '' || $atlasMin !== '' || $atlasMax !== '') {
            if ($atlasCode !== '' && preg_match('/^[A-Za-z0-9_]+$/', $atlasCode) && SchemaColumns::has('objects', $atlasCode)) {
                $query->where('search_index.source_table', 'objects');

                $atlasExpr = "NULLIF(TRIM(objects.`{$atlasCode}`), '')";

                if ($atlasSpec !== '') {
                    $parsed = $this->parseAtlasPageSpec($atlasSpec);
                    $exactPages = $parsed['pages'];
                    $ranges = $parsed['ranges'];

                    if (empty($exactPages) && empty($ranges)) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->where(function ($q) use ($atlasExpr, $exactPages, $ranges) {
                            if (!empty($exactPages)) {
                                $q->orWhereRaw("CAST({$atlasExpr} AS UNSIGNED) IN (" . implode(',', array_fill(0, count($exactPages), '?')) . ")", $exactPages);
                            }
                            foreach ($ranges as [$start, $end]) {
                                $q->orWhereRaw("CAST({$atlasExpr} AS UNSIGNED) BETWEEN ? AND ?", [$start, $end]);
                            }
                        });
                    }
                } else {
                    // Backward compatibility with old min/max query params.
                    if ($atlasMin !== '' && is_numeric($atlasMin)) {
                        $query->whereRaw("CAST({$atlasExpr} AS UNSIGNED) >= ?", [intval($atlasMin)]);
                    }
                    if ($atlasMax !== '' && is_numeric($atlasMax)) {
                        $query->whereRaw("CAST({$atlasExpr} AS UNSIGNED) <= ?", [intval($atlasMax)]);
                    }
                    if ($atlasMin === '' && $atlasMax === '') {
                        $query->whereRaw("{$atlasExpr} IS NOT NULL");
                    }
                }
            } else {
                // Invalid/missing atlas code with atlas-page filtering requested.
                $query->whereRaw('1 = 0');
            }
        }

        $select = 'search_index.*, objects.name as obj_name, objects.type as obj_type, objects.ra as obj_ra, objects.decl as obj_decl, deepskytypes.name as type_name, constellations.name as constellation, objects.mag, objects.subr, objects.diam1, objects.diam2, objects.pa';

        $inActiveListSelect = '0 as in_active_list';
        try {
            $authUser = Auth::user();
            if ($authUser) {
                /** @var ActiveObservingListService $svc */
                $svc = app(ActiveObservingListService::class);
                $activeList = $svc->getActiveList($authUser);
                if ($activeList) {
                    $activeListId = (int) $activeList->id;
                    $inActiveListSelect = "EXISTS(SELECT 1 FROM observing_list_items oli WHERE oli.observing_list_id = {$activeListId} AND oli.object_name = COALESCE(objects.name, search_index.name, search_index.display_name)) as in_active_list";
                }
            }
        } catch (\Throwable $_) {
            $inActiveListSelect = '0 as in_active_list';
        }
        $select .= ', ' . $inActiveListSelect;

        // Atlas column
        try {
            $authUser = Auth::user();
            if ($authUser && !empty($authUser->standardAtlasCode) && preg_match('/^[A-Za-z0-9_]+$/', (string) $authUser->standardAtlasCode)) {
                $acol = (string) $authUser->standardAtlasCode;
                if (SchemaColumns::has('objects', $acol)) {
                    $select .= ', objects.`' . $acol . '` as atlas_page';
                }
            }
        } catch (\Throwable $_) {
        }

        $status = trim((string) $this->observingStatus);
        $needsObservingStatusFilter = $status !== '' && $status !== 'all';

        // Observation statistics (total_observations, your_last_seen_date, ...),
        // which the observing status filter also uses.
        ObjectObservationStatistics::join($query, Auth::user()?->username);
        $statistics = ObjectObservationStatistics::expressions();
        $select .= ', ' . ObjectObservationStatistics::selectList();

        if ($needsObservingStatusFilter) {
            $seen = $statistics['total_observations'];
            $drawn = $statistics['total_drawings'];
            $seenByMe = $statistics['your_observations'];
            $drawnByMe = $statistics['your_drawings'];

            switch ($status) {
                case 'seen_any':
                    $query->whereRaw("{$seen} > 0");
                    break;
                case 'drawn_any':
                    $query->whereRaw("{$drawn} > 0");
                    break;
                case 'unseen_any':
                    $query->whereRaw("{$seen} = 0");
                    break;
                case 'undrawn_any':
                    $query->whereRaw("{$drawn} = 0");
                    break;
                case 'seen_by_me':
                    $query->whereRaw("{$seenByMe} > 0");
                    break;
                case 'drawn_by_me':
                    $query->whereRaw("{$drawnByMe} > 0");
                    break;
                case 'unseen_by_me':
                    $query->whereRaw("{$seenByMe} = 0");
                    break;
                case 'undrawn_by_me':
                    $query->whereRaw("{$drawnByMe} = 0");
                    break;
                case 'seen_by_others_not_me':
                    $query->whereRaw("{$seen} > 0")->whereRaw("{$seenByMe} = 0");
                    break;
                case 'drawn_by_others_not_me':
                    $query->whereRaw("{$drawn} > 0")->whereRaw("{$drawnByMe} = 0");
                    break;
            }
        }

        // ── Sketch of the week / month ─────────────────────────────────────
        if ($this->sketches === 'none') {
            SketchChoices::whereObject($query, SketchChoices::WEEK_OR_MONTH, false);
        } elseif ($this->sketches !== '') {
            SketchChoices::whereObject($query, $this->sketches);
        }

        // Per-user cached metrics (contrast reserve / best mag)
        $crExpr = null;
        try {
            $authUser = Auth::user();
            if ($authUser && $authUser->standardLocation) {
                $locId = $authUser->standardLocation->id ?? null;
                $instrId = $authUser->stdtelescope ?? null;
                $stdLens = $authUser->standardLensId();

                if ($instrId && $locId) {
                    if (!empty($stdLens)) {
                        $query->leftJoin('user_object_metrics as uom_lens', function ($join) use ($instrId, $locId, $authUser, $stdLens) {
                            $join->on('objects.name', '=', 'uom_lens.object_name')
                                ->where('uom_lens.user_id', '=', $authUser->id)
                                ->where('uom_lens.instrument_id', '=', $instrId)
                                ->where('uom_lens.location_id', '=', $locId)
                                ->where('uom_lens.lens_id', '=', $stdLens);
                        });
                        $query->leftJoin('user_object_metrics as uom_default', function ($join) use ($instrId, $locId, $authUser) {
                            $join->on('objects.name', '=', 'uom_default.object_name')
                                ->where('uom_default.user_id', '=', $authUser->id)
                                ->where('uom_default.instrument_id', '=', $instrId)
                                ->where('uom_default.location_id', '=', $locId)
                                ->whereNull('uom_default.lens_id');
                        });
                        $crExpr = 'COALESCE(uom_lens.contrast_reserve, uom_default.contrast_reserve)';
                        $query->addSelect([
                            DB::raw('COALESCE(uom_lens.contrast_reserve, uom_default.contrast_reserve) as computed_contrast_reserve'),
                            DB::raw('COALESCE(uom_lens.contrast_reserve_category, uom_default.contrast_reserve_category) as computed_contrast_reserve_category'),
                            DB::raw('COALESCE(uom_lens.optimum_detection_magnification, uom_default.optimum_detection_magnification) as computed_best_mag'),
                            DB::raw('COALESCE(uom_lens.id, uom_default.id) as metric_exists'),
                        ]);
                    } else {
                        $query->leftJoin('user_object_metrics as uom', function ($join) use ($instrId, $locId, $authUser) {
                            $join->on('objects.name', '=', 'uom.object_name')
                                ->where('uom.user_id', '=', $authUser->id)
                                ->where('uom.instrument_id', '=', $instrId)
                                ->where('uom.location_id', '=', $locId)
                                ->whereNull('uom.lens_id');
                        });
                        $crExpr = 'uom.contrast_reserve';
                        $query->addSelect([
                            'uom.contrast_reserve as computed_contrast_reserve',
                            'uom.contrast_reserve_category as computed_contrast_reserve_category',
                            'uom.optimum_detection_magnification as computed_best_mag',
                            'uom.id as metric_exists',
                        ]);
                    }
                }
            }
        } catch (\Throwable $_) {
        }

        // ── Contrast reserve filter (user-specific metrics) ───────────────
        $crMin = trim((string) $this->contrastReserveMin);
        $crMax = trim((string) $this->contrastReserveMax);
        if ($crMin !== '' || $crMax !== '') {
            if ($crExpr === null) {
                // CR is unavailable without user/location/telescope context.
                $query->whereRaw('1 = 0');
            } else {
                if ($crMin !== '' && is_numeric($crMin)) {
                    $query->whereRaw("{$crExpr} >= ?", [floatval($crMin)]);
                }
                if ($crMax !== '' && is_numeric($crMax)) {
                    $query->whereRaw("{$crExpr} <= ?", [floatval($crMax)]);
                }
            }
        }

        return $query->selectRaw($select);
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('search_index_id')
            ->add('name_link', function ($row) {
                $slug = '';
                if (!empty($row->source_table) && $row->source_table === 'objects' && !empty($row->source_pk)) {
                    $slug = $row->source_pk;
                } else {
                    $slug = Str::slug($row->name ?? $row->display_name ?? '');
                }
                $display = $row->display_name ?? $row->name ?? '';
                $canonical = $row->obj_name ?? null;
                $html = '<a class="font-medium" href="' . route('object.show', ['slug' => $slug]) . '">' . e($display);
                try {
                    if (!empty($canonical) && mb_strtolower(trim($canonical)) !== mb_strtolower(trim($display))) {
                        $html .= ' <span class="text-gray-400">(' . e($canonical) . ')</span>';
                    }
                } catch (\Throwable $_) {
                }
                $html .= '</a>';
                return $html;
            })
            ->add('name_plain', function ($row) {
                return html_entity_decode((string) ($row->display_name ?? $row->name ?? ''));
            })
            ->add('display_name')
            ->add('ra', function ($row) {
                $ra = $row->obj_ra ?? $row->ra ?? null;
                return \App\Models\DeepskyObject::formatRa($ra ?? null) ?? '';
            })
            ->add('decl', function ($row) {
                $decl = $row->obj_decl ?? $row->decl ?? null;
                return \App\Models\DeepskyObject::formatDec($decl ?? null) ?? '';
            })
            ->add('type_name', function ($row) {
                return e(DeepskyType::label($row->type_name ?? $row->source_type ?? ''));
            })
            ->add('constellation')
            ->add('add_to_list_action', function ($row) {
                if (!$this->showAddColumn || !Auth::check() || !$this->canModifyActiveList()) {
                    return '';
                }

                $name = trim((string) ($row->obj_name ?? $row->name ?? $row->display_name ?? ''));
                if ($name === '') {
                    return '';
                }

                $inList = intval($row->in_active_list ?? 0) === 1;
                $token = csrf_token();
                $action = route('observing-list.active.toggle-item');
                $title = $inList ? e(__('Remove from active observing list')) : e(__('Add to active observing list'));
                $colorClass = $inList ? 'text-red-400 hover:text-red-300' : 'text-green-400 hover:text-green-300';
                $iconPath = $inList
                    ? '<path d="M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'
                    : '<path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>';
                $addedTitle = e(__('Add to active observing list'));
                $removedTitle = e(__('Remove from active observing list'));

                return '<form method="POST" action="' . e($action) . '" class="inline-flex toggle-list-form">'
                    . '<input type="hidden" name="_token" value="' . e($token) . '">'
                    . '<input type="hidden" name="object_name" value="' . e($name) . '">'
                    . '<button type="submit" class="' . $colorClass . '" title="' . $title . '" data-added-title="' . $addedTitle . '" data-removed-title="' . $removedTitle . '">'
                    . '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
                    . $iconPath
                    . '</svg>'
                    . '</button>'
                    . '</form>';
            })
            ->add('mag', function ($row) {
                $mag = $row->mag ?? null;
                if (is_numeric($mag) && floatval($mag) != 99.9 && floatval($mag) != 0.0) {
                    return $mag;
                }
                return '-';
            })
            ->add('subr', function ($row) {
                $sb = $row->subr ?? null;
                if (is_numeric($sb) && floatval($sb) != 99.9 && floatval($sb) != 0.0) {
                    return $sb;
                }
                return '-';
            })
            ->add('total_observations', function ($row) {
                try {
                    return isset($row->total_observations) ? intval($row->total_observations) : 0;
                } catch (\Throwable $_) {
                    return 0;
                }
            })
            ->add('your_last_seen_date', function ($row) {
                try {
                    $d = $row->your_last_seen_date ?? null;
                    if (!$d)
                        return '';
                    try {
                        $c = \Carbon\Carbon::createFromFormat('Ymd', (string) $d);
                        return $c->translatedFormat('j M Y');
                    } catch (\Throwable $_) {
                        return (string) $d;
                    }
                } catch (\Throwable $_) {
                    return '';
                }
            })
            ->add('size', function ($row) {
                $d1 = $row->diam1 ?? null;
                $d2 = $row->diam2 ?? null;
                $pa = $row->pa ?? null;
                $hasD1 = is_numeric($d1) && floatval($d1) > 0;
                $hasD2 = is_numeric($d2) && floatval($d2) > 0;
                if (!$hasD1 && !$hasD2)
                    return '-';
                $d1f = $hasD1 ? floatval($d1) : 0.0;
                $d2f = $hasD2 ? floatval($d2) : 0.0;
                $fmt = function ($v) {
                    return (floor($v) == $v) ? sprintf('%d', $v) : sprintf('%.1f', $v);
                };
                if ($hasD1 && $hasD2) {
                    if (max($d1f, $d2f) > 60.0) {
                        $d1m = $d1f / 60.0;
                        $d2m = $d2f / 60.0;
                        $d1m_fmt = $fmt($d1m);
                        $d2m_fmt = $fmt($d2m);
                        if ($d1m_fmt === '0' || $d1m_fmt === '0.0' || $d2m_fmt === '0' || $d2m_fmt === '0.0') {
                            $size = $fmt($d1f) . "''x" . $fmt($d2f) . "''";
                        } else {
                            $size = $d1m_fmt . "'x" . $d2m_fmt . "'";
                        }
                    } else {
                        $size = $fmt($d1f) . "''x" . $fmt($d2f) . "''";
                    }
                } else {
                    $single = $hasD1 ? $d1f : $d2f;
                    $size = ($single > 60.0) ? $fmt($single / 60.0) . "'" : $fmt($single) . "''";
                }
                if (is_numeric($pa) && intval(round(floatval($pa))) !== 999) {
                    $size .= '/' . sprintf('%d', round(floatval($pa))) . '°';
                }
                return $size;
            })
            ->add('computed_contrast_reserve', function ($row) {
                try {
                    $authUser = Auth::user();
                    if (!$authUser) {
                        return '<span title="' . e(__('Login required to compute contrast reserve')) . '">-</span>';
                    }
                    $cached = $row->computed_contrast_reserve ?? null;
                    $metricExists = $row->metric_exists ?? null;
                    if ($metricExists !== null && $cached === null && ($row->computed_contrast_reserve_category ?? null) === 'not_visible') {
                        // the object never rises at the location (ContrastReserveCalculator)
                        return '<span class="text-gray-400" title="' . e(__('The object never rises above the horizon at this location.')) . '">' . e(__('contrast.reserve.category.not_visible')) . '</span>';
                    }
                    if ($metricExists !== null && $cached === null) {
                        return '<span title="' . e(__('Contrast reserve unavailable for this object')) . '">-</span>';
                    }
                    if (is_numeric($cached)) {
                        $display = number_format(round(floatval($cached), 2), 2);
                        $contrastVal = floatval($cached);
                        if ($contrastVal > 1.0)
                            $crClass = 'text-green-400';
                        elseif ($contrastVal > 0.5)
                            $crClass = 'text-green-500';
                        elseif ($contrastVal > 0.35)
                            $crClass = 'text-yellow-400';
                        elseif ($contrastVal > 0.1)
                            $crClass = 'text-orange-400';
                        elseif ($contrastVal > -0.2)
                            $crClass = 'text-gray-300';
                        else
                            $crClass = 'text-gray-400';
                        return '<span class="font-medium ' . $crClass . '">' . e($display) . '</span>';
                    }
                    return '<span>-</span>';
                } catch (\Throwable $_) {
                    return '-';
                }
            })
            ->add('atlas_page')
            ->add('seasons', fn($row) => $this->seasonsCell($row))
            ->add('seasons_plain', function ($row) {
                $months = $this->rowMonths($row);
                if ($months === null) {
                    return '';
                }
                $well = array_keys(array_filter($months, fn($m) => $m['well']));

                return implode(', ', array_map(fn($m) => \Carbon\Carbon::create(2000, $m, 1)->translatedFormat('M'), $well));
            })
            ->add('planned_time', function ($row) {
                $at = $this->plannedTime($row->list_planned_at ?? null);
                if ($at === '') {
                    return '';
                }
                $from = $this->plannedTime($row->list_planned_from ?? null);
                $until = $this->plannedTime($row->list_planned_until ?? null);
                $window = $from !== '' && $until !== ''
                    ? '<span class="block text-xs text-gray-400" title="' . e(__('When the object stands high enough')) . '">' . e($from . '–' . $until) . '</span>'
                    : '';

                return '<span class="font-medium">' . e($at) . '</span>' . $window;
            })
            ->add('planned_time_plain', fn($row) => $this->plannedTime($row->list_planned_at ?? null))
            ->add('planned_window_plain', function ($row) {
                $from = $this->plannedTime($row->list_planned_from ?? null);
                $until = $this->plannedTime($row->list_planned_until ?? null);

                return $from !== '' && $until !== '' ? $from . '–' . $until : '';
            });
    }

    /**
     * The list the table shows, when it was made for one night (some of its
     * objects have a time): its id and the time zone of its times.
     *
     * @return array{list_id: int, timezone: string}|null
     */
    private function plannedTimes(): ?array
    {
        $listId = $this->observingListsMode === 'in' && count($this->observingLists) === 1 ? $this->currentObservingListId() : null;
        if ($this->plannedTimes === null || $this->plannedTimes[0] !== $listId) {
            $list = $listId !== null ? ObservingList::find($listId) : null;
            $this->plannedTimes = [$listId, $list && $list->hasPlannedTimes()
                ? ['list_id' => $list->id, 'timezone' => $list->planned_timezone ?: 'UTC']
                : null];
        }

        return $this->plannedTimes[1];
    }

    /**
     * A planned moment (UTC, as stored) as the time in the list's time zone.
     */
    private function plannedTime(?string $moment): string
    {
        $planned = $this->plannedTimes();
        if ($planned === null || $moment === null || $moment === '') {
            return '';
        }

        return \Carbon\Carbon::parse($moment, 'UTC')->setTimezone($planned['timezone'])->format('H:i');
    }

    /**
     * The seasonal planner of the observing list, or null when the table
     * shows no list or there is no location.
     */
    /**
     * The slugs of the double stars the observer's standard telescope splits
     * at their standard location (or does not split yet), none without a
     * standard telescope (DoubleStarResolvability::slugs()).
     *
     * @return list<string>
     */
    private function doubleStarSlugs(): array
    {
        if ($this->doubleStarSlugs === null) {
            $user = Auth::user();
            $instrument = $user?->standardInstrument;
            $location = $user?->standardLocation;
            $split = $this->doubleStars === 'split';
            // About 0.15 s for all double stars: kept an hour per aperture and sky
            $key = 'double_star_slugs:' . implode(':', [$instrument?->id, $instrument?->aperture_mm, $instrument?->obstruction_perc,
                $location?->id, $location?->latitude, $location?->getNelm((float) ($user?->fstOffset ?? 0)), (int) $split]);
            $this->doubleStarSlugs = $instrument
                ? Cache::remember($key, 3600, fn () => DoubleStarResolvability::slugs($instrument, $location, $user, $split))
                : [];
        }

        return $this->doubleStarSlugs;
    }

    private function seasons(): ?SeasonalVisibility
    {
        $listId = $this->currentObservingListId();
        if ($this->seasons === null || $this->seasons[0] !== $listId) {
            $this->seasons = [$listId, $listId !== null ? SeasonalVisibility::forViewer() : null];
        }

        return $this->seasons[1];
    }

    /**
     * The months of SeasonalVisibility::months() for the row's object, or null
     * for an object that moves (planet, comet) or has no position.
     *
     * @return array<int, array{hours: float|null, well: bool}>|null
     */
    private function rowMonths($row): ?array
    {
        $seasons = $this->seasons();
        if (!$seasons || ($row->source_table ?? null) !== 'objects' || !is_numeric($row->obj_ra ?? null) || !is_numeric($row->obj_decl ?? null)) {
            return null;
        }

        return $seasons->months((float) $row->obj_ra * 15.0, (float) $row->obj_decl);
    }

    /**
     * Twelve small cells, one per month, shaded by the hours the object stands
     * well placed in the dark hours; the current month is outlined. An object
     * that never reaches the altitude is yellow in the months it transits in
     * the dark hours.
     */
    private function seasonsCell($row): string
    {
        $months = $this->rowMonths($row);
        if ($months === null) {
            return '<span class="text-gray-500" title="' . e(__('Planets and comets move across the sky: see their object page.')) . '">-</span>';
        }

        $seasons = $this->seasons();
        $decl = (float) $row->obj_decl;
        $low = $seasons->isLow($decl);
        $html = '<span class="inline-flex gap-0.5" role="img" aria-label="' . e(__('Months well placed')) . '">';
        foreach ($months as $month => ['hours' => $h, 'well' => $well]) {
            $name = \Carbon\Carbon::create(2000, $month, 1)->translatedFormat('F');
            if ($h === null) {
                $class = 'bg-gray-900';
                $title = __(':month: no dark hours', ['month' => $name]);
            } elseif ($low) {
                $class = $well ? 'bg-yellow-600' : 'bg-gray-700';
                $title = $well
                    ? __(':month: highest at :altitude° in the dark hours', ['month' => $name, 'altitude' => (int) round($seasons->highestAltitude($decl))])
                    : __(':month: not at its highest (:altitude°) in the dark hours', ['month' => $name, 'altitude' => (int) round($seasons->highestAltitude($decl))]);
            } else {
                $class = match (true) {
                    $h >= 6 => 'bg-green-400',
                    $h >= 3 => 'bg-green-600',
                    $well => 'bg-green-800',
                    $h > 0 => 'bg-gray-600',
                    default => 'bg-gray-700',
                };
                $title = __(':month: :hours h above :altitude° in the dark hours', [
                    'month' => $name,
                    'hours' => number_format($h, 1),
                    'altitude' => (int) SeasonalVisibility::MIN_ALTITUDE,
                ]);
            }
            $ring = $month === $seasons->currentMonth ? ' ring-1 ring-blue-400' : '';
            $html .= '<span class="inline-block w-2 h-4 rounded-sm ' . $class . $ring . '" title="' . e($title) . '"></span>';
        }

        return $html . '</span>';
    }

    public function columns(): array
    {
        $atlasTitle = __('Atlas');
        try {
            $authUser = Auth::user();
            if ($authUser && !empty($authUser->standardAtlasCode) && preg_match('/^[A-Za-z0-9_]+$/', $authUser->standardAtlasCode)) {
                $m = Atlas::where('code', $authUser->standardAtlasCode)->first();
                if ($m?->name)
                    $atlasTitle = $m->name;
            }
        } catch (\Throwable $_) {
        }

        $showContrast = false;
        $authUser = null;
        try {
            $authUser = Auth::user();
            if ($authUser && $authUser?->standardLocation && $authUser?->stdtelescope) {
                $showContrast = true;
            }
        } catch (\Throwable $_) {
        }

        $cols = [
            Column::make(__('Name'), 'name_link', 'display_name')
                ->searchable()
                ->sortUsing(function ($query, $direction) {
                    $query->orderByRaw(\App\Support\NaturalNameOrder::sql('search_index.display_name', $direction));
                })
                ->bodyAttribute('class', 'font-medium whitespace-normal')
                ->bodyAttribute('style', 'white-space:normal; overflow:visible;')
                ->headerAttribute('style', 'white-space:normal;'),
            Column::make(__('Name'), 'name_plain')->hidden()->visibleInExport(true),
        ];

        if ($planned = $this->plannedTimes()) {
            $cols[] = Column::make(__('Time (:timezone)', ['timezone' => $planned['timezone']]), 'planned_time', 'list_planned_at')
                ->sortUsing(function ($query, $direction) {
                    $query->orderByRaw("list_items.planned_at IS NULL, list_items.planned_at {$direction}, list_items.sort_order {$direction}");
                })
                ->bodyAttribute('class', 'text-center')
                ->bodyAttribute('style', 'white-space:nowrap;')
                ->visibleInExport(false);
            $cols[] = Column::make(__('Time'), 'planned_time_plain')->hidden()->visibleInExport(true);
            $cols[] = Column::make(__('Window'), 'planned_window_plain')->hidden()->visibleInExport(true);
        }

        $cols = [
            ...$cols,
            Column::make(__('RA'), 'ra')
                ->sortUsing(function ($query, $direction) {
                    $query->orderByRaw("(CASE WHEN COALESCE(objects.ra, search_index.ra) > 24 THEN COALESCE(objects.ra, search_index.ra) / 15.0 ELSE COALESCE(objects.ra, search_index.ra) END) $direction");
                })
                ->bodyAttribute('style', 'white-space:nowrap; overflow:visible;'),
            Column::make(__('Dec'), 'decl')
                ->sortUsing(function ($query, $direction) {
                    $query->orderByRaw("COALESCE(objects.decl, search_index.decl) $direction");
                })
                ->bodyAttribute('style', 'white-space:nowrap; overflow:visible;'),
            Column::make(__('Type'), 'type_name')
                ->sortUsing(function ($query, $direction) {
                    $query->orderByRaw("COALESCE(deepskytypes.name, search_index.source_type) $direction");
                })
                ->bodyAttribute('style', 'white-space:normal; overflow:visible;'),
            Column::make(__('Constellation'), 'constellation')
                ->sortUsing(function ($query, $direction) {
                    $query->orderBy('constellations.name', $direction);
                })
                ->bodyAttribute('style', 'white-space:normal; overflow:visible;'),
            Column::make(__('Mag'), 'mag')
                ->sortUsing(function ($query, $direction) {
                    $query->orderBy('objects.mag', $direction);
                }),
            Column::make(__('SB'), 'subr')
                ->sortUsing(function ($query, $direction) {
                    $query->orderBy('objects.subr', $direction);
                }),
            Column::make(__('Seen'), 'total_observations')->sortable()->bodyAttribute('class', 'text-center'),
        ];

        if ($authUser) {
            $cols[] = Column::make(__('Last seen'), 'your_last_seen_date')->sortable()->bodyAttribute('class', 'text-center');
        }

        if ($showContrast) {
            $cols[] = Column::make(__('CR'), 'computed_contrast_reserve')->sortable()->bodyAttribute('class', 'text-center');
        }

        $cols[] = Column::make(__('Size'), 'size')->sortable()->bodyAttribute('class', 'text-center');

        if ($this->seasons()) {
            $cols[] = Column::make(__('Months'), 'seasons')
                ->bodyAttribute('class', 'text-center')
                ->bodyAttribute('style', 'white-space:nowrap;')
                ->visibleInExport(false);
            $cols[] = Column::make(__('Months well placed'), 'seasons_plain')->hidden()->visibleInExport(true);
        }

        if ($authUser && $this->showAddColumn && $this->canModifyActiveList()) {
            $cols[] = Column::make(__('Add'), 'add_to_list_action')
                ->bodyAttribute('class', 'text-center')
                ->headerAttribute('class', 'text-center');
        }

        try {
            $authUser = Auth::user();
            if ($authUser && !empty($authUser->standardAtlasCode) && preg_match('/^[A-Za-z0-9_]+$/', $authUser->standardAtlasCode)) {
                $cols[] = Column::make($atlasTitle, 'atlas_page')->sortable()->bodyAttribute('class', 'text-center');
            }
        } catch (\Throwable $_) {
        }

        return $cols;
    }

    /**
     * Parse atlas page spec like: 1,3,4-7 into exact pages + ranges.
     * Invalid tokens are ignored.
     *
     * @return array{pages: array<int>, ranges: array<array{0:int,1:int}>}
     */
    /**
     * Limit a magnitude or surface brightness column to [min, max]. An unknown
     * value (NULL or the placeholder 99.9) never matches the range, so a
     * minimum no longer lets the placeholder through; with $includeUnknown
     * the objects with an unknown value are added to the results.
     */
    private function applyBrightnessRange($query, string $column, string $min, string $max, bool $includeUnknown): void
    {
        $hasMin = $min !== '' && is_numeric($min);
        $hasMax = $max !== '' && is_numeric($max);
        if (! $hasMin && ! $hasMax) {
            return;
        }

        $query->where(function ($q) use ($column, $min, $max, $hasMin, $hasMax, $includeUnknown) {
            $q->where(function ($known) use ($column, $min, $max, $hasMin, $hasMax) {
                $known->whereNotNull($column)->where($column, '<', 99.0);
                if ($hasMin) {
                    $known->where($column, '>=', floatval($min));
                }
                if ($hasMax) {
                    $known->where($column, '<=', floatval($max));
                }
            });

            if ($includeUnknown) {
                $q->orWhereNull($column)->orWhere($column, '>=', 99.0);
            }
        });
    }

    private function parseAtlasPageSpec(string $spec): array
    {
        $pages = [];
        $ranges = [];

        $tokens = preg_split('/\s*,\s*/', trim($spec)) ?: [];
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }

            if (preg_match('/^(\d+)$/', $token, $m) === 1) {
                $p = intval($m[1]);
                if ($p >= 0) {
                    $pages[] = $p;
                }
                continue;
            }

            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $token, $m) === 1) {
                $a = intval($m[1]);
                $b = intval($m[2]);
                if ($a >= 0 && $b >= 0) {
                    $ranges[] = [$a <= $b ? $a : $b, $a <= $b ? $b : $a];
                }
            }
        }

        $pages = array_values(array_unique($pages));
        return ['pages' => $pages, 'ranges' => $ranges];
    }

    private function currentObservingListId(): ?int
    {
        if (empty($this->observingLists)) {
            return null;
        }

        $firstListId = (int) ($this->observingLists[0] ?? 0);
        return $firstListId > 0 && in_array($firstListId, $this->viewableObservingListIds(), true) ? $firstListId : null;
    }

    /**
     * The chosen lists the viewer may see: the ids come from the query string and
     * the browser, and a private list's objects and times are its owner's only.
     *
     * @return list<int>
     */
    private function viewableObservingListIds(): array
    {
        $key = implode(',', $this->observingLists);
        if ($this->viewableListIds === null || $this->viewableListIds[0] !== $key) {
            $this->viewableListIds = [$key, ObservingList::viewableIds($this->observingLists, Auth::user())];
        }

        return $this->viewableListIds[1];
    }

    private function currentVisibleObjectNames(): array
    {
        try {
            $records = $this->records;
        } catch (\Throwable $_) {
            return [];
        }

        if ($records instanceof LengthAwarePaginator || $records instanceof Paginator) {
            $rows = collect($records->items());
        } elseif ($records instanceof Collection) {
            $rows = $records;
        } else {
            $rows = collect();
        }

        return $rows
            ->map(function ($row) {
                return trim((string) ($row->obj_name ?? $row->name ?? $row->display_name ?? ''));
            })
            ->filter(fn($name) => $name !== '')
            ->values()
            ->all();
    }

    private function canModifyActiveList(): bool
    {
        if ($this->canModifyActiveListCached !== null) {
            return $this->canModifyActiveListCached;
        }

        $user = Auth::user();
        if (!$user) {
            $this->canModifyActiveListCached = false;
            return false;
        }

        /** @var ActiveObservingListService $svc */
        $svc = app(ActiveObservingListService::class);
        $activeList = $svc->getActiveList($user);

        if (!$activeList) {
            $this->canModifyActiveListCached = true;
            return true;
        }

        $this->canModifyActiveListCached = $user->can('addItem', $activeList);
        return $this->canModifyActiveListCached;
    }

    public function actionRules(mixed $row): array
    {
        return [
            [
                'forAction' => 'stripe_odd',
                'rule' => [
                    'loop' => function ($loop) {
                        return (isset($loop->index) && intval($loop->index) % 2 === 0);
                    },
                    'setAttribute' => ['attribute' => 'class', 'value' => 'dsl-row-odd']
                ]
            ],
            [
                'forAction' => 'stripe_even',
                'rule' => [
                    'loop' => function ($loop) {
                        return (isset($loop->index) && intval($loop->index) % 2 === 1);
                    },
                    'setAttribute' => ['attribute' => 'class', 'value' => 'dsl-row-even']
                ]
            ],
        ];
    }

    private function getCachedEyepieces($user): array
    {
        if ($this->cachedEyepieces !== null)
            return $this->cachedEyepieces;
        $this->cachedEyepieces = [];
        try {
            if (!$user || !isset($user->id))
                return $this->cachedEyepieces;
            $eps = \App\Models\Eyepiece::where('user_id', $user->id)
                ->where('active', 1)
                ->orderBy('focal_length_mm', 'asc')
                ->limit(200)
                ->get();
            foreach ($eps as $ep) {
                $this->cachedEyepieces[] = $ep;
            }
        } catch (\Throwable $_) {
        }
        return $this->cachedEyepieces;
    }
}


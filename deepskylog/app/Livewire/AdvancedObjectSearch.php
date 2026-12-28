<?php

namespace App\Livewire;

use App\Support\SchemaColumns;
use App\Models\SavedObjectSearch;
use App\Services\ObservationComparison;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class AdvancedObjectSearch extends Component
{
    // Which filter rows are currently active (keyed by filter type)
    public array $activeFilters = [];

    // ── Constellation filter ──────────────────────────────────────────────
    public array $constellations = [];          // selected IAU abbreviations

    // ── Object type filter ────────────────────────────────────────────────
    public array $objectTypes = [];             // selected deepskytypes.code values

    // ── Object categories (source_table) filter ───────────────────────────
    public array $objectCategories = [];        // selected source_table values
    // Available category keys (never changed at runtime)
    public array $allCategories = [
        'objects' => 'Deep-sky objects',
        'cometobjects' => 'Comets',
        'planets' => 'Planets',
        'moons' => 'Moons',
        'asteroids' => 'Asteroids',
        'lunar_features' => 'Lunar features',
        'atmospheric_phenomena' => 'Atmospheric phenomena',
    ];

    // ── Catalog include / exclude ─────────────────────────────────────────
    public array $catalogsInclude = [];
    public array $catalogsExclude = [];

    // ── Magnitude ─────────────────────────────────────────────────────────
    public string $magMin = '';
    public string $magMax = '';

    // ── Surface brightness ────────────────────────────────────────────────
    public string $subrMin = '';
    public string $subrMax = '';

    // ── Also show objects with an unknown magnitude / surface brightness ──
    public bool $magUnknown = false;
    public bool $subrUnknown = false;

    // ── Diameter 1 (arcmin) ───────────────────────────────────────────────
    public string $diam1Min = '';
    public string $diam1Max = '';

    // ── Diameter 2 (arcmin) ───────────────────────────────────────────────
    public string $diam2Min = '';
    public string $diam2Max = '';

    // ── Diam1/Diam2 ratio ────────────────────────────────────────────────
    public string $ratioMin = '';
    public string $ratioMax = '';

    // ── Contrast reserve ──────────────────────────────────────────────────
    public string $contrastReserveMin = '';
    public string $contrastReserveMax = '';

    // ── RA (hours, 0-24) ─────────────────────────────────────────────────
    public string $raMin = '';
    public string $raMax = '';

    // ── Dec (degrees, -90 to +90) ─────────────────────────────────────────
    public string $declMin = '';
    public string $declMax = '';

    // ── Observing status ───────────────────────────────────────────────────
    public string $observingStatus = 'all';
    // All available observing status options (including user-specific ones)
    private array $allObservingStatusOptions = [
        'all' => 'All objects, seen or not',
        'seen_any' => 'Only objects that have already been seen',
        'drawn_any' => 'Only objects that have been drawn',
        'unseen_any' => 'Only objects that haven\'t been seen',
        'undrawn_any' => 'Only objects that haven\'t been drawn',
        'seen_by_me' => 'Only objects that have been seen by me',
        'drawn_by_me' => 'Only objects that have been drawn by me',
        'unseen_by_me' => 'Only objects that haven\'t been seen by me',
        'undrawn_by_me' => 'Only objects that haven\'t been drawn by me',
        'seen_by_others_not_me' => 'Already seen by someone else but not by me',
        'drawn_by_others_not_me' => 'Already drawn by someone else but not by me',
    ];

    // ── Observing lists (legacy DB) ───────────────────────────────────────
    public array $observingLists = [];
    public string $observingListsMode = 'in';
    public array $observingListsModeOptions = [
        'in' => 'In selected observing list(s)',
        'not_in' => 'Not in selected observing list(s)',
    ];

    // ── Compare my observations (see ObservationComparison) ───────────────
    public string $compareBy = ObservationComparison::BY_INSTRUMENT;
    public string $compareSeen = '';
    public string $compareNotSeen = '';
    public string $compareSqm = '';
    public string $compareSkyDirection = ObservationComparison::SKY_POOR_NOT_DARK;
    public array $compareByOptions = [
        ObservationComparison::BY_INSTRUMENT => 'Instrument',
        ObservationComparison::BY_LOCATION => 'Location',
        ObservationComparison::BY_SKY => 'Sky quality (SQM)',
    ];
    public array $compareSkyDirectionOptions = [
        ObservationComparison::SKY_POOR_NOT_DARK => 'Seen under a brighter sky, not yet under a darker one',
        ObservationComparison::SKY_DARK_NOT_POOR => 'Seen under a darker sky, not yet under a brighter one',
    ];

    // ── Double stars my standard telescope splits (DoubleStarResolvability) ──
    public string $doubleStars = 'split';
    public array $doubleStarsOptions = [
        'split' => 'Double stars my standard telescope splits',
        'not_split' => 'Double stars my standard telescope does not split yet',
    ];

    // ── Saved searches ────────────────────────────────────────────────────
    public string $saveName = '';

    // ── Sketch of the week / month (see SketchChoices) ────────────────────
    public string $sketches = 'week_or_month';
    public array $sketchesOptions = [
        'week_or_month' => 'Objects with a sketch of the week or month',
        'week' => 'Objects with a sketch of the week',
        'month' => 'Objects with a sketch of the month',
        'none' => 'Objects without a sketch of the week or month',
    ];
    public array $nameSearchCatalogs = [];
    public string $nameSearchNumber = '';
    public string $nameText = '';
    public string $descriptionText = '';
    public string $descriptionMode = 'and';
    public array $descriptionModeOptions = [
        'and' => 'Match all words (AND)',
        'or' => 'Match any word (OR)',
    ];
    public string $atlasCode = '';
    public string $atlasPageSpec = '';
    public string $atlasPageMin = '';
    public string $atlasPageMax = '';
    public ?int $loadedId = null;

    // ── Validation message ────────────────────────────────────────────────
    public string $errorMessage = '';
    public bool $isContrastReserveConfigured = false;

    // ── Available filter types (not yet added) ────────────────────────────
    public array $availableFilterTypes = [];

    // ── Prefetched option lists (loaded in mount) ─────────────────────────
    public array $allConstellations = [];
    public array $allObjectTypes = [];
    public array $allCatalogs = [];
    public array $allAtlases = [];
    public array $allObservingLists = [];
    public array $myInstruments = [];
    public array $myLocations = [];

    public function mount(array $filters = []): void
    {
        $this->allConstellations = DB::table('constellations')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->toArray();

        $this->allObjectTypes = DB::table('deepskytypes')
            ->orderBy('name')
            ->pluck('name', 'code')
            ->toArray();

        $catalogList = DB::table('objectnames')
            ->select('catalog')
            ->whereNotNull('catalog')
            ->where('catalog', '<>', '')
            ->distinct()
            ->orderBy('catalog')
            ->pluck('catalog')
            ->toArray();
        // Associative format (value => label) required by the searchable-multiselect component
        $this->allCatalogs = array_combine($catalogList, $catalogList);

        // Only expose atlases that have a corresponding column on the objects table.
        $atlasOptions = DB::table('atlases')
            ->orderBy('name')
            ->get(['code', 'name']);
        $this->allAtlases = $atlasOptions
            ->filter(fn($a) => preg_match('/^[A-Za-z0-9_]+$/', (string) $a->code) && SchemaColumns::has('objects', (string) $a->code))
            ->mapWithKeys(fn($a) => [(string) $a->code => (string) $a->name])
            ->toArray();

        // Observing lists: user's owned + subscribed (if logged in) + all public lists
        try {
            $authUser = Auth::user();
            $userId = $authUser?->id;

            // Get all accessible lists: owned, subscribed, and public
            $ownedLists = [];
            $subscribedLists = [];
            $publicLists = [];

            if ($userId) {
                // User's owned lists
                $ownedLists = DB::table('observing_lists')
                    ->where('owner_user_id', $userId)
                    ->orderBy('name')
                    ->get(['id', 'name', 'public', 'owner_user_id'])
                    ->mapWithKeys(function ($list) use ($authUser) {
                        $displayName = html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $label = $displayName . ' (' . $authUser->username . ')';
                        $key = $list->id;
                        return [$key => $label];
                    })
                    ->toArray();

                // User's subscribed lists
                $subscribedLists = DB::table('observing_list_subscriptions')
                    ->join('observing_lists', 'observing_list_subscriptions.observing_list_id', '=', 'observing_lists.id')
                    ->join('users', 'observing_lists.owner_user_id', '=', 'users.id')
                    ->where('observing_list_subscriptions.user_id', $userId)
                    ->orderBy('observing_lists.name')
                    ->get(['observing_lists.id', 'observing_lists.name', 'users.username'])
                    ->mapWithKeys(function ($list) {
                        $displayName = html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $label = $displayName . ' (' . $list->username . ')';
                        $key = $list->id;
                        return [$key => $label];
                    })
                    ->toArray();
            }

            // Public lists (always available)
            $publicLists = DB::table('observing_lists')
                ->join('users', 'observing_lists.owner_user_id', '=', 'users.id')
                ->where('observing_lists.public', 1)
                // When logged in, exclude user's own lists to avoid duplicates
                ->where(function ($q) use ($userId) {
                    if ($userId) {
                        $q->where('observing_lists.owner_user_id', '<>', $userId);
                    }
                })
                ->orderBy('observing_lists.name')
                ->get(['observing_lists.id', 'observing_lists.name', 'users.username'])
                ->mapWithKeys(function ($list) {
                    $displayName = html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $label = $displayName . ' (' . $list->username . ') - ' . __('public');
                    $key = $list->id;
                    return [$key => $label];
                })
                ->toArray();

            // Combine all lists (owned + subscribed + public); + keeps the list ids
            // as keys, array_merge() would renumber them
            // + keeps the list ids as keys (array_merge() would renumber them);
            // the lists the observer is working on first
            $this->allObservingLists = \App\Models\ObservingListPin::first($ownedLists + $subscribedLists + $publicLists, $userId);
        } catch (\Throwable $_) {
            $this->allObservingLists = [];
        }

        // The observer's own instruments and locations, for comparing their observations
        if ($userId = Auth::id()) {
            $decode = fn ($rows) => $rows
                ->map(fn ($name) => html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                ->toArray();
            $this->myInstruments = $decode(DB::table('instruments')->where('user_id', $userId)->orderBy('name')->pluck('name', 'id'));
            $this->myLocations = $decode(DB::table('locations')->where('user_id', $userId)->orderBy('name')->pluck('name', 'id'));
        }

        try {
            $authUser = Auth::user();
            $this->isContrastReserveConfigured = (bool) ($authUser && $authUser->standardLocation && $authUser->stdtelescope);
        } catch (\Throwable $_) {
            $this->isContrastReserveConfigured = false;
        }

        if (!empty($filters)) {
            $this->hydrateFromFilters($filters);
        }

        $this->refreshAvailableFilterTypes();
    }

    private function hydrateFromFilters(array $filters): void
    {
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

        $status = (string) ($filters['observing_status'] ?? 'all');
        // Validate against available options (filtered based on authentication)
        $availableOptions = $this->observingStatusOptions;
        $this->observingStatus = array_key_exists($status, $availableOptions) ? $status : 'all';

        $this->observingLists = array_values(array_filter(array_map('strval', (array) ($filters['observing_lists'] ?? []))));
        $listMode = (string) ($filters['observing_lists_mode'] ?? 'in');
        $this->observingListsMode = array_key_exists($listMode, $this->observingListsModeOptions) ? $listMode : 'in';

        $active = array_values(array_filter(array_map('strval', (array) ($filters['activeFilters'] ?? []))));

        $rawNameCatalogs = $filters['name_search_catalogs'] ?? ($filters['name_search_catalog'] ?? []);
        if (!is_array($rawNameCatalogs)) {
            $rawNameCatalogs = [$rawNameCatalogs];
        }
        $this->nameSearchCatalogs = array_values(array_filter(array_map('strval', $rawNameCatalogs), fn($v) => $v !== ''));
        $this->nameSearchNumber = (string) ($filters['name_search_number'] ?? '');
        $this->nameText = (string) ($filters['name_text'] ?? '');
        $this->descriptionText = (string) ($filters['description_text'] ?? '');
        $mode = (string) ($filters['description_mode'] ?? 'and');
        $this->descriptionMode = array_key_exists($mode, $this->descriptionModeOptions) ? $mode : 'and';
        $this->atlasCode = (string) ($filters['atlas_code'] ?? '');
        $this->atlasPageSpec = (string) ($filters['atlas_page_spec'] ?? '');
        $this->atlasPageMin = (string) ($filters['atlas_page_min'] ?? '');
        $this->atlasPageMax = (string) ($filters['atlas_page_max'] ?? '');

        $compareBy = (string) ($filters['compare_by'] ?? '');
        $this->compareBy = in_array($compareBy, ObservationComparison::BY, true) ? $compareBy : ObservationComparison::BY_INSTRUMENT;
        $this->compareSeen = (string) ($filters['compare_seen'] ?? '');
        $this->compareNotSeen = (string) ($filters['compare_not_seen'] ?? '');
        $this->compareSqm = (string) ($filters['compare_sqm'] ?? '');
        $direction = (string) ($filters['compare_sky_direction'] ?? '');
        $this->compareSkyDirection = in_array($direction, ObservationComparison::SKY_DIRECTIONS, true)
            ? $direction
            : ObservationComparison::SKY_POOR_NOT_DARK;

        $doubleStars = (string) ($filters['double_stars'] ?? '');
        $this->doubleStars = array_key_exists($doubleStars, $this->doubleStarsOptions) ? $doubleStars : 'split';

        $sketches = (string) ($filters['sketches'] ?? '');
        $this->sketches = array_key_exists($sketches, $this->sketchesOptions) ? $sketches : 'week_or_month';

        if (empty($active)) {
            if (!empty($this->constellations))
                $active[] = 'constellations';
            if (!empty($this->objectTypes))
                $active[] = 'objectTypes';
            if (!empty($this->objectCategories))
                $active[] = 'objectCategories';
            if (!empty($this->catalogsInclude))
                $active[] = 'catalogsInclude';
            if (!empty($this->catalogsExclude))
                $active[] = 'catalogsExclude';
            if ($this->magMin !== '' || $this->magMax !== '')
                $active[] = 'magnitude';
            if ($this->subrMin !== '' || $this->subrMax !== '')
                $active[] = 'surfaceBrightness';
            if ($this->diam1Min !== '' || $this->diam1Max !== '')
                $active[] = 'diam1';
            if ($this->diam2Min !== '' || $this->diam2Max !== '')
                $active[] = 'diam2';
            if ($this->ratioMin !== '' || $this->ratioMax !== '')
                $active[] = 'ratio';
            if ($this->contrastReserveMin !== '' || $this->contrastReserveMax !== '')
                $active[] = 'contrastReserve';
            if ($this->raMin !== '' || $this->raMax !== '')
                $active[] = 'ra';
            if ($this->declMin !== '' || $this->declMax !== '')
                $active[] = 'decl';
            if ($this->observingStatus !== 'all')
                $active[] = 'observingStatus';
            if (!empty($this->observingLists))
                $active[] = 'observingLists';
            if (!empty($this->nameSearchCatalogs) || $this->nameSearchNumber !== '')
                $active[] = 'nameSearch';
            if ($this->nameText !== '')
                $active[] = 'nameText';
            if ($this->descriptionText !== '')
                $active[] = 'descriptionText';
            if ($this->atlasCode !== '' || $this->atlasPageSpec !== '' || $this->atlasPageMin !== '' || $this->atlasPageMax !== '')
                $active[] = 'atlasPage';
            if ($compareBy !== '')
                $active[] = 'compareObservations';
            if ($doubleStars !== '')
                $active[] = 'doubleStars';
            if ($sketches !== '')
                $active[] = 'sketches';
        }

        $this->activeFilters = array_values(array_intersect($this->validFilterTypes(), array_unique($active)));
    }

    // ── Filter row management ─────────────────────────────────────────────

    public function addFilter(string $type): void
    {
        if (!in_array($type, $this->validFilterTypes(), true)) {
            return;
        }
        if (in_array($type, $this->activeFilters, true)) {
            return;
        }
        $this->activeFilters[] = $type;
        $this->refreshAvailableFilterTypes();
    }

    public function removeFilter(string $type): void
    {
        $this->activeFilters = array_values(array_filter($this->activeFilters, fn($f) => $f !== $type));
        $this->refreshAvailableFilterTypes();
        // Reset values for this filter type so they don't ghost into searches
        $this->resetFilterValues($type);
    }

    private function resetFilterValues(string $type): void
    {
        match ($type) {
            'constellations' => $this->constellations = [],
            'objectTypes' => $this->objectTypes = [],
            'objectCategories' => $this->objectCategories = [],
            'catalogsInclude' => $this->catalogsInclude = [],
            'catalogsExclude' => $this->catalogsExclude = [],
            'magnitude' => [$this->magMin, $this->magMax, $this->magUnknown] = ['', '', false],
            'surfaceBrightness' => [$this->subrMin, $this->subrMax, $this->subrUnknown] = ['', '', false],
            'diam1' => [$this->diam1Min, $this->diam1Max] = ['', ''],
            'diam2' => [$this->diam2Min, $this->diam2Max] = ['', ''],
            'ratio' => [$this->ratioMin, $this->ratioMax] = ['', ''],
            'contrastReserve' => [$this->contrastReserveMin, $this->contrastReserveMax] = ['', ''],
            'ra' => [$this->raMin, $this->raMax] = ['', ''],
            'decl' => [$this->declMin, $this->declMax] = ['', ''],
            'observingStatus' => $this->observingStatus = 'all',
            'observingLists' => [$this->observingLists, $this->observingListsMode] = [[], 'in'],
            'nameSearch' => [$this->nameSearchCatalogs, $this->nameSearchNumber] = [[], ''],
            'nameText' => $this->nameText = '',
            'descriptionText' => [$this->descriptionText, $this->descriptionMode] = ['', 'and'],
            'atlasPage' => [$this->atlasCode, $this->atlasPageSpec, $this->atlasPageMin, $this->atlasPageMax] = ['', '', '', ''],
            'compareObservations' => [$this->compareBy, $this->compareSeen, $this->compareNotSeen, $this->compareSqm, $this->compareSkyDirection]
                = [ObservationComparison::BY_INSTRUMENT, '', '', '', ObservationComparison::SKY_POOR_NOT_DARK],
            'doubleStars' => $this->doubleStars = 'split',
            'sketches' => $this->sketches = 'week_or_month',
            default => null,
        };
    }

    private function validFilterTypes(): array
    {
        $types = [
            'constellations',
            'objectTypes',
            'objectCategories',
            'catalogsInclude',
            'catalogsExclude',
            'magnitude',
            'surfaceBrightness',
            'diam1',
            'diam2',
            'ratio',
            'contrastReserve',
            'ra',
            'decl',
            'observingStatus',
            'observingLists',
            'nameSearch',
            'nameText',
            'descriptionText',
            'atlasPage',
            'sketches',
        ];
        // Comparing observations needs the observer's own observations
        if (Auth::check()) {
            $types[] = 'compareObservations';
            // Needs the observer's standard telescope
            $types[] = 'doubleStars';
        }

        return $types;
    }

    private function filterTypeLabels(): array
    {
        return [
            'constellations' => __('Constellations'),
            'objectTypes' => __('Object type'),
            'objectCategories' => __('Object categories'),
            'catalogsInclude' => __('Include catalogs'),
            'catalogsExclude' => __('Exclude catalogs'),
            'magnitude' => __('Magnitude (min/max)'),
            'surfaceBrightness' => __('Surface brightness (min/max)'),
            'diam1' => __('Diameter 1 arcmin (min/max)'),
            'diam2' => __('Diameter 2 arcmin (min/max)'),
            'ratio' => __('Diam1/Diam2 ratio (min/max)'),
            'contrastReserve' => __('Contrast reserve (min/max)'),
            'ra' => __('Right ascension hours (min/max)'),
            'decl' => __('Declination degrees (min/max)'),
            'observingStatus' => __('Observing status'),
            'observingLists' => __('Observing lists'),
            'nameSearch' => __('Object name'),
            'nameText' => __('Name contains text'),
            'descriptionText' => __('Description contains text'),
            'atlasPage' => __('Atlas page'),
            'compareObservations' => __('Seen with one instrument or location, not yet with another'),
            'doubleStars' => __('Double stars my telescope splits'),
            'sketches' => __('Sketch of the week / month'),
        ];
    }

    private function refreshAvailableFilterTypes(): void
    {
        $labels = $this->filterTypeLabels();
        $this->availableFilterTypes = [];
        foreach ($this->validFilterTypes() as $type) {
            if (!in_array($type, $this->activeFilters, true)) {
                $this->availableFilterTypes[$type] = $labels[$type];
            }
        }
    }

    // ── Search ────────────────────────────────────────────────────────────

    public function search(): void
    {
        $this->errorMessage = '';

        if (in_array('compareObservations', $this->activeFilters, true) && ($error = $this->compareError()) !== null) {
            $this->errorMessage = $error;
            return;
        }

        $params = $this->buildParams();

        if (empty($params)) {
            $this->errorMessage = __('Please add at least one filter before searching.');
            return;
        }

        // Give the form page the criteria in its URL first, so the browser's
        // Back button returns to the filled-in form instead of an empty one.
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $this->js(sprintf(
            "history.replaceState(history.state, '', %s); window.location.assign(%s)",
            json_encode(route('search.advanced', $params), $flags),
            json_encode(route('search.advanced.results', $params), $flags)
        ));
    }

    private function buildParams(): array
    {
        $params = [];

        if (in_array('constellations', $this->activeFilters) && !empty($this->constellations)) {
            $params['constellations'] = $this->constellations;
        }
        if (in_array('objectTypes', $this->activeFilters) && !empty($this->objectTypes)) {
            $params['object_types'] = $this->objectTypes;
        }
        if (in_array('objectCategories', $this->activeFilters) && !empty($this->objectCategories)) {
            $params['object_categories'] = $this->objectCategories;
        }
        if (in_array('catalogsInclude', $this->activeFilters) && !empty($this->catalogsInclude)) {
            $params['catalogs_include'] = $this->catalogsInclude;
        }
        if (in_array('catalogsExclude', $this->activeFilters) && !empty($this->catalogsExclude)) {
            $params['catalogs_exclude'] = $this->catalogsExclude;
        }
        if (in_array('magnitude', $this->activeFilters)) {
            if ($this->magMin !== '')
                $params['mag_min'] = $this->magMin;
            if ($this->magMax !== '')
                $params['mag_max'] = $this->magMax;
            if ($this->magUnknown)
                $params['mag_unknown'] = 1;
        }
        if (in_array('surfaceBrightness', $this->activeFilters)) {
            if ($this->subrMin !== '')
                $params['subr_min'] = $this->subrMin;
            if ($this->subrMax !== '')
                $params['subr_max'] = $this->subrMax;
            if ($this->subrUnknown)
                $params['subr_unknown'] = 1;
        }
        if (in_array('diam1', $this->activeFilters)) {
            if ($this->diam1Min !== '')
                $params['diam1_min'] = $this->diam1Min;
            if ($this->diam1Max !== '')
                $params['diam1_max'] = $this->diam1Max;
        }
        if (in_array('diam2', $this->activeFilters)) {
            if ($this->diam2Min !== '')
                $params['diam2_min'] = $this->diam2Min;
            if ($this->diam2Max !== '')
                $params['diam2_max'] = $this->diam2Max;
        }
        if (in_array('ratio', $this->activeFilters)) {
            if ($this->ratioMin !== '')
                $params['ratio_min'] = $this->ratioMin;
            if ($this->ratioMax !== '')
                $params['ratio_max'] = $this->ratioMax;
        }
        if (in_array('contrastReserve', $this->activeFilters)) {
            if ($this->contrastReserveMin !== '')
                $params['cr_min'] = $this->contrastReserveMin;
            if ($this->contrastReserveMax !== '')
                $params['cr_max'] = $this->contrastReserveMax;
        }
        if (in_array('ra', $this->activeFilters)) {
            if ($this->raMin !== '')
                $params['ra_min'] = $this->raMin;
            if ($this->raMax !== '')
                $params['ra_max'] = $this->raMax;
        }
        if (in_array('decl', $this->activeFilters)) {
            if ($this->declMin !== '')
                $params['decl_min'] = $this->declMin;
            if ($this->declMax !== '')
                $params['decl_max'] = $this->declMax;
        }
        if (in_array('observingStatus', $this->activeFilters) && $this->observingStatus !== 'all') {
            $params['observing_status'] = $this->observingStatus;
        }
        if (in_array('observingLists', $this->activeFilters) && !empty($this->observingLists)) {
            $params['observing_lists'] = $this->observingLists;
            if ($this->observingListsMode !== 'in') {
                $params['observing_lists_mode'] = $this->observingListsMode;
            }
        }

        if (in_array('nameSearch', $this->activeFilters)) {
            if (!empty($this->nameSearchCatalogs))
                $params['name_search_catalogs'] = $this->nameSearchCatalogs;
            if ($this->nameSearchNumber !== '')
                $params['name_search_number'] = $this->nameSearchNumber;
        }
        if (in_array('nameText', $this->activeFilters) && $this->nameText !== '') {
            $params['name_text'] = $this->nameText;
        }
        if (in_array('descriptionText', $this->activeFilters) && $this->descriptionText !== '') {
            $params['description_text'] = $this->descriptionText;
            if ($this->descriptionMode !== 'and') {
                $params['description_mode'] = $this->descriptionMode;
            }
        }

        if (in_array('atlasPage', $this->activeFilters)) {
            if ($this->atlasCode !== '')
                $params['atlas_code'] = $this->atlasCode;
            if ($this->atlasPageSpec !== '') {
                $params['atlas_page_spec'] = $this->atlasPageSpec;
            }
            if ($this->atlasPageMin !== '')
                $params['atlas_page_min'] = $this->atlasPageMin;
            if ($this->atlasPageMax !== '')
                $params['atlas_page_max'] = $this->atlasPageMax;
        }

        if (in_array('compareObservations', $this->activeFilters)) {
            $params = array_merge($params, $this->compareParams());
        }
        if (in_array('doubleStars', $this->activeFilters) && array_key_exists($this->doubleStars, $this->doubleStarsOptions)) {
            $params['double_stars'] = $this->doubleStars;
        }
        if (in_array('sketches', $this->activeFilters) && array_key_exists($this->sketches, $this->sketchesOptions)) {
            $params['sketches'] = $this->sketches;
        }

        return $params;
    }

    /**
     * The query parameters of the "compare my observations" filter, empty
     * while it is incomplete.
     */
    private function compareParams(): array
    {
        if ($this->compareBy === ObservationComparison::BY_SKY) {
            if ($this->compareSqm === '') {
                return [];
            }

            return [
                'compare_by' => $this->compareBy,
                'compare_sqm' => $this->compareSqm,
                'compare_sky_direction' => $this->compareSkyDirection,
            ];
        }
        if (!in_array($this->compareBy, ObservationComparison::BY, true) || $this->compareSeen === '' || $this->compareNotSeen === '') {
            return [];
        }

        return [
            'compare_by' => $this->compareBy,
            'compare_seen' => $this->compareSeen,
            'compare_not_seen' => $this->compareNotSeen,
        ];
    }

    /**
     * Why the "compare my observations" filter can't be searched on, or null.
     */
    private function compareError(): ?string
    {
        if ($this->compareBy === ObservationComparison::BY_SKY) {
            $sqm = $this->compareSqm;
            if (!is_numeric($sqm) || (float) $sqm < ObservationComparison::MIN_SQM || (float) $sqm > ObservationComparison::MAX_SQM) {
                return __('Enter an SQM between :min and :max.', ['min' => 10, 'max' => 22]);
            }

            return null;
        }
        if ($this->compareSeen === '' || $this->compareNotSeen === '') {
            return __('Choose both what you saw the objects with and what you did not see them with yet.');
        }
        if ($this->compareSeen === $this->compareNotSeen) {
            return __('Choose two different ones to compare.');
        }

        return null;
    }

    /**
     * Switching between instruments and locations empties the choices, as
     * their ids mean something else.
     */
    public function updatedCompareBy(): void
    {
        $this->compareSeen = '';
        $this->compareNotSeen = '';
    }

    // ── Saved searches ────────────────────────────────────────────────────

    public function saveSearch(): void
    {
        $user = Auth::user();
        if (!$user) {
            $this->errorMessage = __('You must be logged in to save searches.');
            return;
        }
        $name = trim($this->saveName);
        if ($name === '') {
            $this->errorMessage = __('Please enter a name for the saved search.');
            return;
        }
        $params = $this->buildParams();
        if (empty($params)) {
            $this->errorMessage = __('No filters to save.');
            return;
        }

        $saved = SavedObjectSearch::create([
            'user_id' => $user->id,
            'name' => $name,
            'filters' => array_merge(['activeFilters' => $this->activeFilters], $params),
        ]);

        $this->loadedId = $saved->id;
        $this->saveName = '';
        $this->errorMessage = '';
    }

    public function loadSearch(int $id): void
    {
        $user = Auth::user();
        if (!$user)
            return;

        $saved = SavedObjectSearch::where('id', $id)->where('user_id', $user->id)->first();
        if (!$saved)
            return;

        $filters = $saved->filters;
        $this->hydrateFromFilters($filters);
        $this->loadedId = $id;
        $this->errorMessage = '';
        $this->refreshAvailableFilterTypes();
    }

    public function deleteSearch(int $id): void
    {
        $user = Auth::user();
        if (!$user)
            return;
        SavedObjectSearch::where('id', $id)->where('user_id', $user->id)->delete();
        if ($this->loadedId === $id) {
            $this->loadedId = null;
        }
    }

    public function getSavedSearchesProperty(): array
    {
        $user = Auth::user();
        if (!$user)
            return [];
        return SavedObjectSearch::where('user_id', $user->id)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
    }

    public function getObservingStatusOptionsProperty(): array
    {
        // When not logged in, only show options that don't require a user context
        if (!Auth::check()) {
            return array_filter(
                $this->allObservingStatusOptions,
                fn($key) => !in_array($key, [
                    'seen_by_me',
                    'drawn_by_me',
                    'unseen_by_me',
                    'undrawn_by_me',
                    'seen_by_others_not_me',
                    'drawn_by_others_not_me',
                ]),
                ARRAY_FILTER_USE_KEY
            );
        }
        return $this->allObservingStatusOptions;
    }

    public function render()
    {
        return view('livewire.advanced-object-search', [
            'savedSearches' => $this->savedSearches,
            'observingStatusOptions' => $this->observingStatusOptions,
        ]);
    }
}

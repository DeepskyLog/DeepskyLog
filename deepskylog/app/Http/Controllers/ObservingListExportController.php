<?php

namespace App\Http\Controllers;

use App\Livewire\AdvancedObjectSearchTable;
use App\Models\ObservingList;
use App\Services\Import\OalSchemaValidator;
use App\Services\Oal\OalWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ObservingListExportController extends Controller
{
    public function namesPdf(Request $request, ObservingList $list)
    {
        // Outside the try: an unauthorized user must get a 403, not "Failed to generate".
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $names = $rows->pluck('display_name')->filter()->values();
            $title = __('Objects in observing list ":name"', ['name' => $list->name]);
            $html = view('pdf.nearby_names', ['names' => $names, 'title' => $title])->render();

            return $this->streamPdf(
                $html,
                $this->buildExportFilename($list, 'pdf', true),
                'portrait',
                __('Failed to generate observing list names PDF')
            );
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::namesPdf failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate observing list names PDF'));
        }
    }

    public function tablePdf(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [$comp, $rows] = $this->resolveRows($list);

            $data = $rows->map(function ($row) use ($comp) {
                return [
                    'name' => $row->display_name ?? $row->name ?? '',
                    'ra' => $this->formatRAColon($row->obj_ra ?? $row->ra ?? null),
                    'decl' => $this->formatDecColon($row->obj_decl ?? $row->decl ?? null),
                    'type' => $row->type_name ?? $row->source_type ?? '',
                    'constellation' => $row->constellation ?? '',
                    'mag' => (is_numeric($row->mag) && floatval($row->mag) != 99.9 && floatval($row->mag) != 0.0) ? (string) $row->mag : '-',
                    'sb' => (is_numeric($row->subr) && floatval($row->subr) != 99.9 && floatval($row->subr) != 0.0) ? (string) $row->subr : '-',
                    'diameter' => $this->formatDiameter($row->diam1 ?? null, $row->diam2 ?? null, $row->pa ?? null),
                    'atlas_page' => $row->atlas_page ?? '-',
                    'cr' => isset($row->computed_contrast_reserve) && is_numeric($row->computed_contrast_reserve)
                        ? number_format(round(floatval($row->computed_contrast_reserve), 2), 2)
                        : ($row->computed_contrast_reserve_category ?? '-'),
                    'best_mag' => $this->computeBestMagForExport($row, $comp),
                    'seen' => isset($row->total_observations) ? (string) $row->total_observations : '-',
                    'last_seen' => $row->your_last_seen_date ?? '-',
                ];
            })->toArray();

            $title = __('Observing list ":name"', ['name' => $list->name]);
            $html = view('pdf.nearby_objects_table', ['rows' => $data, 'title' => $title])->render();

            return $this->streamPdf(
                $html,
                $this->buildExportFilename($list, 'pdf'),
                'landscape',
                __('Failed to generate observing list PDF')
            );
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::tablePdf failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate observing list PDF'));
        }
    }

    public function argoNavis(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $typeMap = [
                'ASTER' => 'ASTERISM',
                'BRTNB' => 'BRIGHT',
                'DRKNB' => 'DARK',
                'EMINB' => 'NEBULA',
                'GALCL' => 'GALAXY CL',
                'GALXY' => 'GALAXY',
                'GLOCL' => 'GLOBULAR',
                'GXADN' => 'NEBULA',
                'GXAGC' => 'GLOBULAR',
                'GACAN' => 'NEBULA',
                'HII' => 'NEBULA',
                'LMCCN' => 'NEBULA',
                'LMCDN' => 'NEBULA',
                'LMCGC' => 'GLOBULAR',
                'LMCOC' => 'OPEN',
                'NONEX' => 'USER',
                'OPNCL' => 'OPEN',
                'PLNNB' => 'PLANETARY',
                'REFNB' => 'NEBULA',
                'SMCCN' => 'OPEN',
                'SMCDN' => 'NEBULA',
                'SMCGC' => 'GLOBULAR',
                'SMCOC' => 'OPEN',
                'SNREM' => 'NEBULA',
                'QUASR' => 'USER',
                'WRNEB' => 'NEBULA',
                'AA1STAR' => 'STAR',
                'DS' => 'DOUBLE',
                'AA3STAR' => 'TRIPLE',
                'AA4STAR' => 'ASTERISM',
                'AA8STAR' => 'ASTERISM',
            ];
            $planetNames = array_map('strtolower', ['Mercury', 'Venus', 'Earth', 'Mars', 'Jupiter', 'Saturn', 'Uranus', 'Neptune', 'Moon', 'Sun']);

            $lines = $rows->map(function ($row) use ($typeMap, $planetNames) {
                $name = 'DSL ' . ($row->display_name ?? $row->name ?? '');
                $ra = $this->formatRAColon($row->obj_ra ?? $row->ra ?? null);
                $dec = $this->formatDecColon($row->obj_decl ?? $row->decl ?? null);

                $rawTypeCode = strtoupper(trim((string) ($row->obj_type ?? $row->source_type ?? '')));
                if ($rawTypeCode !== '' && isset($typeMap[$rawTypeCode])) {
                    $type = $typeMap[$rawTypeCode];
                } else {
                    $typeName = $row->type_name ?? '';
                    $type = $typeName ? strtoupper(trim((string) $typeName)) : 'USER';
                }

                $mag = (is_numeric($row->mag) && floatval($row->mag) != 99.9 && floatval($row->mag) != 0.0) ? (string) $row->mag : '';
                $size = $this->formatDiameter($row->diam1 ?? null, $row->diam2 ?? null, $row->pa ?? null);
                $cr = isset($row->computed_contrast_reserve) && is_numeric($row->computed_contrast_reserve)
                    ? number_format(round(floatval($row->computed_contrast_reserve), 2), 2)
                    : ($row->computed_contrast_reserve_category ?? '');
                $best = $this->computeBestMagForExport($row);

                $lowerName = strtolower(trim((string) ($row->display_name ?? $row->name ?? '')));
                $objectId = '4,-1,-1';
                $sourceTable = strtolower(trim((string) ($row->source_table ?? '')));
                if (in_array($sourceTable, ['planets', 'moons', 'cometobjects', 'lunar_features'], true) || in_array($lowerName, $planetNames, true)) {
                    $objectId = '1,-1,-1';
                } else {
                    $typeNameUpper = strtoupper(trim((string) ($row->type_name ?? '')));
                    $starCodes = ['DS', 'AA1STAR', 'AA3STAR', 'AA4STAR', 'AA8STAR'];
                    if ($rawTypeCode !== '' && (in_array($rawTypeCode, $starCodes, true) || str_contains($rawTypeCode, 'STAR') || str_contains($typeNameUpper, 'STAR'))) {
                        $objectId = '2,-1,-1';
                    }
                }

                return implode('|', [$name, $ra, $dec, $type, $mag, implode(';', array_filter([$size, 'CR ' . ($cr === '' ? '-' : $cr), $best]))]);
            })->values()->all();

            $content = implode("\n", $lines) . "\n";

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $this->buildExportFilename($list, 'argo'), ['Content-Type' => 'text/plain']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::argoNavis failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate Argo Navis export'));
        }
    }

    public function skylist(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $planetNames = array_map('strtolower', ['Mercury', 'Venus', 'Earth', 'Mars', 'Jupiter', 'Saturn', 'Uranus', 'Neptune', 'Moon', 'Sun']);

            $blocks = $rows->map(function ($row) use ($planetNames) {
                $catalog = trim((string) ($row->display_name ?? $row->name ?? ''));
                $lowerName = strtolower($catalog);
                $objectId = '4,-1,-1';
                $sourceTable = strtolower(trim((string) ($row->source_table ?? '')));

                if (in_array($sourceTable, ['planets', 'moons', 'cometobjects', 'lunar_features'], true) || in_array($lowerName, $planetNames, true)) {
                    $objectId = '1,-1,-1';
                } else {
                    $rawType = strtoupper(trim((string) ($row->obj_type ?? $row->source_type ?? '')));
                    $typeName = strtoupper(trim((string) ($row->type_name ?? '')));
                    $starCodes = ['DS', 'AA1STAR', 'AA3STAR', 'AA4STAR', 'AA8STAR'];
                    if ($rawType !== '' && (in_array($rawType, $starCodes, true) || str_contains($rawType, 'STAR') || str_contains($typeName, 'STAR'))) {
                        $objectId = '2,-1,-1';
                    }
                }

                $lines = [
                    'SkyObject=BeginObject',
                    '   ObjectID=' . $objectId,
                ];

                if ($catalog !== '') {
                    $lines[] = '   CatalogNumber=' . str_replace("\n", '\\n', $catalog);
                }

                $lines[] = 'EndObject=SkyObject';

                return implode("\n", $lines);
            })->values()->all();

            $content = "SkySafariObservingListVersion=3.0\n" . implode("\n\n", $blocks) . "\n";

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $this->buildExportFilename($list, 'skylist'), ['Content-Type' => 'text/plain']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::skylist failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate SkySafari export'));
        }
    }

    /**
     * The list as a Stellarium single observing list (.sol, the JSON file of
     * Stellarium's Observing list dialog, version 2.1), which its Import
     * button reads. Stellarium finds each object by its designation; the
     * deep-sky objects also carry their J2000 position, which Stellarium uses
     * for an object it does not know. Moving targets carry only their name.
     */
    public function stellarium(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $names = $rows->filter(fn ($row) => ($row->source_table ?? '') === 'objects')
                ->map(fn ($row) => $row->obj_name ?? $row->name)->filter()->unique()->values()->all();
            $constellations = [];
            foreach (array_chunk($names, 500) as $chunk) {
                $constellations += DB::table('objects')->whereIn('name', $chunk)->pluck('con', 'name')->all();
            }

            $starCodes = ['DS', 'AA1STAR', 'AA2STAR', 'AA3STAR', 'AA4STAR', 'AA8STAR'];
            $objects = [];
            $written = [];
            foreach ($rows as $row) {
                $table = strtolower(trim((string) ($row->source_table ?? '')));
                $designation = trim((string) ($table === 'objects' ? ($row->obj_name ?? $row->name) : ($row->name ?? $row->display_name)));
                if ($designation === '' || isset($written[$table . '|' . $designation])) {
                    continue;
                }
                $written[$table . '|' . $designation] = true;

                $object = [
                    'designation' => $designation,
                    'name' => trim((string) ($row->display_name ?? $designation)),
                    'nameI18n' => trim((string) ($row->display_name ?? $designation)),
                    'type' => $table === 'objects' ? 'Nebula' : 'Planet',
                    'objtype' => trim((string) ($row->type_name ?? $row->source_type ?? '')),
                    'ra' => '',
                    'dec' => '',
                    'magnitude' => '',
                    'constellation' => '',
                    'jd' => 0,
                    'location' => '',
                    'landscapeID' => '',
                    'fov' => 0,
                    'isVisibleMarker' => false,
                ];

                if ($table === 'objects') {
                    if (in_array(strtoupper(trim((string) ($row->obj_type ?? ''))), $starCodes, true)) {
                        $object['type'] = 'Star';
                    }
                    if (is_numeric($row->obj_ra ?? null) && is_numeric($row->obj_decl ?? null)) {
                        $object['ra'] = $this->formatRaStellarium((float) $row->obj_ra);
                        $object['dec'] = $this->formatDecStellarium((float) $row->obj_decl);
                    }
                    if (is_numeric($row->mag) && (float) $row->mag !== 99.9 && (float) $row->mag !== 0.0) {
                        $object['magnitude'] = number_format((float) $row->mag, 2, '.', '');
                    }
                    $object['constellation'] = $this->constellationAbbreviation((string) ($constellations[$designation] ?? ''));
                }

                $objects[] = $object;
            }

            $created = now()->format('Y-m-d H:i:s');
            $olud = '{' . Str::uuid()->toString() . '}';
            $document = [
                'defaultListOlud' => '',
                'observingLists' => [
                    $olud => [
                        'name' => (string) $list->name,
                        'description' => trim(html_entity_decode(strip_tags((string) $list->description), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                        'sorting' => '',
                        'creation date' => $created,
                        'last edit' => $created,
                        'objects' => $objects,
                    ],
                ],
                'shortName' => 'Observing list for Stellarium',
                'version' => '2.1',
            ];

            $content = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $this->buildExportFilename($list, 'sol'), ['Content-Type' => 'application/json']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::stellarium failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate Stellarium export'));
        }
    }

    /**
     * DeepskyLog's object types as the type codes of the PiFinder
     * (`OBJ_TYPES` of its obj_types.py). A code outside that set gets no
     * symbol on the PiFinder and is hidden by its Type filter.
     */
    private const PIFINDER_TYPES = [
        'GALXY' => 'Gx', 'GALCL' => 'Gx', 'QUASR' => 'Gx',
        'OPNCL' => 'OC', 'LMCOC' => 'OC', 'SMCOC' => 'OC',
        'GLOCL' => 'Gb', 'GXAGC' => 'Gb', 'LMCGC' => 'Gb', 'SMCGC' => 'Gb',
        'GACAN' => 'C+N', 'LMCCN' => 'C+N', 'SMCCN' => 'C+N',
        'PLNNB' => 'PN',
        'EMINB' => 'Nb', 'REFNB' => 'Nb', 'BRTNB' => 'Nb', 'HII' => 'Nb', 'SNREM' => 'Nb',
        'WRNEB' => 'Nb', 'GXADN' => 'Nb', 'LMCDN' => 'Nb', 'SMCDN' => 'Nb',
        'DRKNB' => 'DN',
        'ASTER' => 'Ast', 'AA4STAR' => 'Ast', 'AA8STAR' => 'Ast',
        'AA1STAR' => '*', 'SNOVA' => '*',
        'DS' => 'D*', 'AA2STAR' => 'D*',
        'AA3STAR' => '***',
    ];

    /**
     * The list in the native format of the PiFinder (`.pifinder`, version 1:
     * docs/ax/catalog/obslist-formats in the PiFinder repository, read by its
     * firmware from June 2026). Every object is a coordinate entry, never a
     * catalog-keyed one: the PiFinder first resolves a coordinate entry by its
     * name in its own catalogs (M 31, NGC 7000, Sh 2-91) and only falls back
     * to our J2000 position, type, magnitude and size for an object it does
     * not know, whereas a catalog-keyed entry it cannot resolve is dropped.
     * Planets and comets carry RA and Dec 0, so the PiFinder finds them by
     * name (it calculates their positions itself) and skips them otherwise;
     * lunar features, which it cannot find, are left out. The notes of the
     * list items are the entries' notes. Objects in the order of the list.
     */
    public function pifinder(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $items = $list->items()->orderBy('sort_order')->orderBy('id')->get(['object_name', 'item_description']);
            $position = [];
            $notes = [];
            foreach ($items as $index => $item) {
                $key = mb_strtolower(trim((string) $item->object_name));
                $position[$key] ??= $index;
                $note = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $item->item_description), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($note !== '') {
                    $notes[$key] ??= $note;
                }
            }
            $keysOf = fn ($row) => array_values(array_filter(array_map(
                fn ($name) => mb_strtolower(trim((string) $name)),
                [$row->name ?? null, $row->obj_name ?? null, $row->display_name ?? null],
            )));
            $rows = $rows->sortBy(function ($row) use ($keysOf, $position) {
                foreach ($keysOf($row) as $key) {
                    if (isset($position[$key])) {
                        return $position[$key];
                    }
                }

                return PHP_INT_MAX;
            })->values();

            $objects = [];
            $written = [];
            foreach ($rows as $row) {
                $table = strtolower(trim((string) ($row->source_table ?? '')));
                if ($table === 'lunar_features') {
                    continue;
                }
                $name = trim(html_entity_decode((string) ($table === 'objects' ? ($row->obj_name ?? $row->name) : ($row->name ?? $row->display_name)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($name === '' || isset($written[$table . '|' . $name])) {
                    continue;
                }
                $written[$table . '|' . $name] = true;

                $object = ['name' => $name, 'obj_type' => '?', 'ra' => 0.0, 'dec' => 0.0];

                if ($table === 'objects') {
                    $type = strtoupper(trim((string) ($row->obj_type ?? '')));
                    $object['obj_type'] = self::PIFINDER_TYPES[$type] ?? '?';
                    if (! is_numeric($row->obj_ra ?? null) || ! is_numeric($row->obj_decl ?? null)) {
                        continue;
                    }
                    $object['ra'] = round(fmod((float) $row->obj_ra * 15.0 + 360.0, 360.0), 5);
                    $object['dec'] = round((float) $row->obj_decl, 5);
                    if (is_numeric($row->mag ?? null) && (float) $row->mag !== 99.9 && (float) $row->mag !== 0.0) {
                        $object['mag'] = round((float) $row->mag, 2);
                    }
                    // A double star stores its separation in diam1, not a size.
                    $major = is_numeric($row->diam1 ?? null) ? (float) $row->diam1 : 0.0;
                    $minor = is_numeric($row->diam2 ?? null) ? (float) $row->diam2 : 0.0;
                    if ($major > 0 && $object['obj_type'] !== 'D*' && $object['obj_type'] !== '***') {
                        $extents = ['shape' => $minor > 0 && $minor < $major ? [round($major, 1), round($minor, 1)] : [round($major, 1)]];
                        $pa = is_numeric($row->pa ?? null) ? (float) $row->pa : null;
                        if (count($extents['shape']) === 2 && $pa !== null && $pa > 0 && $pa < 360) {
                            $extents['position_angle'] = $pa;
                        }
                        $object['extents'] = $extents;
                    }
                } elseif ($table === 'cometobjects') {
                    $object['obj_type'] = 'CM';
                } elseif (in_array($table, ['planets', 'moons'], true)) {
                    $object['obj_type'] = 'Pla';
                }

                foreach ($keysOf($row) as $key) {
                    if (isset($notes[$key])) {
                        $object['notes'] = $notes[$key];
                        break;
                    }
                }

                $objects[] = $object;
            }

            $document = [
                'version' => 1,
                'name' => trim(html_entity_decode((string) $list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'epoch' => 'J2000',
                'objects' => $objects,
            ];

            $content = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $this->buildExportFilename($list, 'pifinder'), ['Content-Type' => 'application/json']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::pifinder failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate PiFinder export'));
        }
    }

    public function stxt(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $names = $rows->pluck('display_name')->filter()->values();
            $content = implode("\n", $names->all()) . "\n";

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $this->buildExportFilename($list, 'txt'), ['Content-Type' => 'text/plain']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::stxt failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate SkyTools TXT export'));
        }
    }

    public function apd(Request $request, ObservingList $list)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $tmp = tempnam(sys_get_temp_dir(), 'dsl_observing_list_apd_');
            if ($tmp === false) {
                throw new \RuntimeException('Failed to create temporary file for APD export');
            }

            $db = new \PDO('sqlite:' . $tmp);
            $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $db->exec("CREATE TABLE Objects (Number integer PRIMARY KEY, ID varchar, Name varchar, Type varchar, RA double, Dec double, Magnitude double, Magnitude2 double, Separation double, PosAngle integer, Size varchar, Catalogue varchar, Notes varchar, Comp varchar, CatNotes varchar, CatIdx integer, SortOrder integer, Period double, Force integer, UserDefined varchar, ObsID varchar, Association integer, AssociationSeqNumber integer, AssociatedData varchar, Origin varchar, Spect varchar, Orbits VarChar);");
            $db->exec("CREATE TABLE Prefs (ID Integer Primary Key Autoincrement, Name text, Value text);");
            $db->exec("CREATE TABLE ID (UID Text);");

            $insert = $db->prepare('INSERT INTO Objects (Number, ID, Name, Type, RA, Dec, Magnitude, Size, Catalogue, Notes) VALUES (:num, :id, :name, :type, :ra, :dec, :mag, :size, :cat, :notes)');

            $index = 1;
            foreach ($rows as $row) {
                $name = $row->display_name ?? $row->name ?? '';
                $insert->execute([
                    ':num' => $index,
                    ':id' => $row->search_index_id ?? $row->display_name ?? $name,
                    ':name' => $name,
                    ':type' => $row->type_name ?? $row->source_type ?? '',
                    ':ra' => is_numeric($row->obj_ra ?? $row->ra) ? floatval($row->obj_ra ?? $row->ra) : null,
                    ':dec' => is_numeric($row->obj_decl ?? $row->decl) ? floatval($row->obj_decl ?? $row->decl) : null,
                    ':mag' => (is_numeric($row->mag) && floatval($row->mag) != 99.9) ? floatval($row->mag) : null,
                    ':size' => $this->formatSizeForApd((object) ['diam1' => $row->diam1 ?? null, 'diam2' => $row->diam2 ?? null, 'pa' => $row->pa ?? null]),
                    ':cat' => '',
                    ':notes' => '',
                ]);

                $index++;
            }

            $db = null;

            return response()->streamDownload(function () use ($tmp) {
                readfile($tmp);
            }, $this->buildExportFilename($list, 'apd'), ['Content-Type' => 'application/x-sqlite3']);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::apd failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate AstroPlanner APD export'));
        }
    }

    /**
     * The list as an OAL document (#114): the objects as <target> elements,
     * the other sections empty, as Eye&Telescope writes an observing plan.
     * The list import reads it back.
     */
    public function oal(Request $request, ObservingList $list, OalSchemaValidator $validator)
    {
        $this->authorize('view', $list);

        try {
            [, $rows] = $this->resolveRows($list);

            $names = $rows->filter(fn ($row) => ($row->source_table ?? '') === 'objects')
                ->map(fn ($row) => $row->obj_name ?? $row->name)->filter()->unique()->values()->all();
            $constellations = [];
            foreach (array_chunk($names, 500) as $chunk) {
                $constellations += DB::table('objects')->whereIn('name', $chunk)->pluck('con', 'name')->all();
            }

            [$document, $root] = OalWriter::document();
            foreach (['observers', 'sites', 'sessions'] as $section) {
                $root->appendChild($document->createElement($section));
            }

            $targetsNode = $document->createElement('targets');
            $written = [];
            foreach ($rows as $row) {
                $table = strtolower(trim((string) ($row->source_table ?? '')));
                $catalog = trim((string) ($table === 'objects' ? ($row->obj_name ?? $row->name) : ($row->name ?? $row->display_name)));
                $id = 'target-' . substr(sha1($table . '|' . $catalog), 0, 12);
                if ($catalog === '' || isset($written[$id])) {
                    continue;
                }
                $written[$id] = true;

                $metadata = [];
                if ($table === 'objects') {
                    $con = trim((string) ($constellations[$catalog] ?? ''));
                    $metadata = [
                        'ra' => is_numeric($row->obj_ra ?? null) ? (float) $row->obj_ra : null,
                        'decl' => is_numeric($row->obj_decl ?? null) ? (float) $row->obj_decl : null,
                        'mag' => is_numeric($row->mag) && (float) $row->mag !== 99.9 ? (float) $row->mag : null,
                        'diam1' => is_numeric($row->diam1) && (float) $row->diam1 > 0 ? (float) $row->diam1 : null,
                        'diam2' => is_numeric($row->diam2) && (float) $row->diam2 > 0 ? (float) $row->diam2 : null,
                        'pa' => is_numeric($row->pa) && (int) round((float) $row->pa) !== 999 ? (int) round((float) $row->pa) : null,
                        'con' => $con !== '' ? Str::upper($con) : null,
                        'type_code' => trim((string) ($row->obj_type ?? '')),
                    ];
                }

                $targetsNode->appendChild(OalWriter::target($document, $id, [
                    'catalog' => $catalog,
                    'target_table' => $table,
                    'target_type' => strtolower(trim((string) ($row->source_type ?? ''))),
                    'target_key' => trim((string) ($row->source_pk ?? '')),
                    'metadata' => $metadata,
                ]));
            }
            $root->appendChild($targetsNode);

            foreach (['scopes', 'eyepieces', 'lenses', 'filters', 'imagers'] as $section) {
                $root->appendChild($document->createElement($section));
            }

            $content = $document->saveXML();
            $validator->assertValid($content);

            return response($content, 200, [
                'Content-Type' => 'application/xml; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $this->buildExportFilename($list, 'xml') . '"',
            ]);
        } catch (\Throwable $ex) {
            Log::error('ObservingListExportController::oal failed', ['list_id' => $list->id ?? null, 'error' => (string) $ex]);

            return redirect()->back()->with('error', __('Failed to generate OAL export'));
        }
    }

    private function resolveRows(ObservingList $list): array
    {
        $component = new AdvancedObjectSearchTable();

        if (method_exists($component, 'boot')) {
            try {
                $component->boot();
            } catch (\Throwable $_) {
            }
        }

        if (method_exists($component, 'mount')) {
            try {
                $component->mount([
                    'observing_lists' => [(string) $list->id],
                    'observing_lists_mode' => 'in',
                ]);
            } catch (\Throwable $_) {
            }
        }

        $query = $component->datasource();
        $rows = $query ? $query->get() : collect();

        return [$component, $rows];
    }

    private function streamPdf(string $html, string $filename, string $orientation, string $fallbackMessage)
    {
        if (class_exists('\\Barryvdh\\DomPDF\\Facade\\Pdf')) {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', $orientation);

            return response()->streamDownload(function () use ($pdf) {
                echo $pdf->output();
            }, $filename, ['Content-Type' => 'application/pdf']);
        }

        if (class_exists('Dompdf\\Dompdf')) {
            $dompdf = new \Dompdf\Dompdf();
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4', $orientation);
            $dompdf->render();
            $output = $dompdf->output();

            return response()->streamDownload(function () use ($output) {
                echo $output;
            }, $filename, ['Content-Type' => 'application/pdf']);
        }

        return redirect()->back()->with('error', $fallbackMessage);
    }

    private function formatDiameter($diam1, $diam2, $pa = null): string
    {
        $hasDiam1 = is_numeric($diam1) && floatval($diam1) > 0;
        $hasDiam2 = is_numeric($diam2) && floatval($diam2) > 0;

        if (!$hasDiam1 && !$hasDiam2) {
            return '';
        }

        $diam1Value = $hasDiam1 ? floatval($diam1) : 0.0;
        $diam2Value = $hasDiam2 ? floatval($diam2) : 0.0;
        $formatter = static function ($value) {
            return floor($value) == $value ? sprintf('%d', $value) : sprintf('%.1f', $value);
        };

        if ($hasDiam1 && $hasDiam2) {
            if (max($diam1Value, $diam2Value) > 60.0) {
                $diam1Minutes = $diam1Value / 60.0;
                $diam2Minutes = $diam2Value / 60.0;
                $diam1Formatted = $formatter($diam1Minutes);
                $diam2Formatted = $formatter($diam2Minutes);

                if (in_array($diam1Formatted, ['0', '0.0'], true) || in_array($diam2Formatted, ['0', '0.0'], true)) {
                    $size = $formatter($diam1Value) . "''x" . $formatter($diam2Value) . "''";
                } else {
                    $size = $diam1Formatted . "'x" . $diam2Formatted . "'";
                }
            } else {
                $size = $formatter($diam1Value) . "''x" . $formatter($diam2Value) . "''";
            }
        } else {
            $single = $hasDiam1 ? $diam1Value : $diam2Value;
            $size = $single > 60.0 ? $formatter($single / 60.0) . "'" : $formatter($single) . "''";
        }

        if (is_numeric($pa) && intval(round(floatval($pa))) !== 999) {
            $size .= '/' . sprintf('%d', round(floatval($pa))) . '°';
        }

        return $size;
    }

    private function formatRAColon($ra): string
    {
        if ($ra === null || $ra === '') {
            return '';
        }

        if (!is_numeric($ra)) {
            return (string) $ra;
        }

        $value = floatval($ra);
        $hours = $value > 24.0 ? $value / 15.0 : $value;
        $hours = fmod($hours, 24.0);

        if ($hours < 0) {
            $hours += 24.0;
        }

        $hourPart = floor($hours);
        $minuteFloat = ($hours - $hourPart) * 60.0;
        $minutePart = floor($minuteFloat);
        $secondPart = round(($minuteFloat - $minutePart) * 60.0);

        if ($secondPart >= 60) {
            $secondPart -= 60;
            $minutePart += 1;
        }
        if ($minutePart >= 60) {
            $minutePart -= 60;
            $hourPart += 1;
        }

        return sprintf('%02d:%02d:%02d', $hourPart % 24, $minutePart, $secondPart);
    }

    private function formatDecColon($dec): string
    {
        if ($dec === null || $dec === '') {
            return '';
        }

        if (!is_numeric($dec)) {
            return (string) $dec;
        }

        $value = floatval($dec);
        $sign = $value < 0 ? '-' : '+';
        $absolute = abs($value);
        $degreePart = floor($absolute);
        $minuteFloat = ($absolute - $degreePart) * 60.0;
        $minutePart = floor($minuteFloat);
        $secondPart = round(($minuteFloat - $minutePart) * 60.0);

        if ($secondPart >= 60) {
            $secondPart -= 60;
            $minutePart += 1;
        }
        if ($minutePart >= 60) {
            $minutePart -= 60;
            $degreePart += 1;
        }

        return sprintf('%s%02d:%02d:%02d', $sign, $degreePart, $minutePart, $secondPart);
    }

    /** RA in hours as Stellarium writes it (StelUtils::radToHmsStr): 0h42m44.3s. */
    private function formatRaStellarium(float $hours): string
    {
        $tenths = (int) round(fmod(fmod($hours, 24.0) + 24.0, 24.0) * 36000.0) % 864000;

        return sprintf('%dh%02dm%04.1fs', intdiv($tenths, 36000), intdiv($tenths % 36000, 600), ($tenths % 600) / 10);
    }

    /** Declination in degrees as Stellarium writes it (StelUtils::radToDmsStr): +41°16'09". */
    private function formatDecStellarium(float $degrees): string
    {
        $seconds = (int) round(abs($degrees) * 3600.0);

        return sprintf("%s%d°%02d'%02d\"", $degrees < 0 ? '-' : '+', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /** The IAU abbreviation of objects.con (AND, UMA) as Stellarium writes it (And, UMa). */
    private function constellationAbbreviation(string $con): string
    {
        $con = trim($con);
        $mixed = ['CMA' => 'CMa', 'CMI' => 'CMi', 'CVN' => 'CVn', 'CRA' => 'CrA', 'CRB' => 'CrB', 'LMI' => 'LMi', 'PSA' => 'PsA', 'TRA' => 'TrA', 'UMA' => 'UMa', 'UMI' => 'UMi'];

        return $mixed[strtoupper($con)] ?? ucfirst(strtolower($con));
    }

    private function computeBestMagForExport($row, $component = null): string
    {
        try {
            if (isset($row->optimum_detection_magnification) && is_numeric($row->optimum_detection_magnification)) {
                return (int) $row->optimum_detection_magnification . 'x';
            }
            if (isset($row->computed_best_mag) && is_numeric($row->computed_best_mag)) {
                return (int) $row->computed_best_mag . 'x';
            }

            return '-';
        } catch (\Throwable $_) {
            return '-';
        }
    }

    private function formatSizeForApd($row): string
    {
        return $this->formatDiameter($row->diam1 ?? null, $row->diam2 ?? null, $row->pa ?? null);
    }

    private function buildExportFilename(ObservingList $list, string $extension, bool $namesOnly = false): string
    {
        $baseName = trim(Str::ascii((string) $list->name));
        $baseName = preg_replace('/[^A-Za-z0-9]+/', '_', $baseName ?? '') ?? '';
        $baseName = trim($baseName, '_');

        if ($baseName === '') {
            $baseName = 'observing_list_' . $list->id;
        }

        if ($namesOnly) {
            $baseName .= '_names';
        }

        return $baseName . '.' . ltrim($extension, '.');
    }
}
<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\DeepskyObject;
use App\Models\ObjectName;
use App\Models\Team;
use App\Models\User;
use App\Services\Import\ObjectCsvImport;
use App\Services\ObjectNameCatalogs;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Adds deep-sky objects to the database everybody uses, so only for
 * administrators and database experts (ability import_objects, in the role
 * they work in now) with a token that may write. Members of those teams see
 * the tool in every role, as a client keeps the list of tools it loaded, and
 * are told to change their role when they call it as an observer.
 * The checks and the adding are those of the CSV import of
 * /admin/objects/import (ObjectCsvImport).
 */
#[Description('Add deep-sky objects DeepskyLog does not have yet to its database, for all observers. Without apply it only checks and writes nothing: it reports which objects are new, which DeepskyLog already has (perhaps under another name), which are possible duplicates of an object at the same position, and what lies nearby. Always check first, show the observer the result with the source of the data, and call it with apply only after they agree. Positions, types and sizes must come from the observer\'s document or a catalogue such as SIMBAD or VizieR, never from memory; leave out what you don\'t know. An object nearby of another type may well be the same object: ask. It never changes the data of existing objects. Not for comets, planets, asteroids or the Moon.')]
#[IsDestructive(false)]
class AddObjects extends Tool
{
    public const MAX_OBJECTS = 100;

    /** What to do with a possible duplicate: ObjectCsvImport::apply()'s choices. */
    private const DUPLICATE_CHOICES = ['skip' => 'skip', 'add_as_name' => 'alias', 'add_as_new' => 'create'];

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request) && self::isExpert($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request) || ! self::isExpert($request)) {
            return Response::error('Only administrators and database experts, with a token that has the "write" permission, can add objects.');
        }
        if (! $request->user()->can('import_objects', User::class)) {
            return Response::error('The observer works in the role of observer now. To add objects they have to switch to their administrator or database expert role on DeepskyLog (user menu), and back to observer to make observing lists. Ask them to, then try again.');
        }
        $validated = $request->validate([
            'objects'                       => ['required', 'array', 'min:1', 'max:' . self::MAX_OBJECTS],
            'objects.*.name'                => ['required', 'string', 'max:128'],
            'objects.*.type'                => ['required', 'string', 'max:10', 'not_in:NONEX'],
            'objects.*.ra'                  => ['required', 'string', 'max:30'],
            'objects.*.dec'                 => ['required', 'string', 'max:30'],
            'objects.*.magnitude'           => ['nullable', 'numeric'],
            'objects.*.surface_brightness'  => ['nullable', 'numeric'],
            'objects.*.major_axis_arcmin'   => ['nullable', 'numeric'],
            'objects.*.minor_axis_arcmin'   => ['nullable', 'numeric'],
            'objects.*.position_angle'      => ['nullable', 'numeric'],
            'objects.*.separation_arcsec'   => ['nullable', 'numeric', 'min:0'],
            'objects.*.companion_magnitude' => ['nullable', 'numeric'],
            'objects.*.alternative_names'   => ['nullable', 'array', 'max:20'],
            'objects.*.alternative_names.*' => ['required', 'string', 'max:128'],
            'objects.*.if_duplicate'        => ['nullable', 'string', 'in:' . implode(',', array_keys(self::DUPLICATE_CHOICES))],
            'objects.*.new_catalog'         => ['nullable', 'boolean'],
            'source'                        => ['required', 'string', 'max:200'],
            'apply'                         => ['nullable', 'boolean'],
        ]);
        $given = array_values($validated['objects']);
        foreach ($given as $object) {
            // the import reads a number up to 24 as hours and a larger one as degrees: 10.68 would be ambiguous
            if (is_numeric(trim($object['ra']))) {
                return Response::error("Give the right ascension of {$object['name']} in hours, minutes and seconds (\"05h34m31.9s\"), not as a decimal number.");
            }
        }

        $import   = new ObjectCsvImport();
        $catalogs = new ObjectNameCatalogs();
        $rows     = $import->check(array_map($this->row(...), $given, array_keys($given)));
        $rows     = array_map($this->refuseTakenSlug(...), $rows);
        $apply    = (bool) ($validated['apply'] ?? false);

        // the names that would start a catalog by mistake ("Eridanus Loop"): stored without one, unless asked for
        $noCatalog = [];
        foreach ($rows as $i => $row) {
            foreach ([$row['name'], ...$row['values']['alternative_names']] as $name) {
                if (empty($given[$i]['new_catalog']) && $catalogs->newCatalogOf($name) !== null) {
                    $noCatalog[] = $name;
                }
            }
        }

        $counts = ['created' => 0, 'names' => 0];
        if ($apply) {
            $note   = 'Added with an AI assistant by ' . $request->user()->name . '. Source: ' . $validated['source'];
            $counts = DB::transaction(function () use ($rows, $given, $import, $validated, $note, $noCatalog, $counts) {
                foreach (self::DUPLICATE_CHOICES as $choice => $duplicates) {
                    $chosen = array_filter($rows, fn (array $row, int $i) => ($given[$i]['if_duplicate'] ?? 'skip') === $choice, ARRAY_FILTER_USE_BOTH);
                    $done   = $import->apply(array_values($chosen), [
                        'create'      => true,
                        'duplicates'  => $duplicates,
                        'names'       => true,
                        'update'      => false,
                        'datasource'  => $validated['source'],
                        'review_note' => $note,
                    ]);
                    $counts['created'] += $done['created'];
                    $counts['names']   += $done['names'];
                }
                if ($noCatalog !== []) {
                    $written = array_filter($rows, fn (array $row) => $row['status'] !== 'invalid');
                    $objects = array_merge(array_column($written, 'name'), array_filter(array_column($written, 'object')), array_filter(array_column($written, 'suggestion')));
                    DB::table('objectnames')->whereIn('altname', $noCatalog)->whereIn('objectname', $objects)
                        ->update(['catalog' => '', 'catindex' => DB::raw('altname')]);
                }

                return $counts;
            });
        }

        return Response::structured(array_filter([
            'applied'             => $apply,
            'objects_added'       => $apply ? $counts['created'] : null,
            'names_added'         => $apply ? $counts['names'] : null,
            'results'             => array_map(fn (array $row, array $object) => $this->result($row, $object, $apply), $rows, $given),
            'without_a_catalogue' => $noCatalog ?: null,
            'note'                => match (true) {
                $apply            => 'The new objects are on ' . route('admin.object-reviews') . ' until someone checks them. Their names can now be used in observing lists, which the observer makes in the role of observer: ask them to switch back first.',
                $noCatalog !== [] => 'Nothing was added yet. The names under without_a_catalogue start with a word that is no catalogue in DeepskyLog and are stored as plain names; pass new_catalog for a designation of a catalogue DeepskyLog does not have yet.',
                default           => 'Nothing was added yet.',
            },
        ], fn ($value) => $value !== null));
    }

    /**
     * An object as a row of the CSV import (sizes in arcminutes). A double
     * star keeps its separation in diam1 and the companion's magnitude in
     * subr.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, string|int>
     */
    private function row(array $object, int $index): array
    {
        $double = mb_strtoupper($object['type']) === 'DS';

        return [
            'line'              => $index + 1,
            'name'              => $object['name'],
            'type'              => $object['type'],
            'ra'                => trim($object['ra']),
            'decl'              => trim($object['dec']),
            'mag'               => (string) ($object['magnitude'] ?? ''),
            'subr'              => (string) ($object[$double ? 'companion_magnitude' : 'surface_brightness'] ?? ''),
            'diam1'             => $double ? (isset($object['separation_arcsec']) ? (string) ($object['separation_arcsec'] / 60) : '') : (string) ($object['major_axis_arcmin'] ?? ''),
            'diam2'             => $double ? '' : (string) ($object['minor_axis_arcmin'] ?? ''),
            'pa'                => (string) ($object['position_angle'] ?? ''),
            'alternative_names' => implode(';', $object['alternative_names'] ?? []),
        ];
    }

    /**
     * A new name whose address another object has is another spelling of that
     * object the name lookup did not recognise ("Sh-2 245").
     */
    private function refuseTakenSlug(array $row): array
    {
        if (! in_array($row['status'], ['new', 'duplicate'], true)) {
            return $row;
        }
        $slug  = ObjectName::slugFor($row['name']);
        $taken = DB::table('objectnames')->where('slug', $slug)->value('objectname') ?? DB::table('objects')->where('slug', $slug)->value('name');
        if ($slug === '' || $taken !== null) {
            $row['status']   = 'invalid';
            $row['errors'][] = $slug === '' ? 'The name needs letters or digits.' : "DeepskyLog already has {$taken}, whose name is spelled almost the same.";
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function result(array $row, array $object, bool $applied): array
    {
        $status   = ['recognised' => 'already_in_deepskylog', 'duplicate' => 'possible_duplicate'][$row['status']] ?? $row['status'];
        $position = $row['values']['ra']                                  !== null && $row['values']['decl'] !== null;
        $added    = $applied                                                       && $row['status'] !== 'invalid' ? DeepskyObject::where('name', $row['name'])->first(['name', 'slug', 'con']) : null;

        return array_filter([
            'name'   => $row['name'],
            'status' => $status,
            // as read, to compare with the source
            'position'              => $position ? DeepskyObject::formatRa($row['values']['ra']) . ' ' . DeepskyObject::formatDec($row['values']['decl']) : null,
            'deepskylog_object'     => $row['object'],
            'names_it_lacks'        => ! $applied && $row['names'] !== [] ? $row['names'] : null,
            'possible_duplicate_of' => $row['suggestion'],
            'if_duplicate'          => $row['status'] === 'duplicate' ? ($object['if_duplicate'] ?? 'skip') : null,
            'nearby'                => array_map(fn (array $near) => ['name' => $near['name'], 'type' => $near['type_label'], 'distance_arcmin' => $near['separation']], $row['nearby']) ?: null,
            'errors'                => $row['errors'] ?: null,
            'warnings'              => $row['warnings'] ?: null,
            'constellation'         => $added?->con,
            'url'                   => McpData::objectUrl($added?->slug),
        ], fn ($value) => $value !== null);
    }

    private static function isExpert(Request $request): bool
    {
        return (bool) $request->user()?->teams->whereIn('id', [Team::ADMINISTRATORS, Team::DATABASE_EXPERTS])->isNotEmpty();
    }

    public function schema(JsonSchema $schema): array
    {
        $types = collect((new ObjectCsvImport())->types())->except('NONEX')->map(fn (string $name, string $code) => "{$code} ({$name})")->implode(', ');

        return [
            'objects' => $schema->array()->max(self::MAX_OBJECTS)->items($schema->object([
                'name'                => $schema->string()->description('The name, a catalogue designation with a space if it has one ("Sh 2-245", "LBN 999").')->required(),
                'type'                => $schema->string()->description('The code of its type: ' . $types . '.')->required(),
                'ra'                  => $schema->string()->description('Right ascension J2000 in hours, minutes and seconds: "05h34m31.9s".')->required(),
                'dec'                 => $schema->string()->description('Declination J2000: "+22d00m52s" or decimal degrees.')->required(),
                'magnitude'           => $schema->number()->description('Visual magnitude; of a double star the primary\'s.'),
                'surface_brightness'  => $schema->number()->description('In mag/arcmin².'),
                'major_axis_arcmin'   => $schema->number(),
                'minor_axis_arcmin'   => $schema->number(),
                'position_angle'      => $schema->number()->description('Degrees.'),
                'separation_arcsec'   => $schema->number()->description('Only for a double star (DS).'),
                'companion_magnitude' => $schema->number()->description('Only for a double star (DS).'),
                'alternative_names'   => $schema->array()->items($schema->string())->description('Its other names. Give those you know: they show whether DeepskyLog has the object under another name.'),
                'if_duplicate'        => $schema->string()->enum(array_keys(self::DUPLICATE_CHOICES))->description('For a possible duplicate, as the observer chose: skip (default), add_as_name (the same object: add the names to it) or add_as_new (another object).'),
                'new_catalog'         => $schema->boolean()->description('The name is a designation of a catalogue DeepskyLog does not have yet (default false).'),
            ]))->required(),
            'source' => $schema->string()->description('Where the data comes from: the document or catalogue.')->required(),
            'apply'  => $schema->boolean()->description('Add the objects. Only after the observer agreed with the result of the check (default false: check only).'),
        ];
    }
}

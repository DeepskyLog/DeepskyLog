<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\CompleteCatalog;
use App\Models\DeepskyObject;
use App\Models\ObjectName;
use App\Models\User;
use App\Services\ObjectNameCatalogs;
use App\Services\ObjectSearchIndex;
use App\Services\ObservingListItemNameResolver;
use App\Services\StruveSigmaNames;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Spatie\ResponseCache\Facades\ResponseCache;

/**
 * Adds alternative names and part-of links (objectpartof) to deep-sky
 * objects DeepskyLog has, for everybody: the same role and token rules as
 * AddObjects. It only adds; removing a name or link and changing the other
 * data stays on the edit page of the object.
 * Without apply the changes are made in a transaction that is rolled back,
 * so the names and links of one call are checked against each other too.
 */
#[Description('Add alternative names to deep-sky objects DeepskyLog already has, and record that an object is part of another one (a galaxy of a group, a nebula in a larger complex, a cluster in a nebula) or contains others, for all observers. Without apply it only checks and writes nothing: it reports per name and link whether it can be added, which object has a name already, and how far apart linked objects are. Always check first, show the observer the result with the source, and call it with apply only after they agree. Names and links must come from the observer\'s document or a catalogue such as SIMBAD, never from memory. An alternative name is another name of the very same object: an object that lies in, or in front of, another one is a part, not a name. It never removes anything and never changes a position, type, size or magnitude: for that, and to take a name away from the wrong object, give the observer the edit_url. Use add-objects for objects DeepskyLog does not have.')]
#[IsDestructive(false)]
class AddNamesAndParts extends Tool
{
    public const MAX_OBJECTS = 100;

    /** Linked objects further apart than this get a warning. */
    private const FAR_APART_DEG = 5.0;

    /** @var array<string, DeepskyObject|null> The objects looked up, by the name given */
    private array $objects = [];

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request) && McpData::isExpert($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request) || ! McpData::isExpert($request)) {
            return Response::error('Only administrators and database experts, with a token that has the "write" permission, can add names and parts to objects.');
        }
        if (! $request->user()->can('import_objects', User::class)) {
            return Response::error('The observer works in the role of observer now. To change objects they have to switch to their administrator or database expert role on DeepskyLog (user menu). Ask them to, then try again.');
        }
        $validated = $request->validate([
            'objects'               => ['required', 'array', 'min:1', 'max:' . self::MAX_OBJECTS],
            'objects.*.name'        => ['required', 'string', 'max:128'],
            'objects.*.add_names'   => ['nullable', 'array', 'max:30'],
            'objects.*.add_names.*' => ['required', 'string', 'max:128'],
            'objects.*.part_of'     => ['nullable', 'array', 'max:20'],
            'objects.*.part_of.*'   => ['required', 'string', 'max:128'],
            'objects.*.contains'    => ['nullable', 'array', 'max:200'],
            'objects.*.contains.*'  => ['required', 'string', 'max:128'],
            'objects.*.new_catalog' => ['nullable', 'boolean'],
            'source'                => ['required', 'string', 'max:200'],
            'apply'                 => ['nullable', 'boolean'],
        ]);
        $apply    = (bool) ($validated['apply'] ?? false);
        $catalogs = new ObjectNameCatalogs();
        // the catalogues there are before this call adds names
        $catalogs->known();
        $this->objects = [];

        DB::beginTransaction();
        try {
            $results = array_map(fn (array $given) => $this->add($given, $catalogs), array_values($validated['objects']));
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $names = $this->added($results, 'names');
        $links = $this->added($results, 'part_of') + $this->added($results, 'contains');
        if ($apply && $names + $links > 0) {
            foreach ($results as $result) {
                if ($this->added([$result], 'names') > 0) {
                    // an STF, STT, ... name gets its Σ name, as on the edit page
                    StruveSigmaNames::addFor([$result['name']]);
                    ObjectSearchIndex::syncObject($result['name']);
                }
            }
            ResponseCache::clear();
            Log::info('Names and parts added to objects with an AI assistant', ['user' => $request->user()->username, 'source' => $validated['source'], 'results' => $results]);
        }

        if (! $apply) {
            array_walk_recursive($results, function (mixed &$value, int|string $key) {
                $value = $key === 'status' && $value === 'added' ? 'can_be_added' : $value;
            });
        }

        return Response::structured([
            'applied'                                          => $apply,
            $apply ? 'names_added' : 'names_that_can_be_added' => $names,
            $apply ? 'links_added' : 'links_that_can_be_added' => $links,
            'results'                                          => $results,
        ] + ($apply ? [] : ['note' => 'Nothing was added yet.']));
    }

    /**
     * Adds what can be added to one object and tells what became of each
     * name and link.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function add(array $given, ObjectNameCatalogs $catalogs): array
    {
        $object = $this->object($given['name']);
        if ($object === null) {
            return ['name' => $given['name'], 'error' => 'Not a deep-sky object in DeepskyLog. Try search-objects, or add-objects to add it.'];
        }

        return array_filter([
            'name'     => $object->name,
            'url'      => McpData::objectUrl($object->slug),
            'edit_url' => $object->slug ? route('object.edit', ['slug' => $object->slug]) : null,
            'names'    => array_map(fn (string $name) => $this->addName($object, $name, $catalogs, (bool) ($given['new_catalog'] ?? false)), array_values($given['add_names'] ?? [])),
            'part_of'  => array_map(fn (string $name) => $this->link($object, $name, true), array_values($given['part_of'] ?? [])),
            'contains' => array_map(fn (string $name) => $this->link($object, $name, false), array_values($given['contains'] ?? [])),
        ], fn ($value) => $value !== null && $value !== []);
    }

    /**
     * @return array<string, mixed>
     */
    private function addName(DeepskyObject $object, string $given, ObjectNameCatalogs $catalogs, bool $newCatalog): array
    {
        $name    = $this->resolver()->clean($given);
        $slug    = ObjectName::slugFor($name);
        $refused = fn (string $reason) => ['name' => $name, 'status' => 'refused', 'reason' => $reason];
        // the edit page separates the names with commas
        if ($slug === '' || str_contains($name, ',')) {
            return $refused($slug === '' ? 'The name needs letters or digits.' : 'A name can\'t hold a comma.');
        }

        $row = DB::table('objectnames')->where('slug', $slug)->first(['objectname'])
            ?? DB::table('objectnames')->where('altname', $name)->first(['objectname']);
        if ($row !== null && ! DB::table('objects')->where('name', $row->objectname)->exists()) {
            // left behind by an object that has gone: the edit page replaces it too
            DB::table('objectnames')->where('objectname', $row->objectname)->where(fn ($query) => $query->where('slug', $slug)->orWhere('altname', $name))->delete();
            $row = null;
        }
        $owner = $row->objectname
            ?? DB::table('objects')->where('name', $name)->orWhere('slug', $slug)->value('name')
            // another spelling ("N 2024", "Sh2-277"), or a comet, planet or lunar feature
            ?? $this->resolver()->resolve($name);
        if ($owner !== null) {
            return $owner === $object->name
                ? ['name' => $name, 'status' => 'already_there']
                : $refused("{$owner} already has this name. If it is wrong there, it has to be removed on the edit page of {$owner} first; if both are the same object, they have to be merged by an administrator.");
        }

        $startsCatalog        = $catalogs->newCatalogOf($name);
        [$catalog, $catindex] = $catalogs->split($name, $startsCatalog !== null && ! $newCatalog ? ObjectNameCatalogs::NO_CATALOG : null);
        DB::table('objectnames')->insert([
            'objectname' => $object->name, 'catalog' => $catalog, 'catindex' => $catindex, 'altname' => $name, 'slug' => $slug, 'timestamp' => now(),
        ]);
        $complete = CompleteCatalog::catalogOf($name);

        return array_filter([
            'name'      => $name,
            'status'    => 'added',
            'catalogue' => $catalog ?: null,
            'warning'   => match (true) {
                $complete      !== null                  => "All objects of the catalogue {$complete} are already in DeepskyLog: check this name.",
                $startsCatalog !== null && ! $newCatalog => 'Starts with a word that is no catalogue in DeepskyLog, so stored as a plain name; pass new_catalog for a designation of a catalogue DeepskyLog does not have yet.',
                default                                  => null,
            },
        ]);
    }

    /**
     * Links $object to the object called $given: as a part of it, or as the
     * one that contains it.
     *
     * @return array<string, mixed>
     */
    private function link(DeepskyObject $object, string $given, bool $isPart): array
    {
        $other = $this->object($given);
        if ($other === null) {
            return ['name' => $given, 'status' => 'refused', 'reason' => 'Not a deep-sky object in DeepskyLog.'];
        }
        [$part, $whole] = $isPart ? [$object->name, $other->name] : [$other->name, $object->name];
        if ($part === $whole) {
            return ['name' => $other->name, 'status' => 'refused', 'reason' => 'This is the object itself.'];
        }
        if (DB::table('objectpartof')->where('objectname', $part)->where('partofname', $whole)->exists()) {
            return ['name' => $other->name, 'status' => 'already_there'];
        }
        if ($this->isPartOf($whole, $part)) {
            return ['name' => $other->name, 'status' => 'refused', 'reason' => "{$whole} is already part of {$part}, so {$part} can't be part of {$whole}."];
        }
        DB::table('objectpartof')->insert(['objectname' => $part, 'partofname' => $whole, 'timestamp' => now()]);
        $distance = $this->distance($object, $other);

        return array_filter([
            'name'            => $other->name,
            'status'          => 'added',
            'distance_arcmin' => $distance !== null ? round($distance * 60, 1) : null,
            'warning'         => $distance !== null && $distance > self::FAR_APART_DEG ? 'The objects are far apart on the sky: check that these are the right ones.' : null,
        ], fn ($value) => $value !== null);
    }

    /** Whether an object is part of another one, directly or through the objects it is part of. */
    private function isPartOf(string $part, string $whole): bool
    {
        $seen = [];
        $next = [$part];
        while ($next !== []) {
            $seen = array_merge($seen, $next);
            $next = DB::table('objectpartof')->whereIn('objectname', $next)->whereNotIn('partofname', $seen)->distinct()->pluck('partofname')->all();
            if (in_array($whole, $next, true)) {
                return true;
            }
        }

        return false;
    }

    /** The distance between two objects in degrees. */
    private function distance(DeepskyObject $a, DeepskyObject $b): ?float
    {
        if (! is_numeric($a->ra) || ! is_numeric($a->decl) || ! is_numeric($b->ra) || ! is_numeric($b->decl)) {
            return null;
        }
        [$decA, $decB] = [deg2rad((float) $a->decl), deg2rad((float) $b->decl)];
        $half          = sin(($decB - $decA) / 2) ** 2 + cos($decA) * cos($decB) * sin(deg2rad(((float) $b->ra - (float) $a->ra) * 15.0) / 2) ** 2;

        return rad2deg(2 * asin(min(1.0, sqrt($half))));
    }

    private function object(string $name): ?DeepskyObject
    {
        if (! array_key_exists($name, $this->objects)) {
            $canonical            = $this->resolver()->resolve($name);
            $this->objects[$name] = $canonical !== null ? DeepskyObject::query()->find($canonical) : null;
        }

        return $this->objects[$name];
    }

    private function resolver(): ObservingListItemNameResolver
    {
        return app(ObservingListItemNameResolver::class);
    }

    /**
     * How many names or links of the results were added.
     *
     * @param  list<array<string, mixed>>  $results
     */
    private function added(array $results, string $key): int
    {
        return collect($results)->flatMap(fn (array $result) => $result[$key] ?? [])->where('status', 'added')->count();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'objects' => $schema->array()->max(self::MAX_OBJECTS)->items($schema->object([
                'name'        => $schema->string()->description('The object as DeepskyLog has it.')->required(),
                'add_names'   => $schema->array()->items($schema->string())->description('Other names of this same object, a catalogue designation with a space ("LBN 953").'),
                'part_of'     => $schema->array()->items($schema->string())->description('The objects in DeepskyLog this object is a part of.'),
                'contains'    => $schema->array()->items($schema->string())->description('The objects in DeepskyLog that are a part of this object.'),
                'new_catalog' => $schema->boolean()->description('The names to add may start a catalogue DeepskyLog does not have yet (default false).'),
            ]))->required(),
            'source' => $schema->string()->description('Where the names and links come from: the document or catalogue.')->required(),
            'apply'  => $schema->boolean()->description('Add them. Only after the observer agreed with the result of the check (default false: check only).'),
        ];
    }
}

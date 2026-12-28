<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Services\ObservingListItemNameResolver;
use App\Services\StruveSigmaNames;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Find objects in DeepskyLog by name: catalogue designations in any common spelling ("M31", "NGC891", "Hickson 92", "Sigma 2816"), common names ("Andromeda Galaxy", "Veil"), comets, planets, asteroids, lunar features and atmospheric phenomena (halos, rainbows, aurora). Returns the canonical names the other tools take. For several objects (a list from a document) pass them all at once as names, never one call per object; to make a list of them no search is needed, as create-observing-list resolves the names itself and reports those it does not know.')]
#[IsReadOnly]
class SearchObjects extends Tool
{
    public const MAX_RESULTS = 50;

    /** The most names looked up in one call. */
    public const MAX_NAMES = 200;

    /** The search_index.source_table of each kind. */
    private const KINDS = [
        'deepsky'       => 'objects',
        'comet'         => 'cometobjects',
        'planet'        => 'planets',
        'moon'          => 'moons',
        'lunar_feature' => 'lunar_features',
        'asteroid'      => 'asteroids',
        'atmospheric'   => 'atmospheric_phenomena',
    ];

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'query'   => ['required_without:names', 'string', 'min:1', 'max:100'],
            'names'   => ['nullable', 'array', 'min:1', 'max:' . self::MAX_NAMES, 'prohibits:query'],
            'names.*' => ['required', 'string', 'max:100'],
            'kind'    => ['nullable', 'string', 'in:' . implode(',', array_keys(self::KINDS))],
            'limit'   => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_RESULTS],
        ]);
        if (! empty($validated['names'])) {
            return $this->lookUp($validated['names']);
        }
        $query = trim($validated['query']);
        $query = StruveSigmaNames::designation($query) ?? $query;
        $limit = (int) ($validated['limit'] ?? 10);
        $table = isset($validated['kind']) ? self::KINDS[$validated['kind']] : null;

        $base = fn () => DB::table('search_index')
            ->when($table !== null, fn ($q) => $q->where('source_table', $table))
            ->select(['name', 'source_table', 'source_pk', 'source_type']);

        // the exact object first ("m31" is "M 31"), then names starting with the query, then names holding it
        $rows  = collect();
        $exact = app(ObservingListItemNameResolver::class)->resolve($query);
        if ($exact !== null) {
            $rows = $rows->concat($base()->where('name', $exact)->limit(5)->get());
        }
        $escaped = addcslashes($query, '%_\\');
        $rows    = $rows->concat($base()->where('name', 'like', $escaped . '%')->orderByRaw('LENGTH(name)')->orderBy('name')->limit($limit * 3)->get());
        if ($rows->unique(fn ($row) => $row->source_table . '|' . $row->source_pk)->count() < $limit && mb_strlen($query) >= 3) {
            $rows = $rows->concat($base()->where('name', 'like', '%' . $escaped . '%')->orderByRaw('LENGTH(name)')->limit($limit * 3)->get());
        }
        $rows = $rows->unique(fn ($row) => $row->source_table . '|' . $row->source_pk)->take($limit)->values();

        $objects = $this->objects('slug', $rows->where('source_table', 'objects')->pluck('source_pk')->all())->keyBy('slug');

        $results = $rows->map(function ($row) use ($objects) {
            $kind = array_search($row->source_table, self::KINDS, true) ?: $row->source_table;
            if ($row->source_table !== 'objects') {
                return ['name' => $row->name, 'kind' => $kind, 'type' => $row->source_type ?: null];
            }
            $object = $objects[$row->source_pk] ?? null;
            if ($object === null) {
                return null;
            }

            return $this->describe($object, $row->name) + ['url' => McpData::objectUrl($object->slug)];
        })->filter()->values();

        return Response::structured([
            'query'   => $query,
            'count'   => $results->count(),
            'results' => $results->all(),
        ]);
    }

    /**
     * The objects of a list of names, each by its exact name only, in the
     * order given, and the names DeepskyLog does not know.
     *
     * @param  list<string>  $names
     */
    private function lookUp(array $names): ResponseFactory
    {
        $resolver = app(ObservingListItemNameResolver::class);
        $resolved = $resolver->resolveMany($names);
        $found    = array_values(array_unique(array_filter($resolved)));
        $objects  = $this->objects('name', $found)->keyBy(fn ($object) => mb_strtolower($object->name));
        $others   = DB::table('search_index')->whereIn('name', $found)->where('source_table', '<>', 'objects')
            ->get(['name', 'source_table', 'source_type'])->keyBy(fn ($row) => mb_strtolower($row->name));

        $results = [];
        $unknown = [];
        foreach ($names as $name) {
            $canonical = $resolved[$resolver->clean($name)] ?? null;
            $key       = mb_strtolower((string) $canonical);
            if ($canonical !== null && isset($objects[$key])) {
                $results[] = $this->describe($objects[$key], $name);
            } elseif ($canonical !== null && isset($others[$key])) {
                $row       = $others[$key];
                $results[] = ['name' => $row->name, 'kind' => array_search($row->source_table, self::KINDS, true) ?: $row->source_table, 'type' => $row->source_type ?: null];
            } else {
                $unknown[] = $name;
            }
        }

        return Response::structured([
            'count'         => count($results),
            'results'       => $results,
            'unknown_names' => $unknown,
        ]);
    }

    /**
     * @param  'name'|'slug'  $column
     * @param  list<string>  $values
     */
    private function objects(string $column, array $values): Collection
    {
        return DB::table('objects as o')
            ->leftJoin('deepskytypes as t', 't.code', '=', 'o.type')
            ->leftJoin('constellations as c', 'c.id', '=', 'o.con')
            ->whereIn('o.' . $column, $values)
            ->get(['o.name', 'o.slug', 'o.type', 'o.mag', 'o.diam1', 'o.diam2', 't.name as type_name', 'c.name as constellation']);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(object $object, string $matched): array
    {
        return array_filter([
            'name'          => $object->name,
            'matched_name'  => Str::lower($matched) !== Str::lower($object->name) ? $matched : null,
            'kind'          => 'deepsky',
            'type'          => $object->type_name ?: $object->type,
            'constellation' => $object->constellation,
            'magnitude'     => is_numeric($object->mag) && $object->mag > 0 && $object->mag < 99 ? round((float) $object->mag, 1) : null,
            // a double star keeps its separation (arcseconds) in diam1
            'separation_arcsec' => $object->type === 'DS' && is_numeric($object->diam1) && $object->diam1 > 0 ? round((float) $object->diam1, 1) : null,
            'size_arcmin'       => $object->type !== 'DS' ? McpData::size($object->diam1, $object->diam2) : null,
        ], fn ($value) => $value !== null);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('The name or designation to look for.'),
            'names' => $schema->array()->items($schema->string())->max(self::MAX_NAMES)->description('Instead of query: up to ' . self::MAX_NAMES . ' names to look up at once, each by its exact name in any spelling. Names DeepskyLog does not know come back in unknown_names. kind and limit do not apply.'),
            'kind'  => $schema->string()->enum(array_keys(self::KINDS))->description('Only objects of this kind.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_RESULTS)->description('At most this many results (default 10).'),
        ];
    }
}

<?php

namespace App\Mcp\Tools;

use App\Console\Commands\RepairNebulaPositions;
use App\Mcp\Support\McpData;
use App\Models\DeepskyObject;
use App\Models\User;
use App\Services\DeepskyObjectCreator;
use App\Services\Import\ObjectCsvImport;
use App\Services\NearbyObjects;
use App\Services\ObjectSearchIndex;
use App\Services\ObservingListItemNameResolver;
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
 * Corrects the type, position, magnitude, size and position angle of
 * deep-sky objects DeepskyLog has, for everybody: the same role and token
 * rules as AddObjects. The values are read as by the CSV import
 * (ObjectCsvImport). The old values stay in the review note of the object
 * and in the log.
 */
#[Description('Correct wrong data of deep-sky objects DeepskyLog already has, for all observers: type, position, magnitude, surface brightness, size and position angle, of a double star the separation and the companion\'s magnitude. Only the fields given change; clear makes a value unknown. Without apply it only checks and writes nothing: it shows the old and the new value of each field, how far the object moves, what lies near the new position and how many observations it has. Always check first, show the observer the old and new values with the source, and call it with apply only after they agree. The values must come from a catalogue such as SIMBAD, VizieR or NED or from the observer\'s document, never from memory. A value that merely differs a little between catalogues is not wrong. When many objects of one catalogue are wrong in the same way, tell the observer instead: that needs a repair of the whole catalogue in DeepskyLog. It can\'t rename, merge or delete objects or remove names: for that, give the observer the edit_url.')]
#[IsDestructive]
class CorrectObject extends Tool
{
    public const MAX_OBJECTS = 50;

    /** The names of the fields in the answer and in clear, with their column and the value that means unknown. */
    private const FIELDS = [
        'magnitude'           => ['mag', 99.9],
        'surface_brightness'  => ['subr', 99.9],
        'companion_magnitude' => ['subr', 99.9],
        'major_axis_arcmin'   => ['diam1', 0.0],
        'minor_axis_arcmin'   => ['diam2', 0.0],
        'separation_arcsec'   => ['diam1', 0.0],
        'position_angle'      => ['pa', 999],
    ];

    private const ONLY_DOUBLE_STARS = ['companion_magnitude', 'separation_arcsec'];

    private const NOT_DOUBLE_STARS = ['surface_brightness', 'major_axis_arcmin', 'minor_axis_arcmin'];

    /** Changes larger than these get a warning. */
    private const FAR_ARCMIN = 60.0;

    private const SIZE_FACTOR = 5.0;

    private const MAGNITUDES = 3.0;

    /** Radius (arcminutes) and number of the objects near the new position. */
    private const NEARBY_ARCMIN = 5.0;

    private const NEARBY = 5;

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request) && McpData::isExpert($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request) || ! McpData::isExpert($request)) {
            return Response::error('Only administrators and database experts, with a token that has the "write" permission, can correct objects.');
        }
        if (! $request->user()->can('import_objects', User::class)) {
            return Response::error('The observer works in the role of observer now. To correct objects they have to switch to their administrator or database expert role on DeepskyLog (user menu). Ask them to, then try again.');
        }
        $validated = $request->validate([
            'objects'                       => ['required', 'array', 'min:1', 'max:' . self::MAX_OBJECTS],
            'objects.*.name'                => ['required', 'string', 'max:128'],
            'objects.*.type'                => ['nullable', 'string', 'max:10'],
            'objects.*.ra'                  => ['nullable', 'string', 'max:30', 'required_with:objects.*.dec'],
            'objects.*.dec'                 => ['nullable', 'string', 'max:30', 'required_with:objects.*.ra'],
            'objects.*.magnitude'           => ['nullable', 'numeric', 'between:-30,30'],
            'objects.*.surface_brightness'  => ['nullable', 'numeric', 'between:-30,40'],
            'objects.*.companion_magnitude' => ['nullable', 'numeric', 'between:-30,30'],
            'objects.*.major_axis_arcmin'   => ['nullable', 'numeric', 'gt:0', 'max:6000'],
            'objects.*.minor_axis_arcmin'   => ['nullable', 'numeric', 'gt:0', 'max:6000'],
            'objects.*.separation_arcsec'   => ['nullable', 'numeric', 'gt:0', 'max:3600'],
            'objects.*.position_angle'      => ['nullable', 'numeric', 'between:0,360'],
            'objects.*.clear'               => ['nullable', 'array'],
            'objects.*.clear.*'             => ['required', 'string', 'in:' . implode(',', array_keys(self::FIELDS))],
            'source'                        => ['required', 'string', 'max:200'],
            'apply'                         => ['nullable', 'boolean'],
        ]);
        $apply   = (bool) ($validated['apply'] ?? false);
        $planned = [];
        $results = [];
        foreach (array_values($validated['objects']) as $given) {
            [$object, $result] = $this->plan($given);
            if ($object !== null && isset($planned[$object->name])) {
                return Response::error("{$object->name} is in the call twice: give all its corrections together.");
            }
            if ($object !== null) {
                $planned[$object->name] = $object;
            }
            $results[] = $result;
        }

        // one wrong object stops them all, so what is written is what the observer agreed to
        $wrong = collect($results)->contains(fn (array $result) => isset($result['errors']));
        $write = $apply && ! $wrong;
        if ($write) {
            $this->write($planned, $results, $request->user(), $validated['source']);
        }

        return Response::structured(array_filter([
            'applied'           => $write,
            'objects_corrected' => $write ? collect($results)->whereNotNull('changes')->count() : null,
            'results'           => $results,
            'note'              => match (true) {
                $write           => null,
                $apply && $wrong => 'Nothing was changed, as not every object can be corrected: see errors.',
                default          => 'Nothing was changed yet.',
            },
        ], fn ($value) => $value !== null));
    }

    /**
     * The object with its new values, not saved, and what changes; no object
     * when there is something wrong.
     *
     * @param  array<string, mixed>  $given
     * @return array{0: DeepskyObject|null, 1: array<string, mixed>}
     */
    private function plan(array $given): array
    {
        $canonical = app(ObservingListItemNameResolver::class)->resolve($given['name']);
        $object    = $canonical !== null ? DeepskyObject::query()->find($canonical) : null;
        if ($object === null) {
            return [null, ['name' => $given['name'], 'errors' => ['Not a deep-sky object in DeepskyLog. Try search-objects.']]];
        }

        $wrong  = fn (array $errors) => [null, ['name' => $object->name, 'errors' => $errors]];
        $double = $object->type === 'DS';
        $clear  = $given['clear'] ?? [];
        foreach ($double ? self::NOT_DOUBLE_STARS : self::ONLY_DOUBLE_STARS as $field) {
            if (isset($given[$field]) || in_array($field, $clear, true)) {
                return $wrong(["{$field} is " . ($double ? 'not for a double star.' : 'only for a double star.')]);
            }
        }
        foreach ($clear as $field) {
            if (isset($given[$field])) {
                return $wrong(["{$field} is both given and in clear."]);
            }
        }
        if (isset($given['ra']) && is_numeric(trim($given['ra']))) {
            return $wrong(['Give the right ascension in hours, minutes and seconds ("05h34m31.9s"), not as a decimal number.']);
        }

        $row = (new ObjectCsvImport())->check([[
            'line' => 1, 'name' => $object->name, 'type' => $given['type'] ?? '', 'ra' => trim($given['ra'] ?? ''), 'decl' => trim($given['dec'] ?? ''),
        ]])[0];
        if ($row['errors'] !== []) {
            return $wrong($row['errors']);
        }
        $type = $row['values']['type'];
        if ($type !== '' && ($type === 'DS') !== $double) {
            return $wrong(['A double star keeps its separation where another object has its size: change this type on the edit page, ' . route('object.edit', ['slug' => $object->slug]) . '.']);
        }

        $before   = $this->values($object);
        $warnings = [];
        $moved    = null;
        if ($type !== '') {
            $object->type = $type;
        }
        if ($row['values']['ra'] !== null) {
            [$ra, $dec] = [$row['values']['ra'], $row['values']['decl']];
            $moved      = RepairNebulaPositions::separationArcmin((float) $object->ra, (float) $object->decl, $ra, $dec);
            // the same position, but for the rounding: nothing to change
            if ($moved * 60 < 0.5) {
                $moved = null;
            } else {
                $object->fill(['ra' => $ra, 'decl' => $dec] + DeepskyObjectCreator::coordinateDerivedFields($ra, $dec, 'object correction'));
            }
        }
        foreach (self::FIELDS as $field => [$column, $unknown]) {
            if (isset($given[$field])) {
                $object->{$column} = match (true) {
                    $column === 'pa'                 => (int) round((float) $given[$field]) % ($double ? 360 : 180),
                    str_ends_with($field, '_arcmin') => (float) $given[$field] * 60,
                    default                          => (float) $given[$field],
                };
            } elseif (in_array($field, $clear, true)) {
                $object->{$column} = $unknown;
            }
        }
        if (! $double && (float) $object->diam2 > (float) $object->diam1) {
            return $wrong(['The minor axis is larger than the major axis: give both.']);
        }
        $magnitude     = (float) $object->mag < 99 ? (float) $object->mag : null;
        $object->SBObj = DeepskyObjectCreator::surfaceBrightness($magnitude, (float) $object->diam1, (float) $object->diam2) ?? -999;

        $after   = $this->values($object);
        $changes = [];
        foreach ($after as $field => $value) {
            if ($value !== $before[$field]) {
                $changes[$field] = ['old' => $before[$field] ?? 'unknown', 'new' => $value ?? 'unknown'];
            }
        }

        if ($moved !== null && $moved > self::FAR_ARCMIN) {
            $warnings[] = 'The object moves more than a degree: check that both names are the same object.';
        }
        foreach (['major_axis_arcmin', 'separation_arcsec'] as $field) {
            if (isset($before[$field], $after[$field]) && max($after[$field] / $before[$field], $before[$field] / $after[$field]) > self::SIZE_FACTOR) {
                $warnings[] = "{$field} changes by more than a factor " . self::SIZE_FACTOR . ': check the unit in the source.';
            }
        }
        if (isset($before['magnitude'], $after['magnitude']) && abs($after['magnitude'] - $before['magnitude']) > self::MAGNITUDES) {
            $warnings[] = 'The magnitude changes by more than ' . self::MAGNITUDES . ': check that it is a visual magnitude of the same object.';
        }

        $nearby = $moved === null ? [] : array_values(array_filter(
            NearbyObjects::within((float) $object->ra, (float) $object->decl, self::NEARBY_ARCMIN / 60, self::NEARBY + 1),
            fn (array $near) => $near['name'] !== $object->name
        ));

        return [$object, array_filter([
            'name'                       => $object->name,
            'url'                        => McpData::objectUrl($object->slug),
            'edit_url'                   => $object->slug ? route('object.edit', ['slug' => $object->slug]) : null,
            'changes'                    => $changes ?: null,
            'status'                     => $changes === [] ? 'DeepskyLog already has these values.' : null,
            'moves_arcmin'               => $moved !== null ? round($moved, 1) : null,
            'near_new_position'          => array_map(fn (array $near) => ['name' => $near['name'], 'type' => $near['type_label'], 'distance_arcmin' => $near['separation']], $nearby) ?: null,
            'observations_in_deepskylog' => (int) (DB::table('object_observation_stats')->where('object_name', $object->name)->value('observations') ?? 0),
            'warnings'                   => $warnings ?: null,
        ], fn ($value) => $value !== null)];
    }

    /**
     * The values of an object as the answer shows them, null when unknown.
     *
     * @return array<string, string|int|float|null>
     */
    private function values(DeepskyObject $object): array
    {
        $magnitude = fn ($value) => is_numeric($value) && (float) $value < 99 ? round((float) $value, 2) : null;
        $positive  = fn ($value, float $unit, int $decimals) => (float) $value > 0 ? round((float) $value / $unit, $decimals) : null;
        $angle     = is_numeric($object->pa) && $object->pa >= 0 && $object->pa < 360 ? (int) $object->pa : null;

        return [
            'type'          => (string) $object->type,
            'position'      => $object->formattedRa() . ' ' . $object->formattedDec(),
            'constellation' => (string) $object->con,
            'magnitude'     => $magnitude($object->mag),
        ] + ($object->type === 'DS' ? [
            'companion_magnitude' => $magnitude($object->subr),
            'separation_arcsec'   => $positive($object->diam1, 1, 2),
        ] : [
            'surface_brightness' => $magnitude($object->subr),
            'major_axis_arcmin'  => $positive($object->diam1, 60, 2),
            'minor_axis_arcmin'  => $positive($object->diam2, 60, 2),
        ]) + ['position_angle' => $angle];
    }

    /**
     * Save the objects that change, with the old values in the review note.
     *
     * @param  array<string, DeepskyObject>  $objects
     * @param  list<array<string, mixed>>  $results
     */
    private function write(array $objects, array $results, User $user, string $source): void
    {
        $changed = collect($results)->whereNotNull('changes')->pluck('changes', 'name')->all();
        if ($changed === []) {
            return;
        }
        DB::transaction(function () use ($objects, $changed, $user, $source) {
            foreach ($changed as $name => $changes) {
                $object = $objects[$name];
                $list   = collect($changes)->map(fn (array $change, string $field) => "{$field} {$change['old']} -> {$change['new']}")->implode('; ');
                $note   = now()->toDateString() . " corrected with an AI assistant by {$user->name}: {$list}. Source: {$source}";
                // the status stays: it is for who reviews the object
                $object->review_note = mb_substr(trim($note . "\n" . $object->review_note), 0, DeepskyObject::REVIEW_NOTE_LENGTH);
                $object->timestamp   = now();
                $object->save();
            }
        });
        foreach (array_keys($changed) as $name) {
            ObjectSearchIndex::syncObject($name);
        }
        ResponseCache::clear();
        Log::info('Objects corrected with an AI assistant', ['user' => $user->username, 'source' => $source, 'changes' => $changed]);
    }

    public function schema(JsonSchema $schema): array
    {
        $types = collect((new ObjectCsvImport())->types())->map(fn (string $name, string $code) => "{$code} ({$name})")->implode(', ');

        return [
            'objects' => $schema->array()->max(self::MAX_OBJECTS)->items($schema->object([
                'name'                => $schema->string()->description('The object as DeepskyLog has it.')->required(),
                'type'                => $schema->string()->description('The code of its type: ' . $types . '.'),
                'ra'                  => $schema->string()->description('Right ascension J2000 in hours, minutes and seconds: "05h34m31.9s". Together with dec.'),
                'dec'                 => $schema->string()->description('Declination J2000: "+22d00m52s" or decimal degrees.'),
                'magnitude'           => $schema->number()->description('Visual magnitude; of a double star the primary\'s.'),
                'surface_brightness'  => $schema->number()->description('In mag/arcmin².'),
                'major_axis_arcmin'   => $schema->number(),
                'minor_axis_arcmin'   => $schema->number(),
                'position_angle'      => $schema->number()->description('Degrees.'),
                'separation_arcsec'   => $schema->number()->description('Only for a double star (DS).'),
                'companion_magnitude' => $schema->number()->description('Only for a double star (DS).'),
                'clear'               => $schema->array()->items($schema->string()->enum(array_keys(self::FIELDS)))->description('Values that are wrong while the right one is not known: they become unknown.'),
            ]))->required(),
            'source' => $schema->string()->description('Where the right values come from: the catalogue or document.')->required(),
            'apply'  => $schema->boolean()->description('Write the corrections. Only after the observer agreed with the old and new values of the check (default false: check only).'),
        ];
    }
}

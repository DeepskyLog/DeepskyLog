<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\ObservingList;
use App\Services\ObservingListItemNameResolver;
use App\Services\ObservingListTimes;
use App\Services\StruveSigmaNames;
use App\Support\EphemerisDate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission (only
 * offered to such a token, and checked again when called). The owner of the
 * list may use it, and the members of a club the list is shared with to edit
 * together (the addItem and removeItem abilities), as on the list page.
 */
#[Description('Change the objects of an observing list the observer may edit: add objects at the end, remove objects (with their note and time), and set or remove the note or the planned time of an object. Names are resolved as search-objects does; unknown names are reported. Show the observer what will change and ask before changing it. plan-observing-list and save-observing-list-times give the whole list times at once.')]
#[IsDestructive]
class EditObservingListObjects extends Tool
{
    public const MAX_OBJECTS = 500;

    /** as the edit form of an item */
    public const MAX_NOTE_LENGTH = 2000;

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to change lists.');
        }
        $validated = $request->validate([
            'id'               => ['required', 'integer'],
            'add'              => ['nullable', 'array', 'max:' . self::MAX_OBJECTS],
            'add.*'            => ['required', 'string', 'max:100'],
            'remove'           => ['nullable', 'array', 'max:' . self::MAX_OBJECTS],
            'remove.*'         => ['required', 'string', 'max:255'],
            'changes'          => ['nullable', 'array', 'max:' . self::MAX_OBJECTS],
            'changes.*.object' => ['required', 'string', 'max:255'],
            'changes.*.note'   => ['nullable', 'string', 'max:' . self::MAX_NOTE_LENGTH],
            'changes.*.time'   => ['nullable', 'date_format:H:i'],
            'night'            => ['nullable', 'date_format:Y-m-d'],
        ]);
        $user    = $request->user();
        $list    = ObservingList::query()->find($validated['id']);
        $add     = $validated['add']     ?? [];
        $remove  = $validated['remove']  ?? [];
        $changes = $validated['changes'] ?? [];
        if ($list === null || ! $user->can('view', $list)) {
            return Response::error('No observing list with that id that you may see. list-my-observing-lists gives the ids of yours.');
        }
        if (! $user->can('addItem', $list) || ! $user->can('removeItem', $list)) {
            return Response::error('The observer may not edit this list: it is not theirs, nor shared with a club of theirs to edit together.');
        }
        if ($add === [] && $remove === [] && $changes === []) {
            return Response::error('Give objects to add or remove, or changes.');
        }

        $names  = $this->names([...$add, ...$remove, ...array_column($changes, 'object')]);
        $key    = fn (string $name) => mb_strtolower($names[$name] ?? $name);
        $result = DB::transaction(function () use ($list, $user, $add, $remove, $changes, $names, $key, $validated) {
            $result = array_fill_keys(['added', 'already_in_list', 'removed', 'changed', 'unknown_names', 'not_in_list'], []);
            $items  = [];
            foreach ($list->items()->orderBy('sort_order')->orderBy('id')->get() as $item) {
                $items[mb_strtolower((string) $item->object_name)][] = $item;
            }
            // a list may hold an object under a name that no longer resolves
            $find = fn (string $name) => isset($items[$key($name)]) ? $key($name) : mb_strtolower(trim($name));

            foreach ($remove as $name) {
                $found = $find($name);
                if (! isset($items[$found])) {
                    $result['not_in_list'][] = $name;

                    continue;
                }
                $result['removed'][] = $items[$found][0]->object_name;
                foreach ($items[$found] as $item) {
                    $item->delete();
                }
                unset($items[$found]);
            }

            foreach ($add as $name) {
                if ($names[$name] === null) {
                    $result['unknown_names'][] = $name;
                } elseif (isset($items[$key($name)])) {
                    $result['already_in_list'][] = $names[$name];
                } else {
                    $items[$key($name)] = [$list->items()->create([
                        'object_name'      => $names[$name],
                        'source_mode'      => 'manual',
                        'added_by_user_id' => $user->id,
                    ])];
                    $result['added'][] = $names[$name];
                }
            }

            $location = McpData::location($user);
            $timezone = $list->planned_timezone ?: EphemerisDate::timezone($location);
            $night    = $validated['night'] ?? ($location?->hasValidCoordinates() ? McpData::tonight($location) : EphemerisDate::today($timezone));
            foreach ($changes as $change) {
                $found = $find($change['object']);
                if (! isset($items[$found])) {
                    $result['not_in_list'][] = $change['object'];

                    continue;
                }
                $item = $items[$found][0];
                // only an empty text removes it: an assistant may send null for what it leaves out
                if (isset($change['note'])) {
                    $note = trim(strip_tags($change['note']));
                    $item->update(['item_description' => $note !== '' ? $note : null]);
                }
                if (isset($change['time'])) {
                    ObservingListTimes::setTime($list, $item, $change['time'] ?: null, $night, $timezone);
                }
                $result['changed'][] = array_filter([
                    'object' => $item->object_name,
                    'note'   => $item->item_description,
                    'time'   => $item->planned_at?->copy()->setTimezone($list->planned_timezone ?: $timezone)->format('Y-m-d H:i'),
                ], fn ($value) => $value !== null);
            }

            return $result;
        });

        return Response::structured([
            'id'              => $list->id,
            'name'            => $list->name_decoded,
            'url'             => route('observing-list.show', $list),
            'objects_in_list' => $list->items()->count(),
        ] + array_filter($result));
    }

    /**
     * The names lists store, by the names given; null for an unknown one.
     *
     * @param  list<string>  $given
     * @return array<string, string|null>
     */
    private function names(array $given): array
    {
        $resolver = app(ObservingListItemNameResolver::class);
        $spelled  = [];
        foreach ($given as $name) {
            $spelled[$name] = $resolver->clean(StruveSigmaNames::designation(trim($name)) ?? $name);
        }
        $resolved = $resolver->resolveMany($spelled);

        return array_map(fn (string $name) => $resolved[$name] ?? null, $spelled);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id'      => $schema->integer()->description('The id of the list (from list-my-observing-lists).')->required(),
            'add'     => $schema->array()->items($schema->string())->description('Objects to add at the end, in this order. An object the list already holds stays as it is.'),
            'remove'  => $schema->array()->items($schema->string())->description('Objects to remove, with their note and time.'),
            'changes' => $schema->array()->items($schema->object([
                'object' => $schema->string()->description('An object of the list (or one of add).')->required(),
                'note'   => $schema->string()->description('Its new note (plain text); empty removes the note. Leave out to keep it.'),
                'time'   => $schema->string()->description('Its new planned time (H:i, in the night and time zone of the list; before noon is the morning after); empty removes the time. Leave out to keep it.'),
            ]))->description('New notes and times of objects in the list.'),
            'night' => $schema->string()->format('date')->description('The evening of the night (Y-m-d) of the times, only used when the list has no night yet (default tonight).'),
        ];
    }
}

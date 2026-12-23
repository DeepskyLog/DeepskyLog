<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpListPlan;
use App\Models\ObservingList;
use App\Services\ObservingListTimes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Traits\Localizable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission (only
 * offered to such a token, and checked again when called). As on the list
 * page, only the owner saves times in a list; anyone who may see it saves
 * them as a new list of their own.
 */
#[Description('Save the schedule plan-observing-list proposes for the same arguments: in the list itself (only the observer\'s own list; it replaces the times the list had and puts the objects in observing order), or with as_new_list as a new private list, which leaves the list as it is. clear removes all times of the list instead. Show the observer the schedule with plan-observing-list and ask before saving. The page of the list then works as a plan at the eyepiece.')]
#[IsDestructive]
class SaveObservingListTimes extends Tool
{
    use Localizable;

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to change lists.');
        }
        $validated = $request->validate(McpListPlan::rules() + [
            'as_new_list'   => ['nullable', 'boolean'],
            'new_list_name' => ['nullable', 'string', 'max:' . UpdateObservingList::MAX_NAME_LENGTH],
            'clear'         => ['nullable', 'boolean'],
        ]);
        $user  = $request->user();
        $list  = ObservingList::query()->find($validated['id']);
        $asNew = ! empty($validated['as_new_list']);
        $clear = ! empty($validated['clear']);
        if ($clear && $asNew) {
            return Response::error('clear removes the times of the list itself; leave out as_new_list.');
        }
        if ($list === null || ! $user->can('view', $list)) {
            return Response::error('No observing list with that id that you may see. list-my-observing-lists gives the ids of yours.');
        }
        if (! $asNew && ! $user->can('update', $list)) {
            return Response::error('Only the owner may change the times of this list. Use as_new_list to save the schedule as a list of your own.');
        }
        if ($asNew && ! $user->can('create', ObservingList::class)) {
            return Response::error('The observer may not create observing lists while working in their current role.');
        }

        if ($clear) {
            $hadTimes = $list->items()->whereNotNull('planned_at')->count();
            ObservingListTimes::clear($list);

            return Response::structured(['id' => $list->id, 'name' => $list->name_decoded, 'url' => route('observing-list.show', $list), 'times_removed' => $hadTimes]);
        }

        $location = McpListPlan::location($user, $list, $validated['location_id'] ?? null);
        $proposal = McpListPlan::propose($user, $list, $location, $validated);
        if (is_string($proposal)) {
            return Response::error($proposal);
        }
        if ($proposal['objects'] === []) {
            return Response::error('No object of the list gets a time in these hours, so nothing was saved. plan-observing-list tells why.');
        }

        if ($asNew) {
            $name = trim(strip_tags((string) ($validated['new_list_name'] ?? '')));
            // its default name and description are in the observer's language
            $list = $this->withLocale($user->language, fn () => ObservingListTimes::saveAsNew($user, $list, $location, $proposal, $name));
        } else {
            ObservingListTimes::save($list, $location, $proposal);
        }

        return Response::structured([
            'id'              => $list->id,
            'name'            => $list->name_decoded,
            'url'             => route('observing-list.show', $list),
            'at_the_eyepiece' => route('observing-list.eyepiece', $list),
            'saved'           => true,
            'new_list'        => $asNew,
        ] + McpListPlan::present($proposal, $location));
    }

    public function schema(JsonSchema $schema): array
    {
        return McpListPlan::schema($schema) + [
            'as_new_list'   => $schema->boolean()->description('Save the schedule as a new private list instead of in the list itself.'),
            'new_list_name' => $schema->string()->description('The name of the new list (default: the name of the list and the night).'),
            'clear'         => $schema->boolean()->description('Remove all times of the list; the other arguments are then not used.'),
        ];
    }
}

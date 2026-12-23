<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpListPlan;
use App\Models\ObservingList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Propose an observing schedule for the objects of an observing list (the observer\'s own or a public one) in one night: the time and altitude of each object in the order to observe them, so that each is high enough and as many as possible fit, and the objects that get no time with the reason. Only shows the schedule; save-observing-list-times saves it with the same arguments.')]
#[IsReadOnly]
class PlanObservingList extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate(McpListPlan::rules());
        $user      = $request->user();
        $list      = ObservingList::query()->find($validated['id']);
        if ($list === null || ! $user->can('view', $list)) {
            return Response::error('No observing list with that id that you may see. list-my-observing-lists gives the ids of yours.');
        }

        $location = McpListPlan::location($user, $list, $validated['location_id'] ?? null);
        $proposal = McpListPlan::propose($user, $list, $location, $validated);
        if (is_string($proposal)) {
            return Response::error($proposal);
        }

        return Response::structured(['id' => $list->id, 'name' => $list->name_decoded, 'saved' => false] + McpListPlan::present($proposal, $location));
    }

    public function schema(JsonSchema $schema): array
    {
        return McpListPlan::schema($schema);
    }
}

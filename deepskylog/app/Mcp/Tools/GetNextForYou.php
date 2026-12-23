<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpSuggestions;
use App\Services\NextForYou;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('"Next for you": deep-sky objects the observer has not seen that suit their taste, because observers who saw the same objects saw these too, and that their standard telescope shows at their standard location. Best suggestion first, each with the seen objects it is based on (because). For one night use get-tonights-best, for objects by criteria find-objects. The first call may answer that it is still calculating: call it again.')]
#[IsReadOnly]
class GetNextForYou extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'well_placed_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'limit'             => ['nullable', 'integer', 'min:1', 'max:' . McpSuggestions::MAX_LIMIT],
        ]);
        $user  = $request->user();
        $month = $validated['well_placed_month'] ?? null;

        $next   = NextForYou::for($user);
        $result = McpSuggestions::result($next, $user);
        if (! is_array($result)) {
            return $result;
        }
        if ($month !== null && ! $next->location->hasValidCoordinates()) {
            return Response::error('well_placed_month needs a standard location with coordinates.');
        }

        $shown   = $next->objects($result, NextForYou::MAX_CANDIDATES);
        $objects = McpSuggestions::wellPlaced($shown['objects'], $month, $next->location);

        return Response::structured(array_filter([
            'url'               => route('observing-list.next-for-you'),
            'instrument'        => $next->instrumentName(),
            'location'          => $next->locationName(),
            'based_on_seen'     => $result['seen'],
            'well_placed_month' => $month,
            'total'             => count($objects),
            'note'              => $shown['pending'] ? 'The contrast reserves of some candidates are still being calculated: a later call may give more objects.' : null,
            'objects'           => array_map(fn (array $object) => McpSuggestions::row($object, [
                'double_star_verdict' => $object['verdict'] ?? null,
                'because'             => array_column($object['because'], 'name'),
            ]), array_slice($objects, 0, (int) ($validated['limit'] ?? McpSuggestions::DEFAULT_LIMIT))),
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'well_placed_month' => $schema->integer()->min(1)->max(12)->description('Only objects well placed in the dark hours of this month (1-12).'),
            'limit'             => $schema->integer()->min(1)->max(McpSuggestions::MAX_LIMIT)->description('At most this many (default ' . McpSuggestions::DEFAULT_LIMIT . '); total says how many there are.'),
        ];
    }
}

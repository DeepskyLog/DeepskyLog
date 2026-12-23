<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpSuggestions;
use App\Services\RevisitObjects;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Deep-sky objects the observer has already seen that are worth a second look: one of their telescopes (default the standard one) shows them clearly better than the instruments they saw them with, and they saw them only with a much smaller instrument or never drew them. Largest gain in contrast reserve first. The first call may answer that it is still calculating: call it again.')]
#[IsReadOnly]
class GetObjectsToRevisit extends Tool
{
    /** The reasons and those of RevisitObjects. */
    private const REASONS = ['smaller_instrument' => RevisitObjects::SMALLER, 'never_drawn' => RevisitObjects::UNDRAWN];

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'instrument_id'     => ['nullable', 'integer'],
            'location_id'       => ['nullable', 'integer'],
            'reason'            => ['nullable', 'string', 'in:' . implode(',', array_keys(self::REASONS))],
            'well_placed_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'limit'             => ['nullable', 'integer', 'min:1', 'max:' . McpSuggestions::MAX_LIMIT],
        ]);
        $user    = $request->user();
        $reason  = self::REASONS[$validated['reason'] ?? ''] ?? null;
        $month   = $validated['well_placed_month']           ?? null;
        $revisit = RevisitObjects::for($user, $validated['instrument_id'] ?? null, $validated['location_id'] ?? null);

        // the page falls back on the standard ones; an id asked for must be the one used
        if (! empty($validated['instrument_id']) && (int) $revisit->instrument?->id !== (int) $validated['instrument_id']) {
            return Response::error('No active instrument of the observer with that id. get-my-profile lists the instruments.');
        }
        if (! empty($validated['location_id']) && (int) $revisit->location?->id !== (int) $validated['location_id']) {
            return Response::error('No active location of the observer with that id. get-my-profile lists the locations.');
        }

        $result = McpSuggestions::result($revisit, $user);
        if (! is_array($result)) {
            return $result;
        }
        $shown   = $revisit->objects($result, $reason, max(1, count($result['objects'])));
        $objects = McpSuggestions::wellPlaced($shown['objects'], $month, $revisit->location);

        return Response::structured(array_filter([
            'url' => route('observing-list.revisit', array_filter([
                'instrument' => $revisit->instrument->id,
                'location'   => $revisit->location->id,
                'reason'     => $reason,
            ])),
            'instrument'        => $revisit->instrumentName(),
            'location'          => $revisit->locationName(),
            'sky_sqm'           => round((float) $result['sqm'], 2),
            'well_placed_month' => $month,
            'total'             => count($objects),
            'objects'           => array_map(fn (array $object) => McpSuggestions::row($object, [
                'contrast_reserve_before' => $object['before'],
                'gain'                    => $object['gain'],
                'largest_aperture_mm'     => $object['aperture'],
                'drawn'                   => $object['drawn'],
            ]), array_slice($objects, 0, (int) ($validated['limit'] ?? McpSuggestions::DEFAULT_LIMIT))),
        ], fn ($value) => $value !== null));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'instrument_id'     => $schema->integer()->description('The telescope to revisit them with: one of the observer\'s active instruments (default the standard telescope; get-my-profile).'),
            'location_id'       => $schema->integer()->description('One of the observer\'s active locations (default the standard location).'),
            'reason'            => $schema->string()->enum(array_keys(self::REASONS))->description('smaller_instrument: only seen with a much smaller instrument (largest_aperture_mm); never_drawn: never drawn. Leave out for both.'),
            'well_placed_month' => $schema->integer()->min(1)->max(12)->description('Only objects well placed in the dark hours of this month (1-12) at the location.'),
            'limit'             => $schema->integer()->min(1)->max(McpSuggestions::MAX_LIMIT)->description('At most this many (default ' . McpSuggestions::DEFAULT_LIMIT . '); total says how many there are.'),
        ];
    }
}

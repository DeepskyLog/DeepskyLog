<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpSuggestions;
use App\Models\Instrument;
use App\Models\User;
use App\Services\ContrastReserveCalculator;
use App\Services\EquipmentGain;
use App\Services\EyepieceGaps;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Which eyepieces the observer is missing for one of their telescopes: the ladder of the magnifications their active eyepieces (and Barlows and reducers) give with it, with exit pupil and true field; the gaps in it (no wide field, too large a step, no high magnification); and the focal lengths that would fill them, each with the number of deep-sky objects not seen yet that it would make visible. That number is often 0: a suggested eyepiece then only gives a better view. No brands or prices. For the objects themselves call get-equipment-gain with planned_eyepiece.')]
#[IsReadOnly]
class GetEyepieceGaps extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'instrument_id'     => ['nullable', 'integer'],
            'instrument_set_id' => ['nullable', 'integer'],
            'location_id'       => ['nullable', 'integer'],
        ]);
        $user = $request->user();

        $instrument = McpData::instrument($user, $validated['instrument_id'] ?? null);
        if ($instrument === null) {
            return Response::error(empty($validated['instrument_id'])
                ? 'The observer has no standard telescope: give an instrument_id (get-my-profile lists the instruments).'
                : 'No instrument of the observer with that id. get-my-profile lists the instruments.');
        }
        if (! EyepieceGaps::applies($instrument)) {
            return Response::error('This instrument does not take eyepieces, or its aperture or focal length is not filled in.');
        }
        $set = EyepieceGaps::set($user, $validated['instrument_set_id'] ?? null);
        if (! empty($validated['instrument_set_id']) && $set === null) {
            return Response::error('No instrument set of the observer with that id. list-my-instrument-sets lists them.');
        }
        $location = EquipmentGain::location($user, $validated['location_id'] ?? null);
        if (! empty($validated['location_id']) && (int) $location?->id !== (int) $validated['location_id']) {
            return Response::error('No active location of the observer with that id. get-my-profile lists the locations.');
        }

        $ladder          = new EyepieceGaps($user, $instrument, $set);
        $gaps            = $ladder->gaps();
        $gain            = fn (array $suggestion) => EquipmentGain::forPlannedEyepiece($user, $instrument, [...$suggestion, 'instrument_set' => $set?->id], $location);
        [$counts, $note] = $this->counts($user, array_map($gain, array_merge(...array_column($gaps, 'suggestions'))));

        return Response::structured(array_filter([
            'url'                          => $instrument->slug ? route('instrument.show', array_filter([$user->slug, $instrument->slug, 'set' => $set?->id])) : null,
            'instrument'                   => McpData::plain($instrument->fullName()),
            'instrument_set'               => $set ? McpData::plain($set->name) : null,
            'focal_length_mm'              => round($ladder->focalLength(), 1),
            'focal_ratio'                  => round($ladder->focalRatio(), 1),
            'highest_useful_magnification' => (int) round((float) $instrument->aperture_mm / $ladder->highExitPupil()),
            'ladder'                       => array_map($this->step(...), $ladder->steps()),
            'gaps'                         => array_map(fn (array $gap) => $this->gap($gap, $counts, $user, $instrument, $set?->id), $gaps),
            'counted_from'                 => $counts ? McpData::plain($location->name) : null,
            'note'                         => $note,
        ], fn ($value) => $value !== null));
    }

    /**
     * The objects each suggested eyepiece adds, keyed on its focal length.
     * All calculations are queued first, then waited for together.
     *
     * @param  list<EquipmentGain>  $gains
     * @return array{0: array<string, int>, 1: ?string}  the counts there are, and why others are missing
     */
    private function counts(User $user, array $gains): array
    {
        if ($gains === []) {
            return [[], null];
        }
        $unavailable = $gains[0]->unavailable();
        if ($unavailable !== null) {
            return [[], 'No numbers of objects: ' . $unavailable];
        }

        foreach ($gains as $gain) {
            McpSuggestions::result($gain, $user, 0.0);
        }
        $until  = microtime(true) + McpSuggestions::WAIT_SECONDS;
        $counts = [];
        $busy   = false;
        foreach ($gains as $gain) {
            while (($result = $gain->result()) === null && $gain->pending() && microtime(true) < $until) {
                usleep(400_000);
            }
            // finished between the two checks
            $result ??= $gain->result();
            if ($result !== null) {
                $counts[(string) $gain->planned['focal_length']] = $gain->unseenTotal($result);
            }
            $busy = $busy || ($result === null && $gain->pending());
        }

        return [$counts, match (true) {
            count($counts) === count($gains) => null,
            $busy                            => 'DeepskyLog is still counting the objects of the suggestions without new_objects: call the tool again with the same arguments in about 10 seconds for them.',
            default                          => 'The objects of the suggestions without new_objects could not be counted now. Try again in an hour.',
        }];
    }

    /**
     * @param  array<string, mixed>  $step  of EyepieceGaps::steps()
     * @return array<string, mixed>
     */
    private function step(array $step): array
    {
        $zoom = $step['max_magnification'] !== null;

        return array_filter([
            'magnification'     => $step['magnification'],
            'max_magnification' => $step['max_magnification'],
            'exit_pupil_mm'     => round($step['exit_pupil'], 1),
            'min_exit_pupil_mm' => $zoom ? round($step['min_exit_pupil'], 1) : null,
            'true_field_deg'    => $step['field'] !== null ? round($step['field'], 2) : null,
            'light_lost'        => round($step['exit_pupil'], 1) > ContrastReserveCalculator::EYE_PUPIL_MM ? 'exit pupil wider than the pupil of the eye' : null,
            'given_by'          => array_map(
                fn (array $combination) => McpData::plain($combination['eyepiece']->name) . ($combination['lens'] ? ' + ' . McpData::plain($combination['lens']->name) : ''),
                $step['combinations'],
            ),
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $gap  of EyepieceGaps::gaps()
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function gap(array $gap, array $counts, User $user, Instrument $instrument, ?int $setId): array
    {
        $low  = $gap['kind'] === 'low';
        $high = $gap['kind'] === 'high';

        return array_filter([
            'kind' => $gap['kind'],
            'why'  => match (true) {
                $low    => 'No wide field: a low magnification helps to find objects and shows large ones whole.',
                $high   => 'No high magnification for planets, small planetary nebulae and close double stars on steady nights.',
                default => 'The step between two magnifications is large.',
            },
            // the side of the ladder the gap starts from
            'widest_field_deg'      => $low && $gap['field'] !== null ? round($gap['field'], 2) : null,
            'lowest_magnification'  => $low ? $gap['magnification'] : null,
            'highest_magnification' => $high ? $gap['magnification'] : null,
            'from_magnification'    => ! $low && ! $high ? $gap['magnification'] : null,
            'to_magnification'      => $gap['to_magnification'],
            'from_exit_pupil_mm'    => $gap['from'],
            'to_exit_pupil_mm'      => $gap['to'],
            'suggested_eyepieces'   => array_map(fn (array $suggestion) => array_filter([
                'focal_length_mm'    => $suggestion['focal_length'],
                'apparent_field_deg' => $suggestion['apparent_fov'],
                'magnification'      => $suggestion['magnification'],
                'exit_pupil_mm'      => $suggestion['exit_pupil'],
                'true_field_deg'     => round($suggestion['field'], 2),
                'new_objects'        => $counts[(string) $suggestion['focal_length']] ?? null,
                'url'                => $instrument->slug ? route('instrument.what-if-eyepiece', array_filter([
                    'user'           => $user->slug,
                    'instrument'     => $instrument->slug,
                    'focal_length'   => $suggestion['focal_length'],
                    'apparent_field' => $suggestion['apparent_fov'],
                    'set'            => $setId,
                ])) : null,
            ], fn ($value) => $value !== null), $gap['suggestions']),
        ], fn ($value) => $value !== null);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'instrument_id'     => $schema->integer()->description('A telescope of the observer that takes eyepieces (default the standard telescope).'),
            'instrument_set_id' => $schema->integer()->description('Only count the eyepieces and lenses of this instrument set (default all active ones), such as a travel kit.'),
            'location_id'       => $schema->integer()->description('Count the objects from this active location (default the standard location).'),
        ];
    }
}

<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpSuggestions;
use App\Models\User;
use App\Services\EquipmentGain;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('What a telescope, binoculars or an eyepiece adds: how many deep-sky objects it shows from one of the observer\'s locations that their other equipment does not show, and the most observed of those they have not seen yet. Give one of: planned_telescope, planned_binoculars or planned_eyepiece for equipment they think of buying, or instrument_id or eyepiece_id for equipment they have. It only counts objects that become visible, not that others look better, and says nothing about price, weight or quality. The first call may answer that it is still calculating: call it again.')]
#[IsReadOnly]
class GetEquipmentGain extends Tool
{
    private const EQUIPMENT = ['planned_telescope', 'planned_binoculars', 'planned_eyepiece', 'instrument_id', 'eyepiece_id'];

    /** The objects read for the numbers per type and difficulty, the most observed first. */
    private const MAX_COUNTED = 5000;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'planned_telescope'                   => ['nullable', 'array'],
            'planned_telescope.aperture_mm'       => ['required_with:planned_telescope', 'numeric', 'between:10,2000'],
            'planned_telescope.focal_length_mm'   => ['nullable', 'numeric', 'between:50,20000'],
            'planned_binoculars'                  => ['nullable', 'array'],
            'planned_binoculars.aperture_mm'      => ['required_with:planned_binoculars', 'numeric', 'between:10,2000'],
            'planned_binoculars.magnification'    => ['nullable', 'integer', 'between:1,100'],
            'planned_eyepiece'                    => ['nullable', 'array'],
            'planned_eyepiece.focal_length_mm'    => ['required_with:planned_eyepiece', 'numeric', 'between:1,100'],
            'planned_eyepiece.apparent_field_deg' => ['nullable', 'numeric', 'between:20,130'],
            'planned_eyepiece.instrument_id'      => ['nullable', 'integer'],
            'instrument_id'                       => ['nullable', 'integer'],
            'eyepiece_id'                         => ['nullable', 'integer'],
            'compare_instrument_ids'              => ['nullable', 'array', 'max:50'],
            'compare_instrument_ids.*'            => ['integer'],
            'location_id'                         => ['nullable', 'integer'],
            'well_placed_month'                   => ['nullable', 'integer', 'min:1', 'max:12'],
            'limit'                               => ['nullable', 'integer', 'min:1', 'max:' . McpSuggestions::MAX_LIMIT],
        ]);
        $user  = $request->user();
        $month = $validated['well_placed_month'] ?? null;
        $given = array_values(array_filter(self::EQUIPMENT, fn (string $key) => ! empty($validated[$key])));
        if (count($given) !== 1) {
            return Response::error('Give exactly one of ' . implode(', ', self::EQUIPMENT) . '.');
        }

        $gain = $this->gain($user, $given[0], $validated);
        if (is_string($gain)) {
            return Response::error($gain);
        }
        if (! empty($validated['location_id']) && (int) $gain->location?->id !== (int) $validated['location_id']) {
            return Response::error('No active location of the observer with that id. get-my-profile lists the locations.');
        }

        $result = McpSuggestions::result($gain, $user);
        if (! is_array($result)) {
            return $result;
        }
        $shown   = $gain->objects($result, self::MAX_COUNTED);
        $objects = McpSuggestions::wellPlaced($shown['objects'], $month, $gain->location);
        $count   = function (string $key) use ($objects) {
            $counts = array_count_values(array_filter(array_column($objects, $key)));
            arsort($counts);

            return $counts ?: null;
        };

        return Response::structured(array_filter([
            'url'               => $this->url($gain, $user),
            'equipment'         => $gain->equipmentName(),
            'used_with'         => in_array($gain->kind, [EquipmentGain::EYEPIECE, EquipmentGain::PLANNED_EYEPIECE], true) ? $gain->instrumentName() : null,
            'compared_with'     => $result['compared'],
            'location'          => $gain->locationName(),
            'sky_sqm'           => round((float) $result['sqm'], 2),
            'newly_visible'     => $result['total'],
            'not_seen_yet'      => $shown['total'],
            'well_placed_month' => $month,
            'in_that_month'     => $month !== null ? count($objects) : null,
            'by_type'           => $count('type'),
            'by_category'       => $count('category'),
            'note'              => $shown['total'] > self::MAX_COUNTED ? 'by_type, by_category and in_that_month count the ' . self::MAX_COUNTED . ' most observed objects not seen yet.' : null,
            'objects'           => array_map(fn (array $object) => McpSuggestions::row($object, [
                'contrast_reserve_before'    => $object['before'],
                'observations_in_deepskylog' => $object['observations'],
            ]), array_slice($objects, 0, (int) ($validated['limit'] ?? McpSuggestions::DEFAULT_LIMIT))),
        ], fn ($value) => $value !== null));
    }

    /**
     * The calculation for the equipment given, or the error.
     *
     * @param  array<string, mixed>  $validated
     */
    private function gain(User $user, string $key, array $validated): EquipmentGain|string
    {
        $locationId = $validated['location_id']            ?? null;
        $compare    = $validated['compare_instrument_ids'] ?? null;
        $value      = $validated[$key];

        if ($key === 'planned_eyepiece') {
            $instrument = McpData::instrument($user, $value['instrument_id'] ?? null);
            if ($instrument === null) {
                return empty($value['instrument_id'])
                    ? 'The observer has no standard telescope: give planned_eyepiece.instrument_id (get-my-profile lists the instruments).'
                    : 'No instrument of the observer with that id. get-my-profile lists the instruments.';
            }
            $gain = EquipmentGain::for($user, EquipmentGain::PLANNED_EYEPIECE, (int) $instrument->id, $locationId, null, [
                'focal_length' => $value['focal_length_mm'],
                'apparent_fov' => $value['apparent_field_deg'] ?? null,
            ]);
        } elseif ($key === 'eyepiece_id') {
            $gain = EquipmentGain::for($user, EquipmentGain::EYEPIECE, (int) $value, $locationId);
        } elseif ($key === 'instrument_id') {
            $gain = EquipmentGain::for($user, EquipmentGain::INSTRUMENT, (int) $value, $locationId, $compare);
        } else {
            $gain = EquipmentGain::for($user, EquipmentGain::PLANNED, 0, $locationId, $compare, [
                'binoculars'    => $key === 'planned_binoculars',
                'aperture'      => $value['aperture_mm'],
                'focal_length'  => $value['focal_length_mm'] ?? null,
                'magnification' => $value['magnification']   ?? null,
            ]);
        }
        if ($gain === null) {
            return 'No ' . str_replace('_id', '', $key) . ' of the observer with that id. get-my-profile lists the equipment.';
        }

        if ($compare !== null) {
            if (in_array($gain->kind, [EquipmentGain::EYEPIECE, EquipmentGain::PLANNED_EYEPIECE], true)) {
                return 'compare_instrument_ids is for a telescope or binoculars: an eyepiece is compared with the same telescope without it.';
            }
            $unknown = array_diff(array_map('intval', $compare), $gain->comparable()->pluck('id')->map(fn ($id) => (int) $id)->all());
            if ($unknown !== []) {
                return 'Not another active instrument of the observer: ' . implode(', ', $unknown) . '. get-my-profile lists the instruments.';
            }
        }

        return $gain;
    }

    /**
     * The page of DeepskyLog with the same calculation (at the standard
     * location, compared with all instruments).
     */
    private function url(EquipmentGain $gain, User $user): ?string
    {
        $planned = $gain->planned;

        return match ($gain->kind) {
            EquipmentGain::PLANNED => route('instrument.what-if', array_filter([
                'type' => $planned['binoculars'] ? 'binoculars' : 'telescope',
                // the page takes a telescope in inches when the observer uses them
                'aperture'      => $this->pageLength($planned['aperture'], $planned['binoculars'], $user),
                'focal_length'  => $this->pageLength($planned['focal_length'], $planned['binoculars'], $user),
                'magnification' => $planned['magnification'],
            ])),
            EquipmentGain::PLANNED_EYEPIECE => $gain->instrument->slug ? route('instrument.what-if-eyepiece', array_filter([
                'user'           => $user->slug,
                'instrument'     => $gain->instrument->slug,
                'focal_length'   => $planned['focal_length'],
                'apparent_field' => $planned['apparent_fov'],
            ])) : null,
            default => $gain->equipment->slug ? route($gain->kind . '.whats-new', [$user->slug, $gain->equipment->slug]) : null,
        };
    }

    private function pageLength(?float $mm, bool $binoculars, User $user): ?float
    {
        return $mm === null || $binoculars || ! $user->showInches ? $mm : round($mm / 25.4, 2);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'planned_telescope' => $schema->object([
                'aperture_mm'     => $schema->number()->min(10)->max(2000)->description('In millimetres (1 inch is 25.4 mm).')->required(),
                'focal_length_mm' => $schema->number()->min(50)->max(20000)->description('Aperture times the f-number; without it common magnifications are used instead of the observer\'s eyepieces.'),
            ])->description('A telescope the observer does not have, used with their eyepieces.'),
            'planned_binoculars' => $schema->object([
                'aperture_mm'   => $schema->number()->min(10)->max(2000)->description('In millimetres: 50 for 10x50.')->required(),
                'magnification' => $schema->integer()->min(1)->max(100)->description('10 for 10x50.'),
            ])->description('Binoculars the observer does not have.'),
            'planned_eyepiece' => $schema->object([
                'focal_length_mm'    => $schema->number()->min(1)->max(100)->required(),
                'apparent_field_deg' => $schema->number()->min(20)->max(130)->description('The apparent field of view.'),
                'instrument_id'      => $schema->integer()->description('The telescope it is for (default the standard telescope).'),
            ])->description('An eyepiece the observer does not have, added to all their eyepieces.'),
            'instrument_id'          => $schema->integer()->description('A telescope or binoculars the observer has.'),
            'eyepiece_id'            => $schema->integer()->description('An eyepiece the observer has, with their standard telescope.'),
            'compare_instrument_ids' => $schema->array()->items($schema->integer())->description('For a telescope or binoculars: only compare with these instruments of the observer (default all their other active ones). An empty list compares with nothing: everything the equipment shows.'),
            'location_id'            => $schema->integer()->description('One of the observer\'s active locations (default the standard location).'),
            'well_placed_month'      => $schema->integer()->min(1)->max(12)->description('Only list and count by type objects well placed in the dark hours of this month (1-12).'),
            'limit'                  => $schema->integer()->min(1)->max(McpSuggestions::MAX_LIMIT)->description('At most this many objects (default ' . McpSuggestions::DEFAULT_LIMIT . ').'),
        ];
    }
}

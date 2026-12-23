<?php

namespace App\Mcp\Support;

use App\Models\Location;
use App\Models\ObservingList;
use App\Models\User;
use App\Services\ObservingListTimes;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * What plan-observing-list (which shows the times of a list) and
 * save-observing-list-times (which saves them) share: the same answers give
 * the same times, with the limits of the panel on the list page
 * (App\Livewire\ObservingListTimesPanel).
 */
class McpListPlan
{
    /** the most names given per reason of the objects without a time */
    public const MAX_NAMES = 50;

    private const REASONS = [
        'never'   => 'not high enough in these hours',
        'time'    => 'no time left',
        'seen'    => 'already seen',
        'unknown' => 'no known position',
    ];

    public static function rules(): array
    {
        return [
            'id'                 => ['required', 'integer'],
            'night'              => ['nullable', 'date_format:Y-m-d'],
            'location_id'        => ['nullable', 'integer'],
            'from'               => ['nullable', 'required_with:until', 'date_format:H:i'],
            'until'              => ['nullable', 'required_with:from', 'date_format:H:i'],
            'min_altitude'       => ['nullable', 'integer', 'min:0', 'max:60'],
            'minutes_per_object' => ['nullable', 'integer', 'min:1', 'max:60'],
            'minutes_between'    => ['nullable', 'integer', 'min:0', 'max:30'],
            'skip_seen'          => ['nullable', 'boolean'],
        ];
    }

    /**
     * The location: the one asked for, else the one the list was planned for
     * when it is the observer's, else the standard location.
     */
    public static function location(User $user, ObservingList $list, mixed $id): ?Location
    {
        $location = $id
            ? McpData::location($user, $id)
            : (($list->planned_location_id ? McpData::location($user, $list->planned_location_id) : null) ?? McpData::location($user));

        return $location?->hasValidCoordinates() ? $location : null;
    }

    /**
     * The proposed times (ObservingListTimes::propose()), or why there are
     * none.
     */
    public static function propose(User $user, ObservingList $list, ?Location $location, array $answers): array|string
    {
        if ($location === null) {
            return ! empty($answers['location_id'])
                ? 'That location is not one of the observer\'s, or has no coordinates. get-my-profile lists their locations.'
                : 'The observer has no standard location with coordinates; pass location_id.';
        }
        $count = count(ObservingListTimes::names($list));
        if ($count === 0) {
            return 'The list is empty; add objects first.';
        }
        if ($count > ObservingListTimes::MAX_OBJECTS) {
            return "The list holds {$count} objects; at most " . ObservingListTimes::MAX_OBJECTS . ' can be planned at once.';
        }

        return ObservingListTimes::propose(
            $list,
            $location,
            $answers['night'] ?? McpData::tonight($location),
            $answers['from']  ?? null,
            $answers['until'] ?? null,
            (float) ($answers['min_altitude'] ?? ObservingListTimes::MIN_ALTITUDE),
            (int) ($answers['minutes_per_object'] ?? ObservingListTimes::MINUTES_PER_OBJECT),
            (int) ($answers['minutes_between'] ?? ObservingListTimes::MINUTES_BETWEEN),
            skip: ! empty($answers['skip_seen']) ? ObservingListTimes::seenObjects($user) : [],
        ) ?? 'It does not get dark during this night at this location; give the hours with from and until.';
    }

    /**
     * The proposal for the assistant, in local times.
     *
     * @return array<string, mixed>
     */
    public static function present(array $proposal, Location $location): array
    {
        $local  = fn (int $timestamp, string $format = 'H:i') => Carbon::createFromTimestamp($timestamp, $proposal['timezone'])->format($format);
        $missed = [];
        foreach (collect($proposal['missed'])->groupBy('reason') as $reason => $objects) {
            $missed[] = [
                'reason'  => self::REASONS[$reason] ?? $reason,
                'count'   => $objects->count(),
                'objects' => $objects->take(self::MAX_NAMES)->pluck('name')->all(),
            ];
        }

        return [
            'night'                => $proposal['night'],
            'location'             => McpData::plain($location->name),
            'timezone'             => $proposal['timezone'],
            'from'                 => $local($proposal['start'], 'Y-m-d H:i'),
            'until'                => $local($proposal['end'], 'Y-m-d H:i'),
            'objects_with_time'    => count($proposal['objects']),
            'objects_without_time' => count($proposal['missed']),
            'schedule'             => array_map(fn (array $object) => [
                'time'         => $local($object['at']),
                'name'         => $object['name'],
                'altitude_deg' => (int) round($object['altitude']),
                'high_enough'  => $local($object['from']) . '-' . $local($object['until']),
            ], $proposal['objects']),
            'without_time' => $missed,
        ];
    }

    public static function schema(JsonSchema $schema): array
    {
        return [
            'id'                 => $schema->integer()->description('The id of the list (from list-my-observing-lists).')->required(),
            'night'              => $schema->string()->format('date')->description('The evening of the night (Y-m-d); default tonight.'),
            'location_id'        => $schema->integer()->description('One of the observer\'s locations (default: the one the list was planned for, else the standard location).'),
            'from'               => $schema->string()->description('Start observing at this local time (H:i), with until; a time before noon is the morning after. Default: the dark hours.'),
            'until'              => $schema->string()->description('Stop observing at this local time (H:i).'),
            'min_altitude'       => $schema->integer()->min(0)->max(60)->description('Lowest altitude in degrees (default ' . ObservingListTimes::MIN_ALTITUDE . ').'),
            'minutes_per_object' => $schema->integer()->min(1)->max(60)->description('Minutes at each object (default ' . ObservingListTimes::MINUTES_PER_OBJECT . ').'),
            'minutes_between'    => $schema->integer()->min(0)->max(30)->description('Minutes to find the next object (default ' . ObservingListTimes::MINUTES_BETWEEN . ').'),
            'skip_seen'          => $schema->boolean()->description('Give no time to deep-sky objects the observer has already seen.'),
        ];
    }
}

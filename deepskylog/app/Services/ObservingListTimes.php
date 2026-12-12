<?php

namespace App\Services;

use App\Models\Location;
use App\Models\ObservingList;
use App\Models\ObservingListItem;
use App\Models\User;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The times of an observing list for one night: proposed for the hours the
 * observer chose (else the dark hours, NightWindow) at a location, with
 * NightPlanner, so each object is observed for $minutes while it stands at
 * least $minAltitude high, with $gap minutes to move to the next one. Saving them gives each item its time and window
 * (observing_list_items.planned_*), puts the items in that order and keeps
 * the night, time zone and location on the list; saveAsNew() saves them as
 * a new list instead. Objects without a position
 * (an unknown name, a comet without orbital elements), never high enough in
 * those hours or for which there is no time left get no time.
 *
 * The objects of other catalogs and lists (sources(), keys of ObjectSources)
 * can be planned together with those of the list, at most MAX_OBJECTS in
 * all; only saveAsNew() keeps them, and only the ones that got a time.
 */
class ObservingListTimes
{
    public const MIN_ALTITUDE = 20;

    public const MINUTES_PER_OBJECT = 10;

    /** The default minutes to move to the next object and find it. */
    public const MINUTES_BETWEEN = 0;

    /** The most objects planned at once, the list's and those of the other sources together. */
    public const MAX_OBJECTS = 10000;

    /** The most other catalogs and lists planned with the list. */
    public const MAX_SOURCES = 20;

    /**
     * The window of the night (Y-m-d, its evening) at the location: from and
     * until the local times (H:i) given, else the dark hours. Null when it
     * does not get dark and no hours are given.
     */
    public static function window(Location $location, string $night, ?string $from = null, ?string $until = null): ?NightWindow
    {
        $timezone = EphemerisDate::timezone($location);
        if ($from === null || $until === null) {
            return NightWindow::for((float) $location->latitude, (float) $location->longitude, $night, $timezone);
        }

        $start = self::moment($night, $from, $timezone);
        $end   = self::moment($night, $until, $timezone);
        if ($end <= $start) {
            $end += 86400;
        }

        return NightWindow::span((float) $location->latitude, (float) $location->longitude, $start, $end);
    }

    /**
     * The moment (timestamp) of a local time (H:i) in the night: a time
     * before noon is in the morning after the evening of $night.
     */
    public static function moment(string $night, string $time, string $timezone): int
    {
        $moment = Carbon::parse($night.' '.$time, $timezone);
        if ((int) substr($time, 0, 2) < 12) {
            $moment->addDay();
        }

        return $moment->getTimestamp();
    }

    /**
     * The proposed times: for each object with a time, in the order to
     * observe them, the moment, its window and its altitude then; the
     * objects without one with the reason ('unknown', 'never', 'time', or
     * 'seen' for those of $skip: names in lower case, as seenObjects()
     * gives them). Null when there is no window.
     *
     * @param  list<string>  $extraNames
     * @param  array<string, true>  $skip
     *
     * @return array{night: string, start: int, end: int, timezone: string, objects: list<array{name: string, at: int, from: int, until: int, altitude: float}>, missed: list<array{name: string, reason: string}>}|null
     */
    public static function propose(ObservingList $list, Location $location, string $night, ?string $from, ?string $until, float $minAltitude = self::MIN_ALTITUDE, int $minutes = self::MINUTES_PER_OBJECT, int $gap = self::MINUTES_BETWEEN, array $extraNames = [], array $skip = []): ?array
    {
        $window = self::window($location, $night, $from, $until);
        if ($window === null) {
            return null;
        }

        $names     = self::names($list, $extraNames);
        $middle    = Carbon::createFromTimestamp(intdiv($window->start + $window->end, 2), 'UTC');
        $positions = ListTargetPositions::at($names, (float) $location->latitude, (float) $location->longitude, $middle);

        $points = [];
        foreach ($names as $index => $name) {
            if (isset($positions[$name]) && ! isset($skip[mb_strtolower($name)])) {
                $points[$index] = $positions[$name];
            }
        }
        $planner    = new NightPlanner((float) $location->latitude, $minAltitude, $minutes + $gap, LocalHorizon::forLocation($location));
        $visibility = $planner->visibility($window, $points);
        $schedule   = $planner->schedule($window, $visibility, $points);

        $objects = [];
        foreach ($schedule['order'] as [$index, $at, [$start, $end]]) {
            $objects[] = [
                'name'     => $names[$index],
                'at'       => $at,
                'from'     => $start,
                'until'    => $end,
                'altitude' => $window->altitude($points[$index]['ra'], $points[$index]['dec'], $at),
            ];
        }

        $missed = [];
        $timed  = array_flip(array_column($schedule['order'], 0));
        foreach ($names as $index => $name) {
            if (! isset($timed[$index])) {
                $missed[] = ['name' => $name, 'reason' => match (true) {
                    isset($skip[mb_strtolower($name)]) => 'seen',
                    ! isset($points[$index])           => 'unknown',
                    $visibility[$index]['intervals'] === [] => 'never',
                    default                            => 'time',
                }];
            }
        }

        return [
            'night'    => $night,
            'start'    => $window->start,
            'end'      => $window->end,
            'timezone' => EphemerisDate::timezone($location),
            'objects'  => $objects,
            'missed'   => $missed,
        ];
    }

    /**
     * The names of the list's objects in its order, then those of
     * $extraNames the list does not hold (case-insensitive).
     *
     * @param  list<string>  $extraNames
     * @return list<string>
     */
    public static function names(ObservingList $list, array $extraNames = []): array
    {
        $names = [];
        foreach ($list->items()->orderBy('sort_order')->orderBy('id')->pluck('object_name') as $name) {
            $names[mb_strtolower((string) $name)] ??= (string) $name;
        }
        foreach ($extraNames as $name) {
            if (trim((string) $name) !== '') {
                $names[mb_strtolower((string) $name)] ??= (string) $name;
            }
        }

        return array_values($names);
    }

    /**
     * The deep-sky objects the observer has seen (not-seen observations left
     * out), by name in lower case: the $skip of propose().
     *
     * @return array<string, true>
     */
    public static function seenObjects(User $observer): array
    {
        return EquipmentGain::seenObjectNames($observer);
    }

    /**
     * The objects of other catalogs and lists (keys of ObjectSources: any
     * catalog, a list the viewer owns or subscribed to; other keys and the
     * list itself are left out) to plan with the list: their names, in the
     * order of the sources, and the labels of the sources.
     *
     * @param  list<string>  $keys
     * @return array{names: list<string>, labels: list<string>}
     */
    public static function sources(array $keys, ?User $viewer, ObservingList $list): array
    {
        $options = ObjectSources::options($viewer)->keyBy('key');
        $names   = [];
        $labels  = [];
        foreach (array_unique(array_map('strval', $keys)) as $key) {
            $source = $options->get($key);
            if ($source === null || $key === 'list:'.$list->id) {
                continue;
            }
            $labels[] = (string) $source['label'];
            foreach (ObjectSources::objects($source) as $object) {
                $names[] = (string) $object['object_name'];
            }
        }

        return ['names' => $names, 'labels' => $labels];
    }

    /**
     * Save the proposed times: the objects with a time first, in their
     * order, then the others in the order they had, without a time.
     */
    public static function save(ObservingList $list, Location $location, array $proposal): void
    {
        $moment = fn (int $timestamp) => Carbon::createFromTimestamp($timestamp, 'UTC')->format('Y-m-d H:i:s');
        $times  = [];
        foreach ($proposal['objects'] as $object) {
            $times[mb_strtolower($object['name'])] = $object;
        }

        DB::transaction(function () use ($list, $location, $proposal, $moment, $times) {
            $items = $list->items()->orderBy('sort_order')->orderBy('id')->get();
            $order = $items->sortBy(fn ($item) => isset($times[mb_strtolower((string) $item->object_name)])
                ? [0, $times[mb_strtolower((string) $item->object_name)]['at']]
                : [1, (int) $item->sort_order])->values();

            foreach ($order as $position => $item) {
                $time = $times[mb_strtolower((string) $item->object_name)] ?? null;
                DB::table('observing_list_items')->where('id', $item->id)->update([
                    'sort_order'    => $position + 1,
                    'planned_at'    => $time ? $moment($time['at']) : null,
                    'planned_from'  => $time ? $moment($time['from']) : null,
                    'planned_until' => $time ? $moment($time['until']) : null,
                    'updated_at'    => now(),
                ]);
            }

            $list->update([
                'planned_night'       => $proposal['night'],
                'planned_timezone'    => $proposal['timezone'],
                'planned_location_id' => $location->id,
            ]);
        });
    }

    /**
     * Save the list with the proposed times as a new list of the observer,
     * in the same order as save(); the list itself does not change.
     */
    public static function saveAsNew(User $owner, ObservingList $list, Location $location, array $proposal, ?string $name = null, array $sourceLabels = []): ObservingList
    {
        $times = [];
        foreach ($proposal['objects'] as $object) {
            $times[mb_strtolower($object['name'])] = $object;
        }
        $entries = $list->items()->orderBy('sort_order')->orderBy('id')->get(['object_name', 'item_description', 'sort_order'])
            ->map(fn ($item) => ['name' => (string) $item->object_name, 'note' => $item->item_description, 'sort' => (int) $item->sort_order]);
        // The objects of the other sources only when they got a time.
        $inList = $entries->mapWithKeys(fn (array $entry) => [mb_strtolower($entry['name']) => true]);
        foreach ($proposal['objects'] as $object) {
            if (! isset($inList[mb_strtolower($object['name'])])) {
                $entries->push(['name' => $object['name'], 'note' => null, 'sort' => PHP_INT_MAX]);
            }
        }
        $entries = $entries->sortBy(fn (array $entry) => isset($times[mb_strtolower($entry['name'])])
            ? [0, $times[mb_strtolower($entry['name'])]['at']]
            : [1, $entry['sort']])
            ->values();

        $details = [];
        foreach ($entries as $entry) {
            $time                    = $times[mb_strtolower($entry['name'])] ?? null;
            $details[$entry['name']] = ['note' => $entry['note']] + ($time ? ['at' => $time['at'], 'from' => $time['from'], 'until' => $time['until']] : []);
        }

        $listName = html_entity_decode((string) $list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $date     = Carbon::parse($proposal['night'])->locale(app()->getLocale())->isoFormat('LL');
        $description = $sourceLabels === []
            ? __('The objects of :list with their times for the night of :date.', ['list' => $listName, 'date' => $date])
            : __('The objects of :list with their times for the night of :date, and those of :sources that got a time.', [
                'list' => $listName, 'date' => $date, 'sources' => implode(', ', $sourceLabels),
            ]);

        return ObservingList::createWithObjects(
            $owner,
            trim((string) $name) ?: self::newListName($list, $proposal['night']),
            $entries->pluck('name')->all(),
            $description,
            false,
            $details,
            ['night' => $proposal['night'], 'timezone' => $proposal['timezone'], 'location_id' => $location->id],
        );
    }

    /**
     * The default name of a new list with the times of the night (Y-m-d).
     */
    public static function newListName(ObservingList $list, string $night): string
    {
        return __(':list, night of :date', [
            'list' => html_entity_decode((string) $list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'date' => Carbon::parse($night)->locale(app()->getLocale())->isoFormat('LL'),
        ]);
    }

    /**
     * Remove the times of all objects of the list, and its night.
     */
    public static function clear(ObservingList $list): void
    {
        DB::transaction(function () use ($list) {
            $list->items()->update(['planned_at' => null, 'planned_from' => null, 'planned_until' => null]);
            $list->update(['planned_night' => null, 'planned_timezone' => null, 'planned_location_id' => null]);
        });
    }

    /**
     * Give one object of the list a time (H:i) in the night of the list, or
     * none with null; the list gets the night (Y-m-d) and time zone when it
     * has none yet. The window of the object stays as it was.
     */
    public static function setTime(ObservingList $list, ObservingListItem $item, ?string $time, string $night, string $timezone): void
    {
        if ($time === null) {
            $item->update(['planned_at' => null, 'planned_from' => null, 'planned_until' => null]);

            return;
        }

        DB::transaction(function () use ($list, $item, $time, $night, $timezone) {
            if (! $list->planned_night) {
                $list->update(['planned_night' => $night, 'planned_timezone' => $list->planned_timezone ?: $timezone]);
            }
            $at = self::moment($list->planned_night->toDateString(), $time, $list->planned_timezone);
            $item->update(['planned_at' => Carbon::createFromTimestamp($at, 'UTC')]);
        });
    }
}

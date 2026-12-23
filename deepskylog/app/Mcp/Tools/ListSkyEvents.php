<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Models\Location;
use App\Models\NewsItem;
use App\Services\News\Eclipses;
use App\Services\News\EventTexts;
use App\Services\News\LocalCircumstances;
use App\Services\SkyCalendar;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The astronomical events of the news items (news:astronomical-events, about
 * 45 days ahead) seen from one of the observer's locations, as the sky
 * calendar has them. Finding all events takes about half a second per day of
 * the period, too slow for a request; only the eclipses are quick enough to
 * calculate here, for up to MAX_DAYS.
 */
#[Description('The events in the sky seen from one of the observer\'s locations: eclipses, conjunctions, occultations by the Moon, oppositions, greatest elongations, meteor showers, shadows on Jupiter and Saturn and bright comets, with the local times and whether each can be seen there (dates here are calendar dates, not evenings), and the novae and supernovae that are bright now. Eclipses are known up to three years ahead, the other events about 45 days (see other_events_known_until). For the moons and Great Red Spot of Jupiter in one night use get-solar-system-object.')]
#[IsReadOnly]
class ListSkyEvents extends Tool
{
    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 1100;

    private const ECLIPSES = ['solar_eclipse', 'lunar_eclipse'];

    /** The contacts of a lunar eclipse (Eclipses) in words. */
    private const CONTACTS = [
        'p1' => 'penumbral eclipse begins', 'u1' => 'partial eclipse begins', 'u2' => 'total eclipse begins', 'max' => 'greatest eclipse',
        'u3' => 'total eclipse ends', 'u4' => 'partial eclipse ends', 'p4' => 'penumbral eclipse ends',
    ];

    private const TRANSIENTS = ['supernova', 'nova'];

    private const KINDS = [
        'solar_eclipse', 'lunar_eclipse', 'planet_conjunction', 'moon_conjunction', 'deepsky_conjunction', 'moon_deepsky_conjunction',
        'star_conjunction', 'lunar_occultation', 'opposition', 'greatest_elongation', 'meteor_shower', 'comet', 'double_shadow_transit', 'titan_shadow_transit',
    ];

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'from'        => ['nullable', 'date_format:Y-m-d'],
            'until'       => ['nullable', 'date_format:Y-m-d'],
            'kinds'       => ['nullable', 'array'],
            'kinds.*'     => ['string', 'in:' . implode(',', self::KINDS)],
            'location_id' => ['nullable', 'integer'],
            'not_visible' => ['nullable', 'boolean'],
        ]);
        $location = McpData::location($request->user(), $validated['location_id'] ?? null);
        if ($location === null || ! $location->hasValidCoordinates()) {
            return Response::error(match (true) {
                $location !== null               => 'The location has no valid coordinates.',
                isset($validated['location_id']) => 'That location is not one of the observer\'s. get-my-profile lists their locations.',
                default                          => 'The observer has no standard location; pass location_id.',
            });
        }

        $timezone = EphemerisDate::timezone($location);
        $from     = Carbon::parse($validated['from'] ?? now($timezone)->toDateString(), $timezone)->startOfDay();
        $until    = isset($validated['until']) ? Carbon::parse($validated['until'], $timezone) : $from->copy()->addDays(self::DEFAULT_DAYS);
        $until    = $until->endOfDay();
        if ($until < $from) {
            return Response::error('until is before from.');
        }
        if ($from->diffInDays($until) > self::MAX_DAYS + 1) {
            return Response::error('The period is too long: at most ' . self::MAX_DAYS . ' days.');
        }

        $kinds  = $validated['kinds'] ?? self::KINDS;
        $hidden = 0;
        $events = [];
        foreach ($this->items($kinds, $from, $until) as $item) {
            $event = $this->event($item, $location, $timezone);
            if (! $event['visible_here'] && ! ($validated['not_visible'] ?? false)) {
                $hidden++;

                continue;
            }
            $events[] = $event;
        }

        // Up to the last event found: the period news:astronomical-events looked at is not stored.
        $known = NewsItem::whereIn('kind', array_diff(self::KINDS, self::ECLIPSES))->max('event_at');

        return Response::structured([
            'location'                 => McpData::plain($location->name),
            'timezone'                 => $timezone,
            'from'                     => $from->toDateString(),
            'until'                    => $until->toDateString(),
            'other_events_known_until' => $known !== null ? Carbon::parse($known, 'UTC')->setTimezone($timezone)->toDateString() : null,
            'count'                    => count($events),
            'left_out_not_visible'     => $hidden,
            'events'                   => $events,
            'bright_now'               => NewsItem::current()->whereIn('kind', self::TRANSIENTS)->orderByDesc('event_at')->get()->map(fn (NewsItem $item) => [
                'kind'    => $item->kind,
                'title'   => EventTexts::title($item, $location),
                'summary' => EventTexts::summary($item, $location),
                'url'     => route('news.show', $item),
            ])->all(),
        ]);
    }

    /**
     * The stored events of the period, with the eclipses that are not stored
     * yet; an event an administrator hid stays hidden.
     *
     * @param  list<string>  $kinds
     * @return Collection<int, NewsItem>
     */
    private function items(array $kinds, Carbon $from, Carbon $until): Collection
    {
        $stored = NewsItem::query()->whereIn('kind', $kinds)
            ->whereBetween('event_at', [$from->copy()->utc(), $until->copy()->utc()])
            ->get();

        $eclipses = [];
        if (array_intersect(self::ECLIPSES, $kinds) !== []) {
            $keys = $stored->pluck('event_key')->flip();
            foreach (Eclipses::between($from->getTimestamp(), $until->getTimestamp()) as $eclipse) {
                // the key of AstronomicalEvents::between()
                $key = $eclipse['kind'] . ':' . gmdate('Y-m-d', $eclipse['at']);
                if (in_array($eclipse['kind'], $kinds, true) && ! $keys->has($key)) {
                    $eclipses[] = new NewsItem([
                        'kind' => $eclipse['kind'], 'event_key' => $key, 'event_at' => Carbon::createFromTimestamp($eclipse['at'], 'UTC'), 'data' => $eclipse['data'],
                    ]);
                }
            }
        }

        return $stored->where('hidden', false)->concat($eclipses)->sortBy(fn (NewsItem $item) => $item->event_at->getTimestamp())->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function event(NewsItem $item, Location $location, string $timezone): array
    {
        $when  = SkyCalendar::newsMoments($item, $location);
        $local = LocalCircumstances::for($item, $location);
        $time  = fn (?int $at) => $at === null ? null : Carbon::createFromTimestamp($at, $timezone)->format('Y-m-d H:i');

        // the kinds that last a day are always in the calendar: seen when high enough in a dark sky
        $visible = match ($item->kind) {
            'opposition'          => ($local['altitude'] ?? 0)             > 0,
            'greatest_elongation' => ($local['twilight']['altitude'] ?? 0) > 0,
            'comet'               => ($local['best'] ?? null) !== null,
            'lunar_eclipse'       => $when                    !== null && $this->moonUpInEclipse($local['altitudes'] ?? []),
            default               => $when                    !== null,
        };

        $eclipse     = $local['eclipse']     ?? null;
        $occultation = $local['occultation'] ?? null;
        $contact     = fn (?array $contact) => $contact === null ? null : [
            'at'            => Carbon::createFromTimestamp($contact['at'], $timezone)->format('Y-m-d H:i:s'),
            'limb'          => $contact['limb'],
            'moon_altitude' => $contact['moon_altitude'],
            'sun_altitude'  => $contact['sun_altitude'],
        ];

        return array_filter([
            'kind'         => $item->kind,
            'title'        => EventTexts::title($item, $location),
            'summary'      => EventTexts::summary($item, $location),
            'visible_here' => $visible,
            'date'         => is_string($when) ? $when : $item->event_at->copy()->setTimezone($timezone)->toDateString(),
            'from'         => is_array($when) ? $time($when[0]) : null,
            'until'        => is_array($when) ? $time($when[1]) : null,
            'here'         => array_filter([
                'eclipse_type'            => $eclipse['type'] ?? null,
                'maximum'                 => $time($eclipse['max'] ?? null),
                'magnitude'               => $eclipse['magnitude'] ?? null,
                'obscured_percent'        => isset($eclipse['obscuration']) ? (int) round(100 * $eclipse['obscuration']) : null,
                'sun_altitude_at_maximum' => $eclipse['altitude'] ?? null,
                'phases'                  => $item->kind === 'lunar_eclipse' ? $this->phases($item->data['contacts'] ?? [], $local['altitudes'] ?? [], $time) : null,
                'best_time'               => $time($local['best']['at'] ?? $local['twilight']['at'] ?? null),
                'altitude'                => $local['best']['altitude']   ?? $local['twilight']['altitude'] ?? $local['altitude'] ?? null,
                'separation_degrees'      => $local['best']['separation'] ?? null,
                'disappears'              => $contact($occultation['disappears'] ?? null),
                'reappears'               => $contact($occultation['reappears'] ?? null),
                'moon_covers_it'          => match (true) {
                    $item->kind === 'lunar_occultation' => $occultation !== null,
                    isset($occultation['begin'])        => (bool) $occultation['visible'],
                    default                             => null,
                },
            ], fn ($value) => $value !== null) ?: null,
            // the page of an item opens once it is published, a week before the event
            'url' => $item->exists && $item->published_at !== null && $item->published_at <= now() ? route('news.show', $item) : null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Whether the Moon is up at a contact of the part of the eclipse worth
     * seeing: that in the umbra, or the penumbral eclipse when it has none.
     *
     * @param  array<string, float|null>  $altitudes
     */
    private function moonUpInEclipse(array $altitudes): bool
    {
        if (($altitudes['u1'] ?? null) !== null) {
            unset($altitudes['p1'], $altitudes['p4']);
        }

        return array_filter($altitudes, fn (?float $altitude) => $altitude !== null && $altitude > 0) !== [];
    }

    /**
     * @param  array<string, int|null>  $contacts
     * @param  array<string, float|null>  $altitudes
     * @return list<array{phase: string, time: ?string, moon_altitude: ?float}>
     */
    private function phases(array $contacts, array $altitudes, callable $time): array
    {
        $phases = [];
        foreach (self::CONTACTS as $contact => $phase) {
            if (($contacts[$contact] ?? null) !== null) {
                $phases[] = ['phase' => $phase, 'time' => $time((int) $contacts[$contact]), 'moon_altitude' => $altitudes[$contact] ?? null];
            }
        }

        return $phases;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'from'        => $schema->string()->format('date')->description('First day (Y-m-d); default today.'),
            'until'       => $schema->string()->format('date')->description('Last day (Y-m-d); default ' . self::DEFAULT_DAYS . ' days after from. At most ' . self::MAX_DAYS . ' days, useful for eclipses.'),
            'kinds'       => $schema->array()->items($schema->string()->enum(self::KINDS))->description('Only these kinds (default all).'),
            'location_id' => $schema->integer()->description('One of the observer\'s locations (default: the standard location).'),
            'not_visible' => $schema->boolean()->description('Also give the events that cannot be seen from the location (default: only their number).'),
        ];
    }
}

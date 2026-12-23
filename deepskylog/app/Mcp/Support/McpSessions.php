<?php

namespace App\Mcp\Support;

use App\Models\Location;
use App\Models\Observation;
use App\Models\ObservationSession;
use App\Models\User;
use App\Services\Weather\NightWeather;
use App\Support\EphemerisDate;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;

/**
 * What the session tools share (ListMySessions, CreateSession,
 * UpdateSession). A session holds the observations of its observer and
 * co-observers of its dates (SessionObservationLinker), so nothing links an
 * observation by hand.
 */
class McpSessions
{
    /** The nights of one session, at most. */
    public const MAX_NIGHTS = 31;

    private const TEXTS = ['weather', 'equipment', 'comments'];

    /**
     * The validation rules of the fields a session is made of and changed with.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'until'       => ['nullable', 'date_format:Y-m-d'],
            'start_time'  => ['nullable', 'required_with:end_time', 'date_format:H:i'],
            'end_time'    => ['nullable', 'required_with:start_time', 'date_format:H:i'],
            'location_id' => ['nullable', 'integer'],
            'weather'     => ['nullable', 'string', 'max:5000'],
            'equipment'   => ['nullable', 'string', 'max:5000'],
            'comments'    => ['nullable', 'string', 'max:20000'],
            'another_ok'  => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'name'        => $schema->string()->description('The title of the session ("Clear night in the Ardennes").'),
            'night'       => $schema->string()->format('date')->description('The evening of the (first) night (Y-m-d).'),
            'until'       => $schema->string()->format('date')->description('The evening of the last night, for a session of several nights (Y-m-d; at most ' . self::MAX_NIGHTS . ' nights).'),
            'start_time'  => $schema->string()->description('When it began, only if the observer said so: local time (H:i); before 12:00 is the morning after. Needs end_time.'),
            'end_time'    => $schema->string()->description('When it ended: local time (H:i); before 12:00 is the morning after the last evening. Needs start_time.'),
            'location_id' => $schema->integer()->description('One of the observer\'s locations (get-my-profile).'),
            'weather'     => $schema->string()->description('What the observer wrote about the weather (plain text). Leave it out when they said nothing: the page then shows the measured weather of that night by itself.'),
            'equipment'   => $schema->string()->description('The equipment they used, in their words (plain text).'),
            'comments'    => $schema->string()->description('Their story of the night, in their own words (plain text; blank lines separate paragraphs). Not the descriptions of the objects: those belong in the observations.'),
            'another_ok'  => $schema->boolean()->description('Save it although the observer already has a session in one of these nights, only after they confirmed they want another.'),
        ];
    }

    public static function find(User $user, int $id): ?ObservationSession
    {
        return ObservationSession::query()->where('observerid', $user->username)->find($id);
    }

    /**
     * The begin and end to store (local time at the location), or the error.
     * Without times the whole of the evenings and the morning after the last
     * one, as the form has it. The observations are linked by their UT date:
     * when the times would leave out a part of the night for that reason
     * (America, or a start after midnight in Europe), the dates are stored
     * without them.
     *
     * @return array{begin: string, end: string, without_times: bool}|string
     */
    public static function dates(string $night, ?string $until, ?string $startTime, ?string $endTime, ?Location $location): array|string
    {
        $until ??= $night;
        if ($until < $night) {
            return 'until lies before night.';
        }
        if (Carbon::parse($night)->diffInDays(Carbon::parse($until)) >= self::MAX_NIGHTS) {
            return 'A session has at most ' . self::MAX_NIGHTS . ' nights.';
        }
        $dates = [
            'begin'         => $night . ' 00:00:00',
            'end'           => Carbon::parse($until)->addDay()->toDateString() . ' 23:59:59',
            'without_times' => false,
        ];
        if ($startTime === null || $endTime === null) {
            return $dates;
        }

        $timezone = EphemerisDate::timezone($location);
        $moment   = fn (string $evening, string $time) => Carbon::parse($evening . ' ' . $time, $timezone)->addDays($time < '12:00' ? 1 : 0);
        $begin    = $moment($night, $startTime);
        $end      = $moment($until, $endTime);
        if ($end->lte($begin)) {
            return 'The session ends before it begins: times before 12:00 are the morning after.';
        }
        if ($begin->copy()->utc()->toDateString() < $begin->toDateString() || $end->copy()->utc()->toDateString() > $end->toDateString()) {
            return ['without_times' => true] + $dates;
        }

        return ['begin' => $begin->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s'), 'without_times' => false];
    }

    /**
     * The other sessions of the observer in one of the nights of a session
     * (saved or not).
     *
     * @return list<array{id: int, name: string}>
     */
    public static function sameNights(ObservationSession $session): array
    {
        $nights = array_column(NightWeather::sessionNights($session), 'night');
        if ($nights === []) {
            return [];
        }

        return ObservationSession::query()
            ->where('observerid', $session->observerid)
            ->when($session->id, fn ($q) => $q->where('id', '!=', $session->id))
            ->where('begindate', '<', Carbon::parse(end($nights))->addDays(2)->toDateString())
            ->where('enddate', '>=', $nights[0])
            ->get()
            ->filter(fn (ObservationSession $other) => array_intersect($nights, array_column(NightWeather::sessionNights($other), 'night')) !== [])
            ->map(fn (ObservationSession $other) => ['id' => (int) $other->id, 'name' => McpData::plain($other->name)])
            ->values()->all();
    }

    public static function sameNightsError(array $others): string
    {
        return 'The observer already has a session in these nights: ' . implode(', ', array_map(fn (array $other) => "\"{$other['name']}\" (id {$other['id']})", $others))
            . '. Change that one with update-session, or pass another_ok after the observer confirmed they want another.';
    }

    /**
     * A session as the tools give it.
     *
     * @return array<string, mixed>
     */
    public static function row(ObservationSession $session, User $user, ?int $observations = null, bool $full = false): array
    {
        $nights   = array_column(NightWeather::sessionNights($session), 'night');
        $location = NightWeather::sessionLocation($session);
        $row      = [
            'id'              => (int) $session->id,
            'name'            => McpData::plain($session->name),
            'url'             => route('session.show', [$user->slug, $session->slug ?: $session->id]),
            'draft'           => (int) $session->active === 1 ? null : true,
            'night'           => $nights[0] ?? null,
            'until'           => count($nights) > 1 ? end($nights) : null,
            'begin'           => self::hasTimes($session) ? $session->begindate->format('Y-m-d H:i') : null,
            'end'             => self::hasTimes($session) ? $session->enddate?->format('Y-m-d H:i') : null,
            'location'        => $location ? McpData::plain($location->name) : null,
            'other_observers' => array_values(array_diff(array_unique($session->otherObservers()), [$session->observerid])) ?: null,
            'observations'    => $observations,
        ];
        foreach (self::TEXTS as $field) {
            $row[$field] = McpData::text($session->{$field}, $full ? null : 200) ?: null;
        }

        return array_filter($row, fn ($value) => $value !== null);
    }

    /** Whether the session has times of its own, not only dates (00:00:00 to 23:59:59). */
    public static function hasTimes(ObservationSession $session): bool
    {
        return $session->begindate !== null
            && ! ($session->begindate->format('H:i:s') === '00:00:00' && in_array($session->enddate?->format('H:i:s'), [null, '00:00:00', '23:59:59'], true));
    }

    /**
     * The observer's own observations in the session, by date and time, and
     * how many of others are in it.
     *
     * @return array{own: \Illuminate\Support\Collection<int, Observation>, others: int}
     */
    public static function observations(ObservationSession $session): array
    {
        $ids = DB::table('sessionObservations')->where('sessionid', $session->id)->pluck('observationid');
        $own = Observation::query()->whereIn('id', $ids)->where('observer_username', $session->observerid)
            ->orderBy('observed_on')->orderByRaw('observed_time IS NULL')->orderBy('observed_time')->orderBy('id')
            ->get();

        return ['own' => $own, 'others' => Observation::query()->whereIn('id', $ids)->where('observer_username', '!=', $session->observerid)->count()];
    }

    /**
     * What a saved session holds, and what the observer should know about it.
     *
     * @return array<string, mixed>
     */
    public static function saved(ObservationSession $session, User $user, bool $withoutTimes): array
    {
        $observations = self::observations($session);
        $nights       = array_column(NightWeather::sessionNights($session), 'night');
        $locations    = Location::query()->whereIn('id', $observations['own']->pluck('location_id')->filter()->unique())->get()->keyBy('id');
        $outside      = $observations['own']->filter(function (Observation $observation) use ($nights, $locations) {
            $of = McpObservations::nightOf($observation, $locations[$observation->location_id] ?? null);

            // without a time only the date is known: the morning may be meant
            return $of['time'] !== null && ! in_array($of['night'], $nights, true);
        })->count();
        $elsewhere = $observations['own']->filter(fn (Observation $observation) => $observation->location_id && (int) $observation->location_id !== (int) $session->locationid)->count();

        $warnings = array_values(array_filter([
            $withoutTimes ? 'The times were left out: DeepskyLog links observations by their UT date, and with these times it would miss a part of the night.' : null,
            $outside   > 0 ? "{$outside} observation(s) of the evening before or after are in the session too, as DeepskyLog links observations by date." : null,
            $elsewhere > 0 ? "{$elsewhere} observation(s) in the session were made from another location than the session's." : null,
            $observations['own']->isEmpty() ? 'There are no observations of these nights yet. Those logged later join the session by themselves.' : null,
        ]));

        return self::row($session, $user, $observations['own']->count(), true)
            + array_filter(['observations_of_others' => $observations['others'], 'warnings' => $warnings]);
    }
}

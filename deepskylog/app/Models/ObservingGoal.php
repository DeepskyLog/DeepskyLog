<?php

namespace App\Models;

use App\Services\ObjectSources;
use App\Services\SolarSystemSources;
use App\Traits\ClearsResponseCache;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A personal observing goal: see (or draw) target_count objects of a catalog,
 * an observing list or a kind of solar system objects (solar_system, a kind of
 * SolarSystemSources: planets, lunar features, ...) between starts_on and ends_on, all of them when
 * target_count is null ("every Messier in one season"). With new_only, only
 * objects the observer had not seen (drawn) before starts_on count. With an
 * instrument_id, only the observations with that instrument count, also for
 * new_only ("every Messier with my binoculars"); only the observer's own
 * goals have one, not those of a challenge or the beginner path. The
 * progress is counted from the observations, so it follows every edit; it
 * is shown on the observer page and, for public goals, in the blog. A goal
 * with a challenge_id is an observer's part in an ObservingChallenge: it
 * follows the challenge and is removed by leaving it. A goal with
 * beginner_path is the observer's beginner path (App\Services\BeginnerPath).
 */
class ObservingGoal extends Model
{
    use ClearsResponseCache;

    /** The goals an observer may have. */
    public const MAX_PER_USER = 20;

    /** The goals shown on the home page. */
    public const HOMEPAGE = 5;

    /** The longest period of a goal, in years. */
    public const MAX_YEARS = 10;

    protected $fillable = [
        'user_id', 'challenge_id', 'beginner_path', 'name', 'catalog', 'solar_system', 'observing_list_id', 'instrument_id', 'source_label', 'target_count',
        'mode', 'new_only', 'starts_on', 'ends_on', 'public',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'new_only' => 'boolean',
        'public' => 'boolean',
        'beginner_path' => 'boolean',
        'target_count' => 'integer',
        'instrument_id' => 'integer',
    ];

    private ?array $progress = null;

    /** @var Collection<string, string>|null */
    private ?Collection $firstDates = null;

    /** @var Collection<int, string>|null */
    private ?Collection $sourceObjects = null;

    /** @var Collection<int, string>|null */
    private ?Collection $countable = null;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function observingList(): BelongsTo
    {
        return $this->belongsTo(ObservingList::class);
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * The name of the instrument the goal is for, null for any instrument
     * (and for an instrument that was deleted).
     */
    public function instrumentName(): ?string
    {
        $name = $this->instrument_id !== null ? $this->instrument?->name : null;

        return $name !== null ? html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(ObservingChallenge::class, 'challenge_id');
    }

    /**
     * Use these names as the objects of the source, so the goals of all
     * participants of a challenge read the source once.
     *
     * @param  Collection<int, string>  $names
     */
    public function useSourceObjects(Collection $names): static
    {
        $this->sourceObjects = $names;

        return $this;
    }

    public function drawings(): bool
    {
        return $this->mode === 'drawn';
    }

    /**
     * The source of ObjectSources the goal counts the objects of, null when
     * its observing list was deleted.
     */
    public function source(): ?array
    {
        if ($this->catalog !== null) {
            return ['key' => 'catalog:' . mb_strtolower($this->catalog), 'type' => 'catalog', 'catalog' => $this->catalog];
        }

        if ($this->solar_system !== null) {
            return SolarSystemSources::source($this->solar_system);
        }

        return $this->observing_list_id !== null
            ? ['key' => 'list:' . $this->observing_list_id, 'type' => 'list', 'list_id' => (int) $this->observing_list_id]
            : null;
    }

    /**
     * The name of the catalog, observing list or kind of solar system
     * objects, the last in the reader's language.
     */
    public function sourceLabel(): string
    {
        return $this->solar_system !== null
            ? ($this->source()['label'] ?? (string) $this->source_label)
            : html_entity_decode((string) $this->source_label, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * The name of the goal: the one the observer gave, else one made from
     * the target and the source.
     */
    public function title(): string
    {
        if (trim((string) $this->name) !== '') {
            return (string) $this->name;
        }

        $source = $this->sourceLabel();
        $title  = match (true) {
            $this->solar_system !== null && $this->drawings() => __('Draw :objects', ['objects' => SolarSystemSources::phrase($this->solar_system, $this->target_count)]),
            $this->solar_system !== null => __('See :objects', ['objects' => SolarSystemSources::phrase($this->solar_system, $this->target_count)]),
            $this->target_count === null && $this->drawings() => __('Draw all objects of :source', ['source' => $source]),
            $this->target_count === null => __('See all objects of :source', ['source' => $source]),
            $this->drawings() => __('Draw :count objects of :source', ['count' => $this->target_count, 'source' => $source]),
            default => __('See :count objects of :source', ['count' => $this->target_count, 'source' => $source]),
        };

        // Dutch and German start with the objects ("alle planeten zien")
        $title = Str::ucfirst($title);

        return $this->new_only ? $title . ' ' . __('(new objects only)') : $title;
    }

    /**
     * How far the observer got: 'count' objects of 'target' (the objects of
     * the source that count, 'total', when the goal is all of them or more
     * than the source has; not for the comets and asteroids, of which there
     * can be more later), the date the target was reached, and the status:
     * 'reached', 'upcoming', 'active' or 'ended' (not reached in time).
     *
     * @return array{count: int, target: int, total: int, reached_on: ?Carbon, status: string, days_left: int}
     */
    public function progress(): array
    {
        if ($this->progress !== null) {
            return $this->progress;
        }

        $firstDates = $this->firstObservationDates();
        $total      = $this->countableObjects()->count();
        $target     = $this->target_count !== null && SolarSystemSources::grows($this->solar_system)
            ? $this->target_count
            : min($this->target_count ?? $total, $total);
        $count      = $firstDates->count();
        $reachedOn  = $target > 0 && $count >= $target ? Carbon::parse($firstDates->sort()->values()->get($target - 1)) : null;
        $today      = Carbon::today();

        $status = match (true) {
            $reachedOn !== null => 'reached',
            $this->starts_on->gt($today) => 'upcoming',
            $this->ends_on->lt($today) => 'ended',
            default => 'active',
        };

        return $this->progress = [
            'count' => $count,
            'target' => $target,
            'total' => $total,
            'reached_on' => $reachedOn,
            'status' => $status,
            'days_left' => $status === 'active' ? (int) $today->diffInDays($this->ends_on) + 1 : 0,
        ];
    }

    /**
     * The canonical names of the objects of the source, without those seen
     * (drawn) before the period for a goal of new objects only.
     *
     * @return Collection<int, string>
     */
    public function countableObjects(): Collection
    {
        return $this->countable ??= $this->findCountableObjects();
    }

    private function findCountableObjects(): Collection
    {
        $source = $this->source();
        if ($source === null) {
            return collect();
        }

        $names = $this->sourceObjects ?? ObjectSources::objects($source)->pluck('object_name')->filter()->unique()->values();
        if (! $this->new_only || $names->isEmpty()) {
            return $names;
        }

        $before = $names->chunk(1000)->flatMap(fn (Collection $chunk) => $this->observations($chunk)
            ->where('observations.observed_on', '<', $this->starts_on->toDateString())
            ->distinct()
            ->pluck('observations.target_name')
            ->map(fn ($name) => mb_strtolower((string) $name)))
            ->flip();

        return $names->reject(fn (string $name) => $before->has(mb_strtolower($name)))->values();
    }

    /**
     * The date each countable object was first seen (drawn) in the period,
     * by object name in lower case.
     *
     * @return Collection<string, string>
     */
    public function firstObservationDates(): Collection
    {
        if ($this->firstDates !== null) {
            return $this->firstDates;
        }

        $names = $this->countableObjects();

        return $this->firstDates = $names->chunk(1000)->flatMap(fn (Collection $chunk) => $this->observations($chunk)
            ->whereBetween('observations.observed_on', [$this->starts_on->toDateString(), $this->ends_on->toDateString()])
            ->groupBy('observations.target_name')
            ->selectRaw('observations.target_name, MIN(observations.observed_on) AS first_on')
            ->pluck('first_on', 'observations.target_name')
            ->mapWithKeys(fn ($date, $name) => [mb_strtolower((string) $name) => Carbon::parse($date)->toDateString()]));
    }

    /**
     * The observations of the observer in which one of these objects was seen
     * (and drawn, for a goal of drawings), with the instrument of the goal
     * when it has one. A catalog holds deep-sky objects, an observing list
     * also planets, comets and lunar features.
     */
    private function observations(Collection $names): \Illuminate\Database\Query\Builder
    {
        return DB::table('observations')
            ->leftJoin('deepsky_observation_details as details', 'details.observation_id', '=', 'observations.id')
            ->where('observations.observer_username', $this->loadMissing('user')->user->username)
            ->when($this->catalog !== null, fn ($query) => $query->where('observations.target_type', Observation::TYPE_DEEPSKY))
            ->when($this->solar_system !== null, fn ($query) => $query->where('observations.target_type', '!=', Observation::TYPE_DEEPSKY))
            ->where(fn ($query) => $query->whereNull('details.visibility')
                ->orWhere('details.visibility', '!=', Observation::VISIBILITY_NOT_SEEN))
            ->when($this->drawings(), fn ($query) => $query->where('observations.has_drawing', true))
            ->when($this->instrument_id !== null, fn ($query) => $query->where('observations.instrument_id', $this->instrument_id))
            ->whereIn('observations.target_name', $names->values()->all());
    }

    /**
     * The goals of an observer the viewer may see: all for the observer, the
     * public ones for everybody else. Running goals first, then the coming
     * ones, then the ones that ended, newest first.
     *
     * @return Collection<int, self>
     */
    public static function shownFor(User $observer, ?User $viewer, bool $publicOnly = false): Collection
    {
        $goals = self::query()
            ->where('user_id', $observer->id)
            ->when($publicOnly || ! $viewer?->is($observer), fn ($query) => $query->where('public', true))
            // The goals of a hidden challenge are hidden with it
            ->where(fn ($query) => $query->whereNull('challenge_id')->orWhereHas('challenge', fn ($challenge) => $challenge->where('hidden', false)))
            ->with(['observingList:id,slug', 'challenge:id,slug', 'instrument'])
            ->orderByDesc('ends_on')
            ->orderByDesc('id')
            ->get()
            ->each(fn (self $goal) => $goal->setRelation('user', $observer));

        $order = ['active' => 0, 'upcoming' => 1, 'reached' => 2, 'ended' => 3];

        return $goals->sortBy(fn (self $goal) => $order[$goal->progress()['status']])->values();
    }

    /**
     * The observer's own goals for the home page: those whose period has not
     * ended, running ones first, then the reached ones, then the coming ones.
     * The goals of a challenge and the beginner path have boxes of their own.
     *
     * @return Collection<int, self>
     */
    public static function forHomePage(User $user): Collection
    {
        $order = ['active' => 0, 'reached' => 1, 'upcoming' => 2];

        return self::query()
            ->where('user_id', $user->id)
            ->whereNull('challenge_id')
            ->where('beginner_path', false)
            ->whereDate('ends_on', '>=', Carbon::today())
            ->with(['observingList:id,slug', 'instrument'])
            ->orderBy('ends_on')
            ->orderBy('id')
            ->get()
            ->each(fn (self $goal) => $goal->setRelation('user', $user))
            ->filter(fn (self $goal) => isset($order[$goal->progress()['status']]))
            ->sortBy(fn (self $goal) => $order[$goal->progress()['status']])
            ->take(self::HOMEPAGE)
            ->values();
    }
}

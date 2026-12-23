<?php

namespace App\Livewire;

use App\Models\Instrument;
use App\Models\ObservingGoal;
use App\Models\User;
use App\Services\ChallengeStandings;
use App\Services\ObjectSources;
use App\Services\SolarSystemSources;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Component;

/**
 * The observing goals on the observer page, with their progress. The
 * observer adds, edits and removes their own goals here; everybody else sees
 * the public ones.
 */
class ObservingGoals extends Component
{
    public int $observerId;

    public bool $showForm = false;

    #[\Livewire\Attributes\Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $source = 'catalog:m';

    /** The number of objects, empty for all objects of the source. */
    public string $target = '';

    /** The instrument the objects have to be seen with, empty for any instrument. */
    public $instrumentId = null;

    public string $mode = 'observed';

    public bool $newOnly = false;

    public string $startsOn = '';

    public string $endsOn = '';

    public bool $public = true;

    public function mount(User $observer): void
    {
        $this->observerId = $observer->id;
    }

    private function observer(): User
    {
        return User::findOrFail($this->observerId);
    }

    private function authorizeOwner(): User
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->id === $this->observerId, 403);

        return $user;
    }

    public function create(): void
    {
        $this->authorizeOwner();
        $this->resetForm();
        $this->period('year');
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        // A goal of a challenge follows the challenge
        $goal = ObservingGoal::where('user_id', $this->authorizeOwner()->id)->whereNull('challenge_id')->findOrFail($id);

        $this->resetValidation();
        $this->editingId = $goal->id;
        $this->name      = (string) $goal->name;
        $this->source    = $goal->source()['key'] ?? '';
        $this->target    = $goal->target_count === null ? '' : (string) $goal->target_count;
        $this->instrumentId = $goal->instrument?->id; // null when it was deleted, as the form then shows
        $this->mode      = $goal->mode;
        $this->newOnly   = $goal->new_only;
        $this->startsOn  = $goal->starts_on->toDateString();
        $this->endsOn    = $goal->ends_on->toDateString();
        $this->public    = $goal->public;
        $this->showForm  = true;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    /**
     * Fill in the period: this year, next year or the coming twelve months.
     */
    public function period(string $period): void
    {
        $today = Carbon::today();
        [$start, $end] = match ($period) {
            'next_year' => [$today->copy()->addYear()->startOfYear(), $today->copy()->addYear()->endOfYear()],
            'twelve_months' => [$today->copy(), $today->copy()->addYear()->subDay()],
            default => [$today->copy()->startOfYear(), $today->copy()->endOfYear()],
        };
        $this->startsOn = $start->toDateString();
        $this->endsOn   = $end->toDateString();
    }

    public function save(): void
    {
        $user = $this->authorizeOwner();
        $goal = $this->editingId !== null ? ObservingGoal::where('user_id', $user->id)->whereNull('challenge_id')->findOrFail($this->editingId) : null;

        $source = SolarSystemSources::find($this->source) ?? ObjectSources::find($this->source, $user);
        // An edited goal keeps the list of another observer that is no longer subscribed to.
        if ($source === null && $goal !== null && $goal->source()['key'] === $this->source) {
            $source = $goal->source() + ['short_label' => $goal->source_label];
        }

        // The beginner path is made for an instrument, but counts every observation
        $instrumentId = blank($this->instrumentId) || $goal?->beginner_path ? null : $this->instrumentId;
        $this->instrumentId = $instrumentId;

        $this->withValidator(function (Validator $validator) use ($user, $goal, $source) {
            $validator->after(function (Validator $validator) use ($user, $goal, $source) {
                if ($source === null) {
                    $validator->errors()->add('source', __('Choose a catalog or observing list.'));
                }
                if ($this->target === '' && SolarSystemSources::needsTarget($source['solar_system'] ?? null)) {
                    $validator->errors()->add('target', __('Enter how many of these objects you want to observe.'));
                }
                if ($goal === null && ObservingGoal::where('user_id', $user->id)->whereNull('challenge_id')->count() >= ObservingGoal::MAX_PER_USER) {
                    $validator->errors()->add('name', __('You can have at most :count observing goals.', ['count' => ObservingGoal::MAX_PER_USER]));
                }
            });
        })->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'source' => ['required', 'string'],
            'target' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'instrumentId' => ['nullable', 'integer', Rule::exists('instruments', 'id')->where('user_id', $user->id)],
            'mode' => ['required', 'in:observed,drawn'],
            'startsOn' => ['required', 'date_format:Y-m-d'],
            'endsOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:startsOn', 'before_or_equal:' . Carbon::parse($this->startsOn ?: 'today')->addYears(ObservingGoal::MAX_YEARS)->toDateString()],
        ], [], [
            'startsOn' => __('Start'),
            'endsOn' => __('End'),
            'target' => __('Number of objects'),
            'instrumentId' => __('Instrument'),
        ]);

        $attributes = [
            'name' => trim($this->name) !== '' ? trim($this->name) : null,
            'catalog' => $source['type'] === 'catalog' ? $source['catalog'] : null,
            'solar_system' => $source['solar_system'] ?? null,
            'observing_list_id' => $source['type'] === 'list' ? $source['list_id'] : null,
            'instrument_id' => $instrumentId === null ? null : (int) $instrumentId,
            'source_label' => (string) ($source['short_label'] ?? $source['label'] ?? ''),
            'target_count' => $this->target === '' ? null : (int) $this->target,
            'mode' => $this->mode,
            'new_only' => $this->newOnly,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
            'public' => $this->public,
        ];

        if ($goal !== null) {
            $goal->update($attributes);
        } else {
            ObservingGoal::create(['user_id' => $user->id] + $attributes);
        }

        $this->resetForm();
    }

    public function delete(int $id): void
    {
        $goal = ObservingGoal::where('user_id', $this->authorizeOwner()->id)->whereKey($id)->first();
        $goal?->delete();
        // Removing the goal of a challenge is leaving it
        if ($goal?->challenge !== null) {
            ChallengeStandings::forget($goal->challenge);
        }
        if ($this->editingId === $id) {
            $this->resetForm();
        }
    }

    private function resetForm(): void
    {
        $this->reset(['showForm', 'editingId', 'name', 'source', 'target', 'instrumentId', 'mode', 'newOnly', 'startsOn', 'endsOn', 'public']);
        $this->resetValidation();
    }

    public function render()
    {
        $observer = $this->observer();
        $viewer   = Auth::user();
        $isOwner  = $viewer !== null && $viewer->id === $observer->id;

        $sources     = collect();
        $instruments = collect();
        if ($isOwner && $this->showForm) {
            // The solar system first: it would be lost below the hundreds of catalogs
            $sources = SolarSystemSources::options()->concat(ObjectSources::options($viewer));
            $instruments = Instrument::where('user_id', $viewer->id)->orderByDesc('active')->orderBy('name')->orderBy('id')->get();
            // The list of an edited goal the observer no longer subscribed to
            $goal = $this->editingId !== null ? ObservingGoal::where('user_id', $viewer->id)->find($this->editingId) : null;
            if ($goal !== null && $goal->source() !== null && ! $sources->contains('key', $goal->source()['key'])) {
                $sources->push($goal->source() + ['label' => html_entity_decode($goal->source_label, ENT_QUOTES | ENT_HTML5, 'UTF-8')]);
            }
        }

        return view('livewire.observing-goals', [
            'observer' => $observer,
            'isOwner' => $isOwner,
            'goals' => ObservingGoal::shownFor($observer, $viewer),
            // The options of the searchable select, with the kind of source under each
            'sources' => $sources->map(fn (array $option) => [
                'key' => $option['key'],
                'label' => $option['label'],
                'kind' => match ($option['type']) {
                    'solar' => __('Solar system'),
                    'list' => __('Observing list'),
                    default => __('Catalog'),
                },
            ])->values()->all(),
            'instruments' => $instruments->map(fn (Instrument $instrument) => [
                'id' => $instrument->id,
                'name' => html_entity_decode((string) $instrument->name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'state' => $instrument->active ? '' : __('Not active'),
            ])->all(),
            'editsBeginnerPath' => ($goal ?? null)?->beginner_path ?? false,
        ]);
    }
}

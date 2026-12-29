<?php

namespace App\Console\Commands;

use App\Models\Observation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Delete an observer's observations without a description that are a
 * duplicate of one with a description.
 *
 * Duplicates are those of App\Services\Observations\SuspectObservations: the
 * same object, date, time and equipment. That check marks the observation
 * with the highest id as the duplicate, which can be the one that holds the
 * description, so its findings can't simply be deleted. Here an observation
 * only goes when it has no description or drawing, holds no value the one
 * that stays does not have, and nothing refers to it (likes, comments,
 * sketches of the week, ...).
 *
 * The observations are deleted through the model, so ObservationObserver
 * keeps the counters and statistics up to date. Safe to run more than once.
 */
class DeleteEmptyDuplicates extends Command
{
    protected $signature = 'observations:delete-empty-duplicates
        {username : The observer whose observations are cleaned up}
        {--date= : Only the observations of this date (UT, Y-m-d)}
        {--apply : Delete the observations}';

    protected $description = 'Delete the observations of an observer without a description that duplicate one with a description';

    /** The columns that make two observations duplicates, as in SuspectObservations::checkDuplicates(). */
    private const KEY = ['target_table', 'target_key', 'observed_on', 'observed_time', 'instrument_id', 'eyepiece_id', 'filter_id', 'lens_id'];

    /** Values that have to be empty or the same as those of the observation that stays. */
    private const VALUES = ['location_id', 'magnification', 'seeing', 'visibility', 'transparency', 'limiting_magnitude', 'sqm', 'observer_class', 'observed_event'];

    private const DETAIL_TABLES = ['deepsky_observation_details', 'comet_observation_details'];

    /** An observation with a row in one of these is kept (table => column). */
    private const REFERENCES = [
        'observation_likes' => 'observation_id',
        'observation_comments' => 'observation_id',
        'observation_translations' => 'observation_id',
        'sketch_of_the_week' => 'observation_id',
        'sketch_of_the_month' => 'observation_id',
        'variable_star_estimates' => 'observation_id',
        'solar_activities' => 'observation_id',
        'observing_request_answers' => 'observation_id',
        'observing_list_items' => 'source_observation_id',
        'observations' => 'seen_with_observation_id',
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $user = User::where('username', $this->argument('username'))->first();
        if ($user === null) {
            $this->error('No observer with the username '.$this->argument('username').'.');

            return self::FAILURE;
        }
        $date = $this->option('date');
        if ($date !== null && ! (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
            $this->error('Give the date as Y-m-d.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to persist changes.');
        }

        $pairs = $this->emptyDuplicates($user->username, $date);
        if ($pairs !== []) {
            $this->table(['Object', 'Date', 'Time (UT)', 'Empty, deleted', 'Stays'], array_map(fn (array $pair) => [
                $pair[0]->target_name, $pair[0]->observed_on->format('Y-m-d'), $pair[0]->observed_time, $pair[0]->id, $pair[1]->id,
            ], $pairs));
        }

        if ($apply && $pairs !== []) {
            DB::transaction(function () use ($pairs) {
                foreach ($pairs as [$empty]) {
                    $empty->delete();
                }
            });
            Observation::clearResponseCache();
        }

        $this->info('Empty duplicates of '.$user->username.': '.count($pairs));
        if (! $apply && $pairs !== []) {
            $this->warn('Dry-run only: no changes were written. Re-run with --apply to delete them.');
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: Observation, 1: Observation}> the empty observation and the one that stays
     */
    private function emptyDuplicates(string $username, ?string $date): array
    {
        $groups = Observation::query()
            ->where('observer_username', $username)
            ->when($date !== null, fn ($q) => $q->whereDate('observed_on', $date))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Observation $o) => json_encode(array_map(fn ($column) => $o->getRawOriginal($column) === null ? null : (string) $o->getRawOriginal($column), self::KEY)))
            ->filter(fn (Collection $group) => $group->count() > 1);

        $pairs = [];
        foreach ($groups as $group) {
            [$empty, $described] = $group->partition(fn (Observation $o) => $this->isEmpty($o));
            foreach ($empty as $observation) {
                $stays = $described->first(fn (Observation $other) => $this->addsNothingTo($observation, $other));
                if ($stays !== null && ! $this->isReferredTo($observation)) {
                    $pairs[] = [$observation, $stays];
                }
            }
        }

        return $pairs;
    }

    private function isEmpty(Observation $observation): bool
    {
        $text = html_entity_decode(strip_tags((string) $observation->getRawOriginal('description'), '<img>'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/[\s\x{00A0}]+/u', '', $text) === ''
            && ! $observation->has_drawing
            && empty($observation->drawing_filename);
    }

    private function addsNothingTo(Observation $empty, Observation $stays): bool
    {
        foreach (self::VALUES as $column) {
            $value = $empty->getRawOriginal($column);
            if ($value !== null && $value !== '' && (string) $value !== (string) $stays->getRawOriginal($column)) {
                return false;
            }
        }

        foreach (self::DETAIL_TABLES as $table) {
            $details = (array) DB::table($table)->where('observation_id', $empty->id)->first();
            $other = (array) DB::table($table)->where('observation_id', $stays->id)->first();
            unset($details['observation_id']);
            foreach ($details as $column => $value) {
                // The old site stored -1 and 0 for "not given"
                $given = $value !== null && $value !== '' && ! (is_numeric($value) && in_array((float) $value, [0.0, -1.0], true));
                if ($given && (string) $value !== (string) ($other[$column] ?? '')) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isReferredTo(Observation $observation): bool
    {
        foreach (self::REFERENCES as $table => $column) {
            if (DB::table($table)->where($column, $observation->id)->exists()) {
                return true;
            }
        }

        return false;
    }
}

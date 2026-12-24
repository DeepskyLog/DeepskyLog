<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ListAnnouncements;
use Illuminate\Console\Command;

/**
 * Delete the announcements of public observing lists ('Public list created
 * with name …') whose owner has no account any more: their list is gone too.
 * DeleteUser deletes those of an account it deletes; this is for the accounts
 * deleted before it did. Announcements that name no owner are only counted.
 *
 * Safe to run more than once.
 */
class DeleteOrphanedListAnnouncements extends Command
{
    protected $signature = 'messages:delete-orphaned-list-announcements
        {--apply : Delete the messages}';

    protected $description = 'Delete the messages announcing the observing lists of deleted accounts';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to persist changes.');
        }

        [$named, $unnamed] = ListAnnouncements::all()->partition(fn ($row) => $row->owner !== '');
        $accounts = User::query()->pluck('username')->mapWithKeys(fn ($username) => [mb_strtolower((string) $username) => true]);
        $orphans = $named->reject(fn ($row) => $accounts->has(mb_strtolower($row->owner)))->values();

        if ($orphans->isNotEmpty()) {
            $this->table(['Id', 'Date', 'Owner', 'Subject'], $orphans->map(fn ($row) => [$row->id, $row->date, $row->owner, $row->subject])->all());
        }
        if ($unnamed->isNotEmpty()) {
            $this->line('Left as they are, they name no owner: '.$unnamed->count());
        }

        if ($apply) {
            ListAnnouncements::delete($orphans->pluck('id'));
        }

        $this->info('Announcements of lists of deleted accounts: '.$orphans->count());

        if (! $apply && $orphans->isNotEmpty()) {
            $this->warn('Dry-run only: no changes were written. Re-run with --apply to apply fixes.');
        }

        return self::SUCCESS;
    }
}

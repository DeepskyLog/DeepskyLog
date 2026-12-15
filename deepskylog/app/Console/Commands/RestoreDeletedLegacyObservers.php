<?php

namespace App\Console\Commands;

use App\Models\Eyepiece;
use App\Models\Filter;
use App\Models\Instrument;
use App\Models\Location;
use App\Models\Team;
use App\Models\User;
use App\Support\OAuthEmail;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Gives the observers the old site deleted without their observations an
 * account again, with their instruments, locations, eyepieces and filters from
 * the old database.
 *
 * Until October 2026 the old site's "validate_delete_observer" removed only the
 * row of `observers`. Four observers lost their account that way before 2026,
 * keeping their observations, which the import copied under their username
 * without an account: anyone registering that username would have owned them.
 * Their name and e-mail address are gone, so the account gets the username as
 * name, an address on a generated domain (`OAuthEmail::isGenerated()`: nobody
 * can register it, it receives no mail) and a random password: nobody can log
 * in until an administrator sets the observer's real address and they ask for
 * a new password. Their equipment keeps its old id, which the observations use.
 * The conversion is that of the seeders that imported the other observers
 * (removed in 1a8c325f), with the later clean-ups (no focal length for a fixed
 * magnification, decoded names).
 */
class RestoreDeletedLegacyObservers extends Command
{
    public const USERNAMES = ['vvs00824', 'vvs03065', 'vvs00337', 'NestjeBelgium'];

    protected $signature = 'users:restore-deleted-legacy-observers
        {--apply : Create the accounts (otherwise only list what would be created)}
        {--connection=mysqlOld : The database connection of the old site}';

    protected $description = 'Give the observers the old site deleted without their observations an account again, with their equipment and locations';

    public function handle(): int
    {
        $old = DB::connection((string) $this->option('connection'));
        $apply = (bool) $this->option('apply');

        foreach (self::USERNAMES as $username) {
            if (User::where('username', $username)->exists()) {
                $this->line("{$username}: has an account, skipped.");

                continue;
            }
            $observations = DB::table('observations')->where('observer_username', $username)->count();
            $rows = [
                'instruments' => $old->table('instruments')->where('observer', $username)->get(),
                'locations' => $old->table('locations')->where('observer', $username)->get(),
                'eyepieces' => $old->table('eyepieces')->where('observer', $username)->get(),
                'filters' => $old->table('filters')->where('observer', $username)->get(),
            ];
            $taken = [];
            foreach ($rows as $table => $list) {
                $ids = DB::table($table)->whereIn('id', $list->pluck('id'))->pluck('id')->all();
                if ($ids !== []) {
                    $taken[] = $table.' '.implode(', ', $ids);
                }
            }

            $this->line(sprintf(
                '%s: %d observations, %d instruments, %d locations, %d eyepieces, %d filters',
                $username, $observations, count($rows['instruments']), count($rows['locations']),
                count($rows['eyepieces']), count($rows['filters'])
            ));
            if ($taken !== []) {
                // Another observer's equipment has that id: the observations
                // would point to it. Look at it by hand.
                $this->error("  ids already used, skipped: ".implode('; ', $taken));

                continue;
            }
            if (! $apply) {
                continue;
            }

            DB::transaction(fn () => $this->restore($username, $rows));
            $this->info('  restored');
        }

        if (! $apply) {
            $this->comment('Dry run: add --apply to create the accounts.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, \Illuminate\Support\Collection<int, object>>  $rows
     */
    private function restore(string $username, array $rows): void
    {
        $firstObserved = DB::table('observations')->where('observer_username', $username)->min('observed_on');

        $user = (new User)->forceFill([
            'username' => $username,
            'name' => $username,
            'email' => Str::slug($username).'@restored.'.config('app.domain'),
            'password' => Hash::make(Str::random(64)),
            // Flemish observers (VVS numbers), who named their equipment in Dutch.
            'language' => 'nl',
            'observationlanguage' => 'nl',
            'sendMail' => false,
            // Not a new registration for the administrators' digest.
            'registration_reported_at' => now(),
            'created_at' => $firstObserved ? Carbon::parse($firstObserved) : now(),
        ]);
        $user->save();
        $team = Team::findOrFail(Team::OBSERVERS);
        $user->teams()->attach($team);
        $user->switchTeam($team);

        foreach ($rows['instruments'] as $row) {
            $type = (int) $row->type === -1 ? 5 : (int) $row->type;
            $instrumentType = DB::table('instrument_types')->where('id', $type + 1)->first(['flip_image', 'flop_image']);
            $aperture = max(1, (int) round((float) $row->diameter));
            $focalLength = round((float) $row->fd * (float) $row->diameter);
            (new Instrument)->forceFill([
                'id' => $row->id,
                'make_id' => 1,
                'name' => trim(html_entity_decode($row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'aperture_mm' => $aperture,
                // The old placeholders of a fixed magnification (0, 1 mm) are no focal length.
                'focal_length_mm' => $focalLength > 1 && $type !== 0 ? $focalLength : null,
                'instrument_type_id' => $type + 1,
                'fixedMagnification' => (int) $row->fixedMagnification ?: null,
                'mount_type_id' => 1,
                'flip_image' => (bool) ($instrumentType->flip_image ?? true),
                'flop_image' => (bool) ($instrumentType->flop_image ?? true),
                'obstruction_perc' => in_array($type, [0, 1, 2, 4], true) ? 0 : null,
                'user_id' => $user->id,
                'active' => (bool) $row->instrumentactive,
                'observer' => $username,
                'created_at' => $this->timestamp($row->timestamp),
            ])->save();
        }

        foreach ($rows['locations'] as $row) {
            (new Location)->forceFill([
                'id' => $row->id,
                'name' => trim(html_entity_decode($row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'longitude' => $row->longitude,
                'latitude' => $row->latitude,
                'timezone' => $this->timezone($row->timezone),
                'limitingMagnitude' => $row->limitingMagnitude,
                'skyBackground' => $row->skyBackground,
                'elevation' => $row->elevation,
                'country' => $row->country,
                'description' => '',
                'hidden' => false,
                'active' => (bool) $row->locationactive,
                'user_id' => $user->id,
                'observer' => $username,
                'created_at' => $this->timestamp($row->timestamp),
            ])->save();
        }

        foreach ($rows['eyepieces'] as $row) {
            (new Eyepiece)->forceFill([
                'id' => $row->id,
                'make_id' => 1,
                'type_id' => 1,
                'name' => trim(html_entity_decode($row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'focal_length_mm' => $row->focalLength,
                'apparentFOV' => $row->apparentFOV,
                'max_focal_length_mm' => $row->maxFocalLength,
                'field_stop_mm' => 0,
                'user_id' => $user->id,
                'active' => (bool) $row->eyepieceactive,
                'observer' => $username,
                'created_at' => $this->timestamp($row->timestamp),
            ])->save();
        }

        foreach ($rows['filters'] as $row) {
            (new Filter)->forceFill([
                'id' => $row->id,
                'make_id' => 1,
                'name' => trim(html_entity_decode($row->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'type_id' => (int) $row->type + 1,
                'color_id' => (int) $row->color + 1,
                'wratten' => $row->wratten === '' ? null : $row->wratten,
                'schott' => $row->schott === '' ? null : $row->schott,
                'user_id' => $user->id,
                'active' => (bool) $row->filteractive,
                'observer' => $username,
                'created_at' => $this->timestamp($row->timestamp),
            ])->save();
        }

        DB::table('observations')->where('observer_username', $username)->update(['observer_user_id' => $user->id]);

        // The counters ObservationObserver keeps for new observations.
        foreach (['instruments' => 'instrument_id', 'locations' => 'location_id', 'eyepieces' => 'eyepiece_id', 'filters' => 'filter_id'] as $table => $column) {
            $counts = DB::table('observations')->where('observer_username', $username)->whereNotNull($column)
                ->groupBy($column)->selectRaw("{$column} as id, count(*) as n")->pluck('n', 'id');
            foreach ($rows[$table] as $row) {
                DB::table($table)->where('id', $row->id)->update(['observations' => (int) ($counts[$row->id] ?? 0)]);
            }
        }
    }

    private function timestamp(?string $value): Carbon
    {
        $date = $value ? Carbon::createFromFormat('YmdHis', $value) : false;

        return $date ?: now();
    }

    private function timezone(?string $timezone): string
    {
        try {
            new \DateTimeZone((string) $timezone);

            return (string) $timezone;
        } catch (\Exception) {
            return 'UTC';
        }
    }
}

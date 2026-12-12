<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\ResponseCache\Facades\ResponseCache;

/**
 * Bring the profile pictures of the old site over to the observers' accounts.
 *
 * The old site kept a picture as common/observer_pics/<username>.jpg (or .gif,
 * .png), which the new site never showed. Both sites now show and store the
 * picture of users.profile_photo_path (the old site writes it to the public
 * disk itself), so the old pictures have to be copied once: each becomes
 * profile-photos/<random>.<ext> on the public disk of an observer who has no
 * picture yet. An observer who already has one keeps it (it is newer, or chosen
 * on the new site); a file of a username that is no account is only listed.
 * The old site stored some names HTML-encoded or as UTF-8 read as Latin-1, so
 * a name is repaired as messages:repair-usernames does.
 *
 * Safe to run more than once: an imported observer has a picture.
 */
class ImportLegacyProfilePhotos extends Command
{
    protected $signature = 'users:import-legacy-profile-photos
        {dir : The old site\'s common/observer_pics folder}
        {--apply : Copy the pictures and store them}';

    protected $description = 'Copy the profile pictures of the old site to the observers without a picture';

    /** Extension per image type of getimagesize(). */
    private const EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $dir = rtrim((string) $this->argument('dir'), '/');

        if (! is_dir($dir)) {
            $this->error('No folder '.$dir.'.');

            return self::FAILURE;
        }
        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to persist changes.');
        }

        // The newest file per name: the old site kept one, but .jpg, .gif and .png could stand side by side.
        $files = [];
        foreach (scandir($dir) ?: [] as $file) {
            if (! preg_match('/^(.+)\.(jpe?g|gif|png)$/i', $file, $match) || ! is_file($dir.'/'.$file)) {
                continue;
            }
            $name = RepairMessageUsernames::repairedName($match[1]);
            if (! isset($files[$name]) || filemtime($dir.'/'.$file) > filemtime($files[$name])) {
                $files[$name] = $dir.'/'.$file;
            }
        }

        $disk = Storage::disk(config('jetstream.profile_photo_disk', 'public'));
        $rows = [];
        $imported = 0;
        foreach ($files as $name => $path) {
            $user = User::where('username', $name)->first();
            $type = @getimagesize($path)[2] ?? null;

            if ($user === null) {
                $result = 'no account';
            } elseif ($user->profile_photo_path) {
                $result = 'has a picture';
            } elseif (! isset(self::EXTENSIONS[$type])) {
                $result = 'not an image';
            } else {
                $result = $apply ? 'imported' : 'to import';
                if ($apply) {
                    // The real type: the old site wrote PNG data under .jpg.
                    $target = 'profile-photos/'.Str::random(40).'.'.self::EXTENSIONS[$type];
                    if (! $disk->put($target, file_get_contents($path), 'public')) {
                        $result = 'could not be written';
                    } else {
                        $user->forceFill(['profile_photo_path' => $target])->saveQuietly();
                        $imported++;
                    }
                }
            }
            $rows[] = [$name, basename($path), $user?->id ?? '', $result];
        }

        if ($rows === []) {
            $this->info('No pictures in '.$dir.'.');

            return self::SUCCESS;
        }

        usort($rows, fn ($a, $b) => [$a[3], $a[0]] <=> [$b[3], $b[0]]);
        $this->table(['Username', 'File', 'User id', 'Result'], $rows);

        $counts = array_count_values(array_column($rows, 3));
        ksort($counts);
        foreach ($counts as $result => $count) {
            $this->line($result.': '.$count);
        }

        if ($imported > 0) {
            ResponseCache::clear();
        }

        return self::SUCCESS;
    }
}

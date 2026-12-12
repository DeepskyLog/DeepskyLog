<?php

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

// The old site's pictures (common/observer_pics/<username>.jpg) become the
// profile photos of the accounts (users:import-legacy-profile-photos).

function legacyPicture(string $dir, string $file, string $kind = 'jpeg'): void
{
    $image = imagecreatetruecolor(4, 4);
    $kind === 'png' ? imagepng($image, $dir.'/'.$file) : imagejpeg($image, $dir.'/'.$file);
    imagedestroy($image);
}

it('copies the old pictures to the observers without a photo', function () {
    Storage::fake('public');
    $dir = storage_path('framework/testing/observer_pics_'.uniqid());
    File::ensureDirectoryExists($dir);

    $plain = User::factory()->create(['username' => 'jan', 'profile_photo_path' => null]);
    $encoded = User::factory()->create(['username' => 'Torbjörn', 'profile_photo_path' => null]);
    $hasPhoto = User::factory()->create(['username' => 'piet', 'profile_photo_path' => 'profile-photos/own.jpg']);
    legacyPicture($dir, 'jan.jpg', 'png');          // PNG data under .jpg, as the old site wrote it
    legacyPicture($dir, 'Torbj&ouml;rn.jpg');
    legacyPicture($dir, 'piet.jpg');
    legacyPicture($dir, 'nobody.jpg');
    file_put_contents($dir.'/broken.gif', 'not an image');

    try {
        $this->artisan('users:import-legacy-profile-photos', ['dir' => $dir])->assertSuccessful();
        expect($plain->fresh()->profile_photo_path)->toBeNull();

        $this->artisan('users:import-legacy-profile-photos', ['dir' => $dir, '--apply' => true])->assertSuccessful();

        $path = $plain->fresh()->profile_photo_path;
        expect($path)->toStartWith('profile-photos/')->toEndWith('.png')
            ->and(Storage::disk('public')->exists($path))->toBeTrue()
            ->and($encoded->fresh()->profile_photo_path)->toEndWith('.jpg')
            ->and($hasPhoto->fresh()->profile_photo_path)->toBe('profile-photos/own.jpg');

        // A second run changes nothing
        $this->artisan('users:import-legacy-profile-photos', ['dir' => $dir, '--apply' => true])->assertSuccessful();
        expect($plain->fresh()->profile_photo_path)->toBe($path);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('refuses a folder that does not exist', function () {
    $this->artisan('users:import-legacy-profile-photos', ['dir' => '/nonexistent/observer_pics'])->assertFailed();
});

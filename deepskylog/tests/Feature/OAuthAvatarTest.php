<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('public'));

function onePixelPng(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
}

it('stores the avatar of an oauth login when it is an image', function () {
    Http::fake(['*' => Http::response(onePixelPng(), 200, ['Content-Type' => 'image/png'])]);
    $user = User::factory()->create(['profile_photo_path' => null]);

    $user->setProfilePhotoFromUrl('https://avatars.example.com/u/1');

    expect($user->fresh()->profile_photo_path)->toEndWith('.png');
    Storage::disk('public')->assertExists($user->fresh()->profile_photo_path);
});

it('refuses an avatar that is not an image, or not on https', function () {
    Http::fake(['*' => Http::response('<html><script>alert(1)</script></html>', 200, ['Content-Type' => 'image/png'])]);
    $user = User::factory()->create(['profile_photo_path' => null]);

    $user->setProfilePhotoFromUrl('https://avatars.example.com/u/1.html');
    $user->setProfilePhotoFromUrl('http://avatars.example.com/u/1.png');

    expect($user->fresh()->profile_photo_path)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

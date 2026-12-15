<?php

namespace JoelButcher\Socialstream;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

trait SetsProfilePhotoFromUrl
{
    /**
     * Sets the users profile photo from a URL. Only a JPEG, PNG, GIF or WebP
     * image of at most 5 MB is stored: the photo lands on the public disk
     * under the extension of its content, so anything else (an HTML page)
     * would be served from DeepskyLog's own domain.
     */
    public function setProfilePhotoFromUrl(string $url): void
    {
        $types = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
        ];

        $response = str_starts_with(strtolower($url), 'https://')
            ? rescue(fn () => Http::timeout(10)->get($url), null, false)
            : null;
        $body = $response?->successful() ? $response->body() : '';
        $info = $body !== '' && strlen($body) <= 5 * 1024 * 1024 ? @getimagesizefromstring($body) : false;

        if ($info === false || ! isset($types[$info[2]])) {
            Session::flash('flash.banner', 'Unable to retrieve image');
            Session::flash('flash.bannerStyle', 'danger');

            return;
        }

        file_put_contents($file = sys_get_temp_dir().'/'.Str::uuid()->toString(), $body);

        try {
            $this->updateProfilePhoto(new UploadedFile($file, 'avatar.'.$types[$info[2]], $info['mime'], null, true));
        } finally {
            @unlink($file);
        }
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Looks objects up in SIMBAD, at Strasbourg or, when that is down, at one of
 * its mirrors (services.simbad.urls, tried in order).
 */
class Simbad
{
    private const CONNECT_TIMEOUT = 4;

    private const TIMEOUT = 12;

    /**
     * The VOTable of an object by its name, null when no server answers with
     * one. SIMBAD also sends a VOTable (without rows) for a name it does not
     * know, so anything else means that the server is not working.
     */
    public static function votable(string $name): ?string
    {
        foreach (config('services.simbad.urls') as $url) {
            try {
                $response = Http::connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                    ->get($url.'/sim-id', ['output.format' => 'votable', 'Ident' => $name]);

                if ($response->successful() && stripos($response->body(), '<VOTABLE') !== false) {
                    return $response->body();
                }
                $problem = 'HTTP '.$response->status();
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }
            Log::warning('SIMBAD server not available', ['url' => $url, 'problem' => $problem]);
        }

        return null;
    }

    public static function unavailableMessage(): string
    {
        return __('SIMBAD and its mirrors are not available at the moment. Please try again later.');
    }
}

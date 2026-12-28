<?php

namespace App\Services;

use App\Support\Timezones;
use Illuminate\Support\Facades\Http;

/**
 * The elevation, country and time zone of a place, looked up online: for the
 * location form (CreateLocation) and the MCP tools. Each is null when the
 * service does not answer or knows nothing there.
 */
class LocationLookup
{
    private const TIMEOUT_SECONDS = 10;

    /** Metres above sea level. */
    public static function elevation(float $latitude, float $longitude): ?float
    {
        $elevation = self::get('https://api.opentopodata.org/v1/mapzen', ['locations' => "{$latitude},{$longitude}"])['results'][0]['elevation'] ?? null;

        return is_numeric($elevation) ? (float) $elevation : null;
    }

    /** The English name of the reverse geocoder (Country::canonicalName() gives DeepskyLog's). */
    public static function country(float $latitude, float $longitude): ?string
    {
        $country = self::get('https://api.bigdatacloud.net/data/reverse-geocode-client', [
            'latitude' => $latitude, 'longitude' => $longitude, 'localityLanguage' => 'en', 'key' => config('services.bigdatacloud.key'),
        ])['countryName'] ?? null;

        return is_string($country) && trim($country) !== '' ? $country : null;
    }

    public static function timezone(float $latitude, float $longitude): ?string
    {
        $timezone = self::get('https://api-bdc.net/data/timezone-by-location', [
            'latitude' => $latitude, 'longitude' => $longitude, 'key' => config('services.bigdatacloud.key'),
        ])['ianaTimeId'] ?? null;

        return is_string($timezone) && Timezones::isIdentifier($timezone) ? $timezone : null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private static function get(string $url, array $query): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->get($url, $query);

            return $response->successful() && is_array($response->json()) ? $response->json() : [];
        } catch (\Throwable) {
            return [];
        }
    }
}

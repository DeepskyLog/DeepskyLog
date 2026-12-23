<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The counts of an observer's page that are not in ComputeObserverStats (the
 * object types and countries charts, the countries and the catalogs), which
 * read all observations of the observer: fresh for an hour, for a day after
 * that shown while they are counted again after the response. A saved or
 * deleted observation forgets them (Observation::forgetObserverStats()).
 *
 * Only cache plain arrays that do not depend on the language of the reader.
 */
class ObserverPageCache
{
    public const OBJECT_TYPES = 'object_types';

    public const COUNTRIES = 'countries';

    public const CATALOGS = 'catalogs';

    private const PARTS = [self::OBJECT_TYPES, self::COUNTRIES, self::CATALOGS];

    private const CACHE_SECONDS = [3600, 86400];

    /**
     * @param  Closure(): array<array-key, mixed>  $compute
     * @return array<array-key, mixed>
     */
    public static function remember(User $user, string $part, Closure $compute): array
    {
        return Cache::flexible(self::key((int) $user->id, $part), self::CACHE_SECONDS, $compute);
    }

    public static function forget(int $userId): void
    {
        foreach (self::PARTS as $part) {
            Cache::forget(self::key($userId, $part));
        }
    }

    private static function key(int $userId, string $part): string
    {
        return "observer_page:{$userId}:{$part}";
    }
}

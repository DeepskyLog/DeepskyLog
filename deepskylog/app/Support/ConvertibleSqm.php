<?php

namespace App\Support;

/**
 * The SQM to pass to Magnitude::sqmToNelm() and sqmToBortle().
 *
 * A meter can read slightly more than 22 under a very dark sky, and locations
 * and observations have such values, but the astronomy library refuses to
 * convert an SQM above that of a natural sky. The measured value is stored
 * and shown as it is; only the conversions take it as 22. Not for the contrast
 * reserve: FilterAdvice gives it skies above 22 on purpose (behind a filter).
 */
class ConvertibleSqm
{
    public const MAX = 22.0;

    public static function of(float|int|string|null $sqm): float
    {
        return min(self::MAX, (float) $sqm);
    }
}

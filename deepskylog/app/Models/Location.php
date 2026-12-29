<?php

namespace App\Models;

use App\Casts\PurifiedHtml;
use App\Models\Traits\DetachesOnDelete;
use App\Models\Traits\HasObservationsDates;
use App\Models\Traits\OwnedByUser;
use App\Traits\ClearsResponseCache;
use App\Traits\HasUniqueSlugPerUser;
use Carbon\Carbon;
use deepskylog\AstronomyLibrary\AstronomyLibrary;
use deepskylog\AstronomyLibrary\Coordinates\GeographicalCoordinates;
use deepskylog\AstronomyLibrary\Magnitude;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Session;

class Location extends Model
{
    use ClearsResponseCache;
    use DetachesOnDelete;
    use HasObservationsDates;
    use HasUniqueSlugPerUser;
    use OwnedByUser;

    protected $fillable = [
        'user_id',
        'name',
        'longitude',
        'latitude',
        'country',
        'timezone',
        'limitingMagnitude',
        'skyBackground',
        'elevation',
        'active',
        'observer',
        'picture',
        'hidden',
        'description',
        'horizon',
    ];

    protected $casts = [
        'skyBackground' => 'float',
        'limitingMagnitude' => 'float',
        'elevation' => 'float',
        'latitude' => 'float',
        'longitude' => 'float',
        'active' => 'boolean',
        'hidden' => 'boolean',
        'description' => PurifiedHtml::class,
        // The local horizon every LocalHorizon::STEP degrees of azimuth, null when open
        'horizon' => 'array',
    ];

    /**
     * Delete cached metrics when location sky conditions change, or the
     * latitude, which sets how high the objects get (the extinction).
     */
    protected static function booted()
    {
        static::updated(function (self $location) {
            if ($location->wasChanged('skyBackground') || $location->wasChanged('limitingMagnitude') || $location->wasChanged('latitude')) {
                UserObjectMetric::where('location_id', $location->id)->delete();
            }
        });
    }

    /**
     * Stores the canonical name of the country (the name of the countries
     * table), so that one country is not counted under two names.
     */
    protected function country(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => Country::canonicalName($value));
    }

    /**
     * Convert decimal degrees to DMS format with direction.
     */
    public static function dms(float $decimal, bool $isLat = true): string
    {
        $dir = $isLat ? ($decimal >= 0 ? __('N') : __('S')) : ($decimal >= 0 ? __('E') : __('W'));
        $abs = abs($decimal);
        $deg = intval($abs);
        $minFloat = ($abs - $deg) * 60;
        $min = intval($minFloat);
        $sec = round(($minFloat - $min) * 60, 2);

        return sprintf("%d° %d' %.2f\" %s", $deg, $min, $sec, $dir);
    }

    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name',
                'unique' => true,
            ],
        ];
    }

    /**
     * Adds the link to the observer.
     *
     * @return BelongsTo the observer this location belongs to
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo('App\Models\User');
    }

    /**
     * The location ephemerides are calculated for: the standard location of
     * the user, else (for guests) the oldest active location. Every location
     * belongs to an observer, so there is no site-wide one; ordering on the id
     * gives every component (and the queue jobs) the same location.
     * Locations without real coordinates (the old site's placeholders have
     * -999) are skipped: they give nonsense ephemerides and a UTC timezone.
     */
    public static function forEphemerides(?User $user = null): ?self
    {
        $standard = $user?->standardLocation;
        if ($standard && $standard->hasValidCoordinates()) {
            return $standard;
        }

        return self::where('active', true)
            ->whereBetween('latitude', [-90, 90])
            ->whereBetween('longitude', [-180, 180])
            ->orderBy('id')
            ->first();
    }

    public function hasValidCoordinates(): bool
    {
        return is_numeric($this->latitude) && is_numeric($this->longitude)
            && abs((float) $this->latitude) <= 90 && abs((float) $this->longitude) <= 180;
    }

    /**
     * Whether the viewer (null for a guest) may see where the location is: a
     * hidden location ("Details visible for other users" off) shows its
     * coordinates only to its owner and administrators. Every page, export
     * or filter that uses the position of someone's location has to ask this.
     */
    public function showsPositionTo(?User $viewer): bool
    {
        // getAttribute(): in a model, $this->hidden is Model::$hidden
        return ! $this->getAttribute('hidden')
            || ($viewer !== null && ((int) $this->user_id === (int) $viewer->id || $viewer->isAdministrator()));
    }

    public function first_observation_date(): array
    {
        return $this->first_observation_date_generic('locationid');
    }

    public function get_used_instruments_as_string(): string
    {
        $instruments = $this->get_used_instruments();

        $to_return = '';

        foreach ($instruments as $instrument) {
            if ($instrument == 0) {
                continue;
            }
            $inst = Instrument::with('user')->where('id', $instrument)->first();
            if (! $inst || ! $inst->user) {
                continue;
            }
            $to_return .= "<a href='/instrument/" . e($inst->user->slug) . '/' . e($inst->slug) . "'>" .
                e(html_entity_decode($inst->fullName())) . '</a>' . ', ';
        }

        // Remove the trailing comma and space
        return substr($to_return, 0, -2);
    }

    public function get_used_instruments()
    {
        return Observation::where('location_id', $this->id)->groupby('instrument_id')->distinct()->pluck('instrument_id');
    }

    public function last_observation_date(): array
    {
        return $this->last_observation_date_generic('locationid');
    }

    /**
     * Get SQM value, calculated from limitingMagnitude if needed.
     */
    public function getSqm()
    {
        if ($this->skyBackground > 0) {
            return $this->skyBackground;
        } elseif ($this->limitingMagnitude > 0) {
            // The stored NELM is without the fstOffset of the observer
            return round(Magnitude::nelmToSqm($this->limitingMagnitude), 2);
        } else {
            return null;
        }
    }

    /**
     * Get NELM value, calculated from SQM if needed.
     */
    public function getNelm($fstOffset = 0)
    {
        if ($this->limitingMagnitude > 0) {
            // The stored NELM is without the fstOffset, as sqmToNelm() applies it
            return round($this->limitingMagnitude - $fstOffset, 2);
        } elseif ($this->skyBackground > 0) {
            return round(Magnitude::sqmToNelm($this->convertibleSqm(), $fstOffset), 1);
        } else {
            return null;
        }
    }

    /**
     * The SQM to convert to a NELM or Bortle class. A meter can read slightly
     * more than 22 under a very dark sky (locations of the old site have such
     * values), but the library refuses an SQM above 22, that of a natural sky.
     */
    private function convertibleSqm(): float
    {
        return min(22.0, (float) $this->skyBackground);
    }

    /**
     * Get Bortle value, calculated from SQM or NELM.
     */
    public function getBortle()
    {
        if ($this->skyBackground > 0) {
            return Magnitude::sqmToBortle($this->convertibleSqm());
        } elseif ($this->limitingMagnitude > 0) {
            return Magnitude::nelmToBortle($this->limitingMagnitude);
        } else {
            return null;
        }
    }

    /**
     * Return an image (HTML <img>) with the length of night plot for this location.
     * The method reads the current 'date' from session (format Y-m-d) and falls
     * back to today when missing or invalid.
     *
     * @return string HTML string containing an <img> tag with the plot
     */
    public function getLengthOfNightPlot(): string
    {
        // Try to use the session date if present, otherwise use today
        $datestr = Session::get('date', Carbon::now()->format('Y-m-d'));
        try {
            $date = Carbon::createFromFormat('Y-m-d', $datestr);
        } catch (\Exception $e) {
            $date = Carbon::now();
        }

        // Use local midday to avoid DST/day boundary issues
        $date->hour = 12;

        $coords = new GeographicalCoordinates($this->longitude, $this->latitude);

        // Pass elevation if available, else 0.0
        $astrolib = new AstronomyLibrary($date, $coords, $this->elevation ?? 0.0);

        // Use the location timezone if set, otherwise fallback to app timezone
        $timezone = $this->timezone ?? config('app.timezone');

        return $astrolib->getLengthOfNightPlot($timezone);
    }

    /**
     * Returns today's sunrise / sunset / transit times for this location as a formatted string.
     * Uses the session 'date' (Y-m-d) when available, otherwise uses today.
     *
     * @return string e.g. "06:23 / 21:45 / 13:05" or "- / - / -" when unavailable
     */
    public function sunriseSetTransit(): string
    {
        $datestr = Session::get('date', Carbon::now()->format('Y-m-d'));
        try {
            $date = Carbon::createFromFormat('Y-m-d', $datestr);
        } catch (\Exception $e) {
            $date = Carbon::now();
        }

        // Use midday to avoid boundary/DST issues
        $date->hour = 12;

        $sun_info = date_sun_info(
            $date->timestamp,
            $this->latitude,
            $this->longitude
        );

        $timezone = $this->timezone ?? config('app.timezone');

        // Sunrise
        if (!isset($sun_info['sunrise']) || $sun_info['sunrise'] === true || $sun_info['sunrise'] === false) {
            $sunrise = '-';
        } else {
            $sunrise = Carbon::createFromTimestamp($sun_info['sunrise'])->timezone($timezone)->isoFormat('HH:mm');
        }

        // Sunset
        if (!isset($sun_info['sunset']) || $sun_info['sunset'] === true || $sun_info['sunset'] === false) {
            $sunset = '-';
        } else {
            $sunset = Carbon::createFromTimestamp($sun_info['sunset'])->timezone($timezone)->isoFormat('HH:mm');
        }

        // Transit
        if (!isset($sun_info['transit']) || $sun_info['transit'] === true || $sun_info['transit'] === false) {
            $transit = '-';
        } else {
            $transit = Carbon::createFromTimestamp($sun_info['transit'])->timezone($timezone)->isoFormat('HH:mm');
        }

        return $sunrise . ' / ' . $sunset . ' / ' . $transit;
    }

    /**
     * Returns today's civil twilight end / begin times for this location as a formatted string.
     * Uses the session 'date' (Y-m-d) when available, otherwise uses today.
     *
     * @return string e.g. "21:00 / 04:30" or "- / -" when unavailable
     */
    public function civilTwilight(): string
    {
        $datestr = Session::get('date', Carbon::now()->format('Y-m-d'));
        try {
            $date = Carbon::createFromFormat('Y-m-d', $datestr);
        } catch (\Exception $e) {
            $date = Carbon::now();
        }

        // Use midday to avoid boundary/DST issues
        $date->hour = 12;

        $sun_info = date_sun_info(
            $date->timestamp,
            $this->latitude,
            $this->longitude
        );

        $timezone = $this->timezone ?? config('app.timezone');

        if (!isset($sun_info['civil_twilight_end']) || $sun_info['civil_twilight_end'] === true || $sun_info['civil_twilight_end'] === false) {
            $end = '-';
        } else {
            $end = Carbon::createFromTimestamp($sun_info['civil_twilight_end'])->timezone($timezone)->isoFormat('HH:mm');
        }

        if (!isset($sun_info['civil_twilight_begin']) || $sun_info['civil_twilight_begin'] === true || $sun_info['civil_twilight_begin'] === false) {
            $start = '-';
        } else {
            $start = Carbon::createFromTimestamp($sun_info['civil_twilight_begin'])->timezone($timezone)->isoFormat('HH:mm');
        }

        return $end . ' / ' . $start;
    }

    /**
     * Returns today's nautical twilight end / begin times for this location as a formatted string.
     * Uses the session 'date' (Y-m-d) when available, otherwise uses today.
     *
     * @return string e.g. "22:30 / 03:45" or "- / -" when unavailable
     */
    public function nauticalTwilight(): string
    {
        $datestr = Session::get('date', Carbon::now()->format('Y-m-d'));
        try {
            $date = Carbon::createFromFormat('Y-m-d', $datestr);
        } catch (\Exception $e) {
            $date = Carbon::now();
        }

        $date->hour = 12;

        $sun_info = date_sun_info(
            $date->timestamp,
            $this->latitude,
            $this->longitude
        );

        $timezone = $this->timezone ?? config('app.timezone');

        if (!isset($sun_info['nautical_twilight_end']) || $sun_info['nautical_twilight_end'] === true || $sun_info['nautical_twilight_end'] === false) {
            $end = '-';
        } else {
            $end = Carbon::createFromTimestamp($sun_info['nautical_twilight_end'])->timezone($timezone)->isoFormat('HH:mm');
        }

        if (!isset($sun_info['nautical_twilight_begin']) || $sun_info['nautical_twilight_begin'] === true || $sun_info['nautical_twilight_begin'] === false) {
            $start = '-';
        } else {
            $start = Carbon::createFromTimestamp($sun_info['nautical_twilight_begin'])->timezone($timezone)->isoFormat('HH:mm');
        }

        return $end . ' / ' . $start;
    }

    /**
     * Returns today's astronomical twilight end / begin times for this location as a formatted string.
     * Uses the session 'date' (Y-m-d) when available, otherwise uses today.
     *
     * @return string e.g. "23:10 / 02:50" or "- / -" when unavailable
     */
    public function astronomicalTwilight(): string
    {
        $datestr = Session::get('date', Carbon::now()->format('Y-m-d'));
        try {
            $date = Carbon::createFromFormat('Y-m-d', $datestr);
        } catch (\Exception $e) {
            $date = Carbon::now();
        }

        $date->hour = 12;

        $sun_info = date_sun_info(
            $date->timestamp,
            $this->latitude,
            $this->longitude
        );

        $timezone = $this->timezone ?? config('app.timezone');

        if (!isset($sun_info['astronomical_twilight_end']) || $sun_info['astronomical_twilight_end'] === true || $sun_info['astronomical_twilight_end'] === false) {
            $end = '-';
        } else {
            $end = Carbon::createFromTimestamp($sun_info['astronomical_twilight_end'])->timezone($timezone)->isoFormat('HH:mm');
        }

        if (!isset($sun_info['astronomical_twilight_begin']) || $sun_info['astronomical_twilight_begin'] === true || $sun_info['astronomical_twilight_begin'] === false) {
            $start = '-';
        } else {
            $start = Carbon::createFromTimestamp($sun_info['astronomical_twilight_begin'])->timezone($timezone)->isoFormat('HH:mm');
        }

        return $end . ' / ' . $start;
    }

    /**
     * The users column that holds this as the user's default.
     */
    public function standardUserColumn(): ?string
    {
        return 'stdlocation';
    }

    /**
     * Many-to-many relationship to InstrumentSet
     */
    public function instrument_sets()
    {
        return $this->belongsToMany(InstrumentSet::class, 'instrument_set_location');
    }
}

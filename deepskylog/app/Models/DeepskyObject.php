<?php

namespace App\Models;

use App\Services\AtlasLayout;
use App\Traits\ClearsResponseCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DeepskyObject extends Model
{
    use ClearsResponseCache;

    // Use default connection at runtime
    protected $table = 'objects';

    public $timestamps = false;

    // Primary key is 'name' (string)
    protected $primaryKey = 'name';
    public $incrementing = false;
    protected $keyType = 'string';

    // Allow mass assignment for all fields (used for admin edits)
    protected $guarded = [];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    /**
     * Review status of an object (#526), set by administrators and database
     * experts on the edit page; null is an object nobody reviewed yet. Every
     * object added through DeepskyObjectCreator starts as new.
     */
    public const REVIEW_NEW = 'new';

    public const REVIEW_CHECKED = 'checked';

    public const REVIEW_ATTENTION = 'attention';

    public const REVIEW_STATUSES = [self::REVIEW_NEW, self::REVIEW_CHECKED, self::REVIEW_ATTENTION];

    /** Length of the review_note column. */
    public const REVIEW_NOTE_LENGTH = 1000;

    /**
     * What an observer can report as wrong with an object on its page
     * (reportError()), with the English label written in the review note.
     */
    public const ERROR_KINDS = [
        'position' => 'Position',
        'magnitude' => 'Magnitude',
        'size' => 'Size',
        'type' => 'Type',
        'name' => 'Name',
        'other' => 'Other',
    ];

    /** Longest note of an error report. */
    public const ERROR_NOTE_LENGTH = 300;

    protected static function booted(): void
    {
        // An edited magnitude is no longer the estimate of NebulaBrightness
        static::saving(function (DeepskyObject $object) {
            if ($object->exists && $object->isDirty('mag') && ! $object->isDirty('mag_source')) {
                $object->mag_source = null;
            }
        });
        // The stored contrast reserves and best magnifications were for the old values
        static::updated(function (DeepskyObject $object) {
            if ($object->wasChanged(['type', 'decl', 'mag', 'diam1', 'diam2'])) {
                DB::table('user_object_metrics')->where('object_name', $object->name)->delete();
            }
        });
    }

    /**
     * Whether the magnitude is an estimate (from the brightness class of a
     * nebula catalogue, App\Services\NebulaBrightness) rather than measured.
     */
    public function hasEstimatedMagnitude(): bool
    {
        return $this->mag_source !== null && $this->mag_source !== '';
    }

    /**
     * The label of a review status, 'Not reviewed' for null.
     */
    public static function reviewStatusLabel(?string $status): string
    {
        return match ($status) {
            self::REVIEW_NEW => __('New'),
            self::REVIEW_CHECKED => __('Checked'),
            self::REVIEW_ATTENTION => __('Needs attention'),
            default => __('Not reviewed'),
        };
    }

    /**
     * Sets the review status and note; who reviewed it and when only change
     * when one of them does. Not saved.
     */
    public function setReview(?string $status, ?string $note, ?int $userId): void
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        if ($status === $this->review_status && $note === $this->review_note) {
            return;
        }

        $this->review_status = $status;
        $this->review_note = $note;
        $this->reviewed_by = $status === null ? null : $userId;
        $this->reviewed_at = $status === null ? null : now();
    }

    /**
     * An observer reports an error in the object (a kind of ERROR_KINDS and a
     * note): the object needs attention, with the report first in the review
     * note, before the earlier reports of an object that already needed
     * attention (the oldest are cut off at REVIEW_NOTE_LENGTH). Saved.
     */
    public function reportError(string $kind, string $note, User $reporter): void
    {
        $report = sprintf(
            '%s (%s, %s): %s',
            self::ERROR_KINDS[$kind] ?? self::ERROR_KINDS['other'],
            $reporter->username ?? $reporter->name,
            now()->toDateString(),
            trim(preg_replace('/\s+/u', ' ', $note)),
        );

        $earlier = $this->review_status === self::REVIEW_ATTENTION ? trim((string) $this->review_note) : '';

        $this->review_status = self::REVIEW_ATTENTION;
        $this->review_note = mb_substr($earlier === '' ? $report : $report."\n".$earlier, 0, self::REVIEW_NOTE_LENGTH);
        $this->reviewed_by = $reporter->id;
        $this->reviewed_at = now();
        $this->save();
    }

    /**
     * The number of objects per review status, keyed 'none' for the objects
     * nobody reviewed yet.
     *
     * @return array<string, int>
     */
    public static function reviewCounts(): array
    {
        $counts = static::query()
            ->selectRaw('review_status, COUNT(*) AS n')
            ->groupBy('review_status')
            ->pluck('n', 'review_status');

        $result = [];
        foreach (self::REVIEW_STATUSES as $status) {
            $result[$status] = (int) ($counts[$status] ?? 0);
        }
        $result['none'] = (int) ($counts[''] ?? 0);

        return $result;
    }

    public function reviewer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Instance helper: formatted RA
     */
    public function formattedRa(): ?string
    {
        return static::formatRa($this->ra ?? null);
    }

    /**
     * Instance helper: formatted Dec
     */
    public function formattedDec(): ?string
    {
        return static::formatDec($this->decl ?? null);
    }

    /**
     * Static formatter for Right Ascension.
     */
    public static function formatRa($ra): ?string
    {
        if ($ra === null || $ra === '') {
            return null;
        }
        $v = floatval($ra);
        if ($v > 24) {
            $hours = $v / 15.0;
        } else {
            $hours = $v;
        }
        $hours = fmod($hours, 24.0);
        if ($hours < 0) {
            $hours += 24.0;
        }
        $h = floor($hours);
        $mFloat = ($hours - $h) * 60.0;
        $m = floor($mFloat);
        $s = ($mFloat - $m) * 60.0;
        $s = round($s, 1);
        if ($s >= 60.0) {
            $s -= 60.0;
            $m += 1;
        }
        if ($m >= 60) {
            $m -= 60;
            $h += 1;
        }
        if ($h >= 24) {
            $h = $h % 24;
        }
        return sprintf('%02dh%02dm%04.1fs', $h, $m, $s);
    }

    /**
     * Static formatter for Declination.
     */
    public static function formatDec($dec): ?string
    {
        if ($dec === null || $dec === '') {
            return null;
        }
        $v = floatval($dec);
        $sign = ($v < 0) ? '-' : '';
        $abs = abs($v);
        $deg = floor($abs);
        $mFloat = ($abs - $deg) * 60.0;
        $min = floor($mFloat);
        $sec = ($mFloat - $min) * 60.0;
        $sec = round($sec, 1);
        if ($sec >= 60.0) {
            $sec -= 60.0;
            $min += 1;
        }
        if ($min >= 60) {
            $min -= 60;
            $deg += 1;
        }
        return sprintf('%s%d°%02d\'%04.1f"', $sign, $deg, $min, $sec);
    }

    /**
     * Parse RA in various formats to decimal degrees.
     * Accepts: hours (0..24) as number or string, HH MM SS, HH:MM:SS, or degrees.
     * Returns decimal degrees (0..360) or null on failure.
     */
    public static function raToDecimal($ra): ?float
    {
        if ($ra === null || $ra === '')
            return null;
        $s = trim((string) $ra);
        // If numeric, accept either hours (<=24) or degrees (>24)
        if (is_numeric($s)) {
            $v = floatval($s);
            if ($v <= 24.0) {
                return $v * 15.0;
            }
            return $v;
        }

        // Accept HH:MM:SS or HH MM SS or HhMmSs formats
        if (preg_match('/^(\d{1,2})[:h\s](\d{1,2})[:m\s](\d+(?:\.\d+)?)/i', $s, $m)) {
            $h = floatval($m[1]);
            $min = floatval($m[2]);
            $sec = floatval($m[3]);
            $hours = $h + $min / 60.0 + $sec / 3600.0;
            return fmod($hours * 15.0, 360.0);
        }

        // Fallback: try space separated H M S
        if (preg_match('/^(\d{1,2})\s+(\d{1,2})\s+(\d+(?:\.\d+)?)/', $s, $m)) {
            $h = floatval($m[1]);
            $min = floatval($m[2]);
            $sec = floatval($m[3]);
            $hours = $h + $min / 60.0 + $sec / 3600.0;
            return fmod($hours * 15.0, 360.0);
        }

        return null;
    }

    /**
     * The objects whose name is this name plus one letter, such as IC 2554A
     * and IC 2554B for IC 2554: the components an object was split into, as
     * name => slug.
     *
     * @return array<string, string>
     */
    public static function componentsOf(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }

        // Wildcards in the name only widen the match, the filter makes it exact
        return \Illuminate\Support\Facades\DB::table('objects')
            ->where('name', 'like', $name . '_')
            ->orderBy('name')
            ->get(['name', 'slug'])
            ->filter(fn($object) => preg_match('/^' . preg_quote($name, '/') . '[A-Za-z]$/iu', $object->name) === 1)
            ->mapWithKeys(fn($object) => [$object->name => $object->slug ?: \Illuminate\Support\Str::slug($object->name)])
            ->all();
    }

    /**
     * Parse Declination in various formats to decimal degrees.
     * Accepts: decimal degrees or D M S (with optional sign), returns degrees.
     */
    public static function decToDecimal($dec): ?float
    {
        if ($dec === null || $dec === '')
            return null;
        $s = trim((string) $dec);
        if (is_numeric($s))
            return floatval($s);

        // Match ±DD:MM:SS or D M S
        if (preg_match('/^([\+\-]?\d{1,3})[:°\s](\d{1,2})[:\'"\s](\d+(?:\.\d+)?)/', $s, $m)) {
            $sign = strpos($m[1], '-') !== false ? -1 : 1;
            $deg = abs(floatval($m[1]));
            $min = floatval($m[2]);
            $sec = floatval($m[3]);
            return $sign * ($deg + $min / 60.0 + $sec / 3600.0);
        }

        // Fallback: try space separated with optional sign
        if (preg_match('/^([\+\-]?\d{1,3})\s+(\d{1,2})\s+(\d+(?:\.\d+)?)/', $s, $m)) {
            $sign = strpos($m[1], '-') !== false ? -1 : 1;
            $deg = abs(floatval($m[1]));
            $min = floatval($m[2]);
            $sec = floatval($m[3]);
            return $sign * ($deg + $min / 60.0 + $sec / 3600.0);
        }

        return null;
    }

    /**
     * Return RA in hours (0..24)
     */
    public function raHours(): float
    {
        $raDeg = static::raToDecimal($this->ra ?? null);
        if ($raDeg === null) {
            return 0.0;
        }

        $hours = ($raDeg / 15.0);
        $hours = fmod($hours, 24.0);
        if ($hours < 0.0) {
            $hours += 24.0;
        }

        return $hours;
    }

    /**
     * Return declination in degrees as float
     */
    public function declDegrees(): float
    {
        return $this->decl === null ? 0.0 : (float) $this->decl;
    }

    /**
     * Calculate the DeepskyLog atlas page number for this object's coordinates.
     * Accepts atlas type index (0..5) where
     * 0 = overview (portrait), 1 = lookup (portrait), 2 = detail (portrait),
     * 3 = overview (landscape),4 = lookup (landscape),5 = detail (landscape)
     */
    public function atlasPageNumber(int $atlastype): int
    {
        return AtlasLayout::pageAt($atlastype, $this->raHours(), $this->declDegrees());
    }
}

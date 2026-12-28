<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The solar activity an observer noted with an observation of the Sun: the
 * sunspot groups and sunspots counted, and the activity numbers. All are
 * optional; 0 is a spotless Sun, null not given. The Wolf number follows from
 * the counts when both are given (10 × groups + spots), else it is the one
 * the observer gave. The other numbers need the class of each group, which
 * DeepskyLog does not ask, so they are kept as given and never converted.
 */
class SolarActivity extends Model
{
    /** The counts, whole numbers, with their highest value. */
    public const COUNTS = ['sunspot_groups' => 99, 'sunspots' => 9999];

    /** The activity numbers, with at most one decimal. */
    public const NUMBERS = ['wolf_number', 'beck_number', 'cv_number', 'sn_number', 'is_number'];

    /** All fields, in the order of the form and the CSV files. */
    public const FIELDS = ['sunspot_groups', 'sunspots', ...self::NUMBERS];

    public const MAX_NUMBER = 99999;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'solar_activities';

    protected $primaryKey = 'observation_id';

    protected $fillable = ['observation_id', ...self::FIELDS];

    protected $casts = [
        'sunspot_groups' => 'integer',
        'sunspots'       => 'integer',
        'wolf_number'    => 'float',
        'beck_number'    => 'float',
        'cv_number'      => 'float',
        'sn_number'      => 'float',
        'is_number'      => 'float',
    ];

    public static function appliesTo(?string $table, ?string $key): bool
    {
        return Observation::isSun($table, $key);
    }

    /**
     * The validation rules of the fields.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::COUNTS as $field => $max) {
            $rules[$field] = ['nullable', 'integer', 'between:0,' . $max];
        }
        foreach (self::NUMBERS as $field) {
            $rules[$field] = ['nullable', 'numeric', 'decimal:0,1', 'between:0,' . self::MAX_NUMBER];
        }

        return $rules;
    }

    /**
     * The localized name of each field.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'sunspot_groups' => __('Sunspot groups'),
            'sunspots'       => __('Sunspots'),
            'wolf_number'    => __('Wolf number'),
            'beck_number'    => __('Beck number'),
            'cv_number'      => __('Classification value (CV)'),
            'sn_number'      => __('Pettis number (SN)'),
            'is_number'      => __('Inter-Sol number (IS)'),
        ];
    }

    /** The Wolf number of the counts, or null when one of them is missing. */
    public static function wolf(mixed $groups, mixed $spots): ?int
    {
        return is_numeric($groups) && is_numeric($spots) ? 10 * (int) $groups + (int) $spots : null;
    }

    /**
     * Why the values contradict each other (every group has at least one
     * spot, and a Wolf number given next to the counts has to be theirs), as
     * the field and the message; null when they agree.
     *
     * @param  array<string, mixed>  $values  valid by rules()
     * @return array{0: string, 1: string}|null
     */
    public static function contradiction(array $values): ?array
    {
        $groups = $values['sunspot_groups'] ?? null;
        $spots  = $values['sunspots']       ?? null;
        $wolf   = self::wolf($groups, $spots);
        if ($wolf === null) {
            return null;
        }
        if ((int) $spots < (int) $groups || ((int) $groups === 0 && (int) $spots > 0)) {
            return ['sunspots', __('Every sunspot belongs to a group and every group has at least one spot: a single spot counts as one group and one spot.')];
        }
        $given = $values['wolf_number'] ?? null;
        if (is_numeric($given) && abs((float) $given - $wolf) > 0.01) {
            return ['wolf_number', __('The Wolf number of :groups groups and :spots spots is :wolf (10 × groups + spots), not :given.', ['groups' => (int) $groups, 'spots' => (int) $spots, 'wolf' => $wolf, 'given' => (float) $given])];
        }

        return null;
    }

    /**
     * Stores the values with the observation, replacing those it has, or
     * deletes them when none is given.
     *
     * @param  array<string, mixed>  $values
     */
    public static function saveFor(int $observationId, array $values): void
    {
        $row = [];
        foreach (self::FIELDS as $field) {
            $value       = $values[$field] ?? null;
            $row[$field] = is_numeric($value) ? (isset(self::COUNTS[$field]) ? (int) $value : round((float) $value, 1)) : null;
        }
        $row['wolf_number'] = self::wolf($row['sunspot_groups'], $row['sunspots']) ?? $row['wolf_number'];

        if (array_filter($row, fn ($value) => $value !== null) === []) {
            self::whereKey($observationId)->delete();

            return;
        }

        self::updateOrCreate(['observation_id' => $observationId], $row);
    }

    /**
     * The values as the API and the MCP server give them, null when not given.
     *
     * @return array<string, int|float|null>
     */
    public function values(): array
    {
        return $this->only(self::FIELDS);
    }

    /**
     * The activity numbers in short ("Wolf 45 · Beck 312"), else the counts,
     * for the cards.
     */
    public function summary(): string
    {
        $parts = [];
        foreach (['wolf_number' => 'Wolf', 'beck_number' => 'Beck', 'cv_number' => 'CV', 'sn_number' => 'SN', 'is_number' => 'IS'] as $field => $name) {
            if ($this->{$field} !== null) {
                $parts[] = $name . ' ' . $this->{$field};
            }
        }
        if ($parts === []) {
            foreach (array_keys(self::COUNTS) as $field) {
                if ($this->{$field} !== null) {
                    $parts[] = self::labels()[$field] . ': ' . $this->{$field};
                }
            }
        }

        return implode(' · ', $parts);
    }

    public function observation(): BelongsTo
    {
        return $this->belongsTo(Observation::class);
    }
}

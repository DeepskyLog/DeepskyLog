<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The kinds of solar system objects an observing goal or challenge can count,
 * next to the catalogs and observing lists of ObjectSources: a source is
 * ['key' => 'solar:planets', 'type' => 'solar', 'solar_system' => 'planets'].
 * The objects are matched on their name, which no two objects of these tables
 * (nor a deep-sky object) share.
 */
class SolarSystemSources
{
    /**
     * Per kind the tables, with the lunar feature type. NEEDS_TARGET kinds
     * have no "all": DeepskyLog's comets and asteroids are not a fixed set,
     * and the lunar features include those on the far side.
     */
    public const KINDS = [
        'planets' => ['planets'],
        'galilean_moons' => ['moons'],
        'moons' => ['moons'],
        'lunar_features' => ['lunar_features'],
        'lunar_craters' => ['lunar_features', 'crater'],
        'lunar_seas' => ['lunar_features', 'mare'],
        'lunar_mountains' => ['lunar_features', 'mountain'],
        'comets' => ['cometobjects'],
        'asteroids' => ['asteroids'],
        'solar_system' => ['planets', 'moons', 'cometobjects', 'asteroids'],
    ];

    private const NEEDS_TARGET = ['lunar_features', 'lunar_craters', 'lunar_seas', 'lunar_mountains', 'comets', 'asteroids', 'solar_system'];

    /** The kinds that grow when observers add objects, so a target may be above the number there is now. */
    private const GROWING = ['comets', 'asteroids', 'solar_system'];

    private const GALILEAN_MOONS = ['io', 'europa', 'ganymede', 'callisto'];

    public static function needsTarget(?string $kind): bool
    {
        return in_array($kind, self::NEEDS_TARGET, true);
    }

    public static function grows(?string $kind): bool
    {
        return in_array($kind, self::GROWING, true);
    }

    /** The source of this kind, null for an unknown one. */
    public static function source(?string $kind): ?array
    {
        return isset(self::KINDS[$kind ?? '']) ? [
            'key' => 'solar:' . $kind,
            'type' => 'solar',
            'solar_system' => $kind,
            'short_label' => self::label($kind),
            'label' => self::label($kind),
        ] : null;
    }

    /** @return Collection<int, array<string, string>> */
    public static function options(): Collection
    {
        return collect(array_keys(self::KINDS))->map(fn (string $kind) => self::source($kind));
    }

    public static function find(string $key): ?array
    {
        return str_starts_with($key, 'solar:') ? self::source(substr($key, 6)) : null;
    }

    public static function label(string $kind): string
    {
        return match ($kind) {
            'planets' => __('Planets'),
            'galilean_moons' => __('Galilean moons of Jupiter'),
            'moons' => __('Moons of the planets'),
            'lunar_features' => __('Lunar features'),
            'lunar_craters' => __('Lunar craters'),
            'lunar_seas' => __('Lunar seas, bays and lakes'),
            'lunar_mountains' => __('Lunar mountains'),
            'comets' => __('Comets'),
            'asteroids' => __('Asteroids'),
            default => __('Sun, Moon, planets, moons, comets and asteroids'),
        };
    }

    /** "all planets" or "10 lunar features", for the title of a goal. */
    public static function phrase(string $kind, ?int $count): string
    {
        if ($count === null) {
            return match ($kind) {
                'planets' => __('all planets'),
                'galilean_moons' => __('all Galilean moons of Jupiter'),
                'moons' => __('all moons of the planets'),
                default => self::label($kind),
            };
        }

        $replace = ['count' => $count];

        return match ($kind) {
            'planets' => trans_choice(':count planet|:count planets', $count, $replace),
            'galilean_moons' => trans_choice(':count Galilean moon of Jupiter|:count Galilean moons of Jupiter', $count, $replace),
            'moons' => trans_choice(':count moon of the planets|:count moons of the planets', $count, $replace),
            'lunar_features' => trans_choice(':count lunar feature|:count lunar features', $count, $replace),
            'lunar_craters' => trans_choice(':count lunar crater|:count lunar craters', $count, $replace),
            'lunar_seas' => trans_choice(':count lunar sea, bay or lake|:count lunar seas, bays or lakes', $count, $replace),
            'lunar_mountains' => trans_choice(':count lunar mountain|:count lunar mountains', $count, $replace),
            'comets' => trans_choice(':count comet|:count comets', $count, $replace),
            'asteroids' => trans_choice(':count asteroid|:count asteroids', $count, $replace),
            default => trans_choice(':count solar system object|:count solar system objects', $count, $replace),
        };
    }

    /**
     * The objects of the kind, as ObjectSources::objects() gives them.
     *
     * @return Collection<int, array{object_name: string, display_name: string, slug: string}>
     */
    public static function objects(string $kind): Collection
    {
        [$tables, $featureType] = match (true) {
            ! isset(self::KINDS[$kind]) => [[], null],
            self::KINDS[$kind][0] === 'lunar_features' => [['lunar_features'], self::KINDS[$kind][1] ?? null],
            default => [self::KINDS[$kind], null],
        };

        return collect($tables)->flatMap(fn (string $table) => DB::table($table)
            // The Earth is no target; the Sun and Moon only count as solar system objects
            ->when($table === 'planets', fn ($query) => $query->whereNotIn('slug', $kind === 'planets' ? ['earth', 'sun'] : ['earth']))
            ->when($kind === 'moons', fn ($query) => $query->where('slug', '!=', 'moon'))
            ->when($kind === 'galilean_moons', fn ($query) => $query->whereIn('slug', self::GALILEAN_MOONS))
            ->when($featureType !== null, fn ($query) => $query->where('feature_type', $featureType))
            ->orderBy($table === 'planets' || $table === 'moons' ? 'id' : 'name')
            ->get(['name', 'slug'])
            ->map(fn ($row) => [
                'object_name' => (string) $row->name,
                'display_name' => (string) $row->name,
                'slug' => (string) ($row->slug ?: Str::slug((string) $row->name)),
            ]))
            ->values();
    }
}

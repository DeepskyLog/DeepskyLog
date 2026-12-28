<?php

namespace App\Services\Atmosphere;

use App\Models\AtmosphericPhenomenon;
use App\Models\Observation;
use App\Models\SearchIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The atmospheric phenomena observers can record: halos, sun dogs, rainbows,
 * coronas, twilight colours, aurora, noctilucent clouds, ...
 *
 * KINDS is the list, in the order it is shown. The names, other names and
 * descriptions are in resources/lang/{language}/atmosphere.php. The English
 * name is the canonical one: it is what `atmospheric_phenomena` and the
 * observations (target_type TARGET_TYPE, target_table TABLE, target_key the
 * slug, target_name) hold, and its Str::slug() is the slug. A new phenomenon
 * needs an entry here, its texts in every language, and sync() (which
 * search:reindex runs).
 */
class AtmosphericPhenomena
{
    public const TARGET_TYPE = Observation::TYPE_ATMOSPHERIC;

    public const TABLE = 'atmospheric_phenomena';

    /** The source_type of the main rows in the search index, shown with DeepskyType::label(). */
    public const SEARCH_TYPE = 'Atmospheric phenomenon';

    /** @var array<string, list<string>> the slugs per kind */
    public const KINDS = [
        'ice' => [
            'halo-display', '22-halo', '46-halo', 'odd-radius-halo', 'lunar-halo', 'sun-dog', 'moon-dog', '120-parhelion',
            'parhelic-circle', 'upper-tangent-arc', 'lower-tangent-arc', 'circumscribed-halo', 'parry-arc',
            'circumzenithal-arc', 'circumhorizontal-arc', 'supralateral-arc', 'infralateral-arc', 'lowitz-arc',
            'sun-pillar', 'light-pillar', 'subsun', 'anthelion', 'anthelic-arcs', 'heliac-arc', 'kern-arc',
        ],
        'droplets' => [
            'rainbow', 'secondary-rainbow', 'supernumerary-rainbow', 'reflected-light-rainbow', 'red-rainbow', 'fogbow',
            'moonbow', 'cloud-corona', 'lunar-corona', 'cloud-iridescence', 'glory', 'brocken-spectre', 'heiligenschein',
        ],
        'light' => [
            'green-flash', 'blue-flash', 'inferior-mirage', 'superior-mirage', 'fata-morgana', 'crepuscular-rays',
            'anticrepuscular-rays', 'belt-of-venus', 'purple-light', 'alpenglow', 'blue-sun-or-moon', 'bishops-ring',
        ],
        'high' => ['aurora', 'steve', 'noctilucent-clouds', 'airglow', 'polar-stratospheric-clouds', 'red-sprite'],
    ];

    /** The shortest search text the names of the phenomena are searched for. */
    private const MIN_SEARCH_LENGTH = 3;

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_merge(...array_values(self::KINDS));
    }

    public static function exists(?string $slug): bool
    {
        return $slug !== null && in_array($slug, self::slugs(), true);
    }

    public static function kindOf(string $slug): ?string
    {
        foreach (self::KINDS as $kind => $slugs) {
            if (in_array($slug, $slugs, true)) {
                return $kind;
            }
        }

        return null;
    }

    public static function kindLabel(string $kind): string
    {
        return self::texts('kinds')[$kind] ?? $kind;
    }

    /** The canonical (English) name. */
    public static function name(string $slug): string
    {
        return self::texts('names', 'en')[$slug] ?? $slug;
    }

    /** The name in the language of the site. */
    public static function label(string $slug): string
    {
        return self::texts('names')[$slug] ?? self::name($slug);
    }

    public static function description(string $slug): string
    {
        return self::texts('descriptions')[$slug] ?? '';
    }

    /**
     * All names of a phenomenon: the names and other names in the given
     * languages (by default all of them), the canonical name first.
     *
     * @param  list<string>|null  $locales
     * @return list<string>
     */
    public static function namesOf(string $slug, ?array $locales = null): array
    {
        $names = [self::name($slug)];
        foreach ($locales ?? self::locales() as $locale) {
            $names[] = self::texts('names', $locale)[$slug] ?? '';
            array_push($names, ...(self::texts('aliases', $locale)[$slug] ?? []));
        }

        return array_values(array_filter(array_intersect_key($names, array_unique(array_map(mb_strtolower(...), $names)))));
    }

    /** The slug of the phenomenon with exactly this name, other name or slug, in any language. */
    public static function slugFor(string $name): ?string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
        if ($name === '') {
            return null;
        }

        return self::exists($name) ? $name : (self::slugsByName()[$name] ?? null);
    }

    /**
     * The phenomena one of whose names starts with the text, or has a word
     * that does in its canonical name or its name in the language of the site:
     * "bijzon", "tangent" and "halo" all find something. Nothing for the name
     * of the Sun, the Moon or a planet, which many of these names hold.
     *
     * @return list<string>
     */
    public static function slugsMatching(string $text): array
    {
        $text = mb_strtolower(trim($text, " \t\n\r%*"));
        if (mb_strlen($text) < self::MIN_SEARCH_LENGTH || self::isBody($text)) {
            return [];
        }

        $slugs = [];
        foreach (self::slugsByName() as $name => $slug) {
            if (str_starts_with((string) $name, $text)) {
                $slugs[$slug] = true;
            }
        }
        foreach (self::slugs() as $slug) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($text, '/').'/iu', self::name($slug)."\n".self::label($slug))) {
                $slugs[$slug] = true;
            }
        }

        return array_map(strval(...), array_keys($slugs));
    }

    /** Whether the text is the name of the Sun, the Moon or a planet, in English or in the language of the site. */
    private static function isBody(string $text): bool
    {
        foreach (['Sun', 'Moon', 'Mercury', 'Venus', 'Earth', 'Mars', 'Jupiter', 'Saturn', 'Uranus', 'Neptune', 'Pluto'] as $body) {
            if ($text === mb_strtolower($body) || $text === mb_strtolower(__($body))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fill the table and the search index from the list. Safe to run again.
     */
    public static function sync(): void
    {
        DB::transaction(function () {
            $now = now()->toDateTimeString();
            foreach (self::KINDS as $kind => $slugs) {
                foreach ($slugs as $slug) {
                    AtmosphericPhenomenon::updateOrCreate(['slug' => $slug], ['name' => self::name($slug), 'kind' => $kind]);
                }
            }

            $rows = self::searchIndexRows($now);
            DB::table('search_index')->where('source_table', self::TABLE)->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('search_index')->insert($chunk);
            }
        });
        SearchIndex::markUniqueNames(array_column(self::searchIndexRows(''), 'name'));
    }

    /**
     * The rows of the search index: the name, and the other names and
     * translations as aliases.
     *
     * @return list<array<string, mixed>>
     */
    private static function searchIndexRows(string $now): array
    {
        $rows = [];
        foreach (AtmosphericPhenomenon::orderBy('id')->get(['id', 'name', 'slug']) as $phenomenon) {
            foreach (self::namesOf($phenomenon->slug) as $i => $name) {
                $rows[] = [
                    'name' => $name,
                    'name_normalized' => mb_strtolower($name),
                    'source_table' => self::TABLE,
                    'source_pk' => (string) $phenomenon->id,
                    'display_name' => $phenomenon->name,
                    'source_type' => $i === 0 ? self::SEARCH_TYPE : 'alias',
                    'created_at' => $now ?: null,
                    'updated_at' => $now ?: null,
                ];
            }
        }

        return $rows;
    }

    /** @return array<string, string> slug per lower-case name; a name two phenomena share is the first one's */
    private static function slugsByName(): array
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            // The canonical names first, so a translation never takes one over
            foreach ([['en'], self::locales()] as $locales) {
                foreach (self::slugs() as $slug) {
                    foreach (self::namesOf($slug, $locales) as $name) {
                        $names[mb_strtolower($name)] ??= $slug;
                    }
                }
            }
        }

        return $names;
    }

    /** @return list<string> */
    public static function locales(): array
    {
        return array_map(fn (string $file) => basename(dirname($file)), glob(lang_path('*/atmosphere.php')) ?: []);
    }

    /** @return array<string, mixed> */
    private static function texts(string $group, ?string $locale = null): array
    {
        $texts = Lang::get('atmosphere.'.$group, [], $locale);

        return is_array($texts) ? $texts : (array) Lang::get('atmosphere.'.$group, [], 'en');
    }
}

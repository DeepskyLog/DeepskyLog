<?php

use App\Services\Atmosphere\AtmosphericPhenomena;
use Illuminate\Support\Str;

// The names, aliases and descriptions of the halos, rainbows, ... are kept by
// hand in resources/lang/<lang>/atmosphere.php.

function atmosphereTexts(string $language): array
{
    return require __DIR__ . "/../../resources/lang/{$language}/atmosphere.php";
}

it('names and describes every phenomenon in every language', function (string $language) {
    $slugs = array_merge(...array_values(AtmosphericPhenomena::KINDS));
    $texts = atmosphereTexts($language);

    expect($slugs)->toBe(array_values(array_unique($slugs)));
    foreach (['names', 'descriptions'] as $group) {
        expect(array_map('strval', array_keys($texts[$group])))->toEqualCanonicalizing($slugs)
            ->and(array_filter($texts[$group], fn ($text) => trim($text) === ''))->toBe([]);
    }
    expect(array_diff(array_keys($texts['aliases']), $slugs))->toBe([])
        ->and(array_keys($texts['kinds']))->toEqualCanonicalizing(array_keys(AtmosphericPhenomena::KINDS));
})->with(['en', 'nl', 'fr', 'de', 'es', 'sv']);

it('has the slug of its English name', function () {
    foreach (atmosphereTexts('en')['names'] as $slug => $name) {
        expect(Str::slug($name))->toBe((string) $slug);
    }
});

it('gives a name to one phenomenon only', function () {
    $owner = [];
    foreach (['en', 'nl', 'fr', 'de', 'es', 'sv'] as $language) {
        $texts = atmosphereTexts($language);
        foreach ($texts['names'] as $slug => $name) {
            foreach ([$name, ...(array) ($texts['aliases'][$slug] ?? [])] as $text) {
                $key = mb_strtolower($text);
                expect($owner[$key] ?? $slug)->toBe($slug, "{$text} ({$language}) names two phenomena");
                $owner[$key] = $slug;
            }
        }
    }
});

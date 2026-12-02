<?php

namespace App\Services;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A Stellarium single observing list (.sol, the JSON file of Stellarium's
 * Observing list dialog, version 2.1), which its Import button reads, for the
 * exports of observing lists and nearby objects. Stellarium finds each object
 * by its designation; the deep-sky objects also carry their J2000 position,
 * which Stellarium uses for an object it does not know. Moving targets carry
 * only their name.
 */
class StellariumList
{
    /** Object types Stellarium shows as a star rather than a nebula. */
    private const STAR_TYPES = ['DS', 'AA1STAR', 'AA2STAR', 'AA3STAR', 'AA4STAR', 'AA8STAR'];

    /** @var list<array<string, mixed>> */
    private array $objects = [];

    /** @var array<string, true> */
    private array $written = [];

    /**
     * Add a deep-sky object: RA in hours, declination in degrees, the
     * magnitude as the objects table stores it and `objects.con` (AND, UMA).
     */
    public function addDeepsky(string $designation, ?string $displayName, ?string $type, ?string $typeName, mixed $raHours, mixed $decDeg, mixed $mag = null, ?string $con = null): bool
    {
        $object = $this->entry('objects', $designation, $displayName, $typeName ?? '');
        if ($object === null) {
            return false;
        }

        if (in_array(strtoupper(trim((string) $type)), self::STAR_TYPES, true)) {
            $object['type'] = 'Star';
        }
        if (is_numeric($raHours) && is_numeric($decDeg)) {
            $object['ra'] = self::formatRa((float) $raHours);
            $object['dec'] = self::formatDec((float) $decDeg);
        }
        if (is_numeric($mag) && (float) $mag !== 99.9 && (float) $mag !== 0.0) {
            $object['magnitude'] = number_format((float) $mag, 2, '.', '');
        }
        $object['constellation'] = self::constellation((string) $con);

        $this->objects[] = $object;

        return true;
    }

    /** Add a moving target (planet, moon, comet, asteroid, lunar feature) by name. */
    public function addBody(string $table, string $designation, ?string $displayName = null, ?string $typeName = null): bool
    {
        $object = $this->entry(strtolower($table), $designation, $displayName, $typeName ?? '');
        if ($object === null) {
            return false;
        }
        $object['type'] = 'Planet';
        $this->objects[] = $object;

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function objects(): array
    {
        return $this->objects;
    }

    public function toJson(string $name, ?string $description = null): string
    {
        $created = now()->format('Y-m-d H:i:s');
        $olud = '{' . Str::uuid()->toString() . '}';
        $document = [
            'defaultListOlud' => '',
            'observingLists' => [
                $olud => [
                    'name' => $name,
                    'description' => trim(html_entity_decode(strip_tags((string) $description), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'sorting' => '',
                    'creation date' => $created,
                    'last edit' => $created,
                    'objects' => $this->objects,
                ],
            ],
            'shortName' => 'Observing list for Stellarium',
            'version' => '2.1',
        ];

        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    public function download(string $name, string $filename, ?string $description = null): StreamedResponse
    {
        $content = $this->toJson($name, $description);

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $filename, ['Content-Type' => 'application/json']);
    }

    /** RA in hours as Stellarium writes it (StelUtils::radToHmsStr): 0h42m44.3s. */
    public static function formatRa(float $hours): string
    {
        $tenths = (int) round(fmod(fmod($hours, 24.0) + 24.0, 24.0) * 36000.0) % 864000;

        return sprintf('%dh%02dm%04.1fs', intdiv($tenths, 36000), intdiv($tenths % 36000, 600), ($tenths % 600) / 10);
    }

    /** Declination in degrees as Stellarium writes it (StelUtils::radToDmsStr): +41°16'09". */
    public static function formatDec(float $degrees): string
    {
        $seconds = (int) round(abs($degrees) * 3600.0);

        return sprintf("%s%d°%02d'%02d\"", $degrees < 0 ? '-' : '+', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /** The IAU abbreviation of objects.con (AND, UMA) as Stellarium writes it (And, UMa). */
    public static function constellation(string $con): string
    {
        $con = trim($con);
        $mixed = ['CMA' => 'CMa', 'CMI' => 'CMi', 'CVN' => 'CVn', 'CRA' => 'CrA', 'CRB' => 'CrB', 'LMI' => 'LMi', 'PSA' => 'PsA', 'TRA' => 'TrA', 'UMA' => 'UMa', 'UMI' => 'UMi'];

        return $mixed[strtoupper($con)] ?? ucfirst(strtolower($con));
    }

    /** @return array<string, mixed>|null */
    private function entry(string $table, string $designation, ?string $displayName, string $typeName): ?array
    {
        $designation = trim($designation);
        if ($designation === '' || isset($this->written[$table . '|' . $designation])) {
            return null;
        }
        $this->written[$table . '|' . $designation] = true;
        $name = trim((string) ($displayName ?? $designation));

        return [
            'designation' => $designation,
            'name' => $name,
            'nameI18n' => $name,
            'type' => 'Nebula',
            'objtype' => trim($typeName),
            'ra' => '',
            'dec' => '',
            'magnitude' => '',
            'constellation' => '',
            'jd' => 0,
            'location' => '',
            'landscapeID' => '',
            'fov' => 0,
            'isVisibleMarker' => false,
        ];
    }
}

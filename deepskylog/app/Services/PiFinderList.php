<?php

namespace App\Services;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An observing list in the native format of the PiFinder (`.pifinder`,
 * version 1: docs/ax/catalog/obslist-formats in the PiFinder repository, read
 * by its firmware from June 2026), for the exports of observing lists, search
 * results and nearby objects.
 *
 * Every object is a coordinate entry, never a catalog-keyed one: the PiFinder
 * first resolves a coordinate entry by its name in its own catalogs (M 31,
 * NGC 7000, Sh 2-91) and only falls back to our J2000 position, type,
 * magnitude and size for an object it does not know, whereas a catalog-keyed
 * entry it cannot resolve is dropped. Planets and comets carry RA and Dec 0,
 * so the PiFinder finds them by name (it calculates their positions itself)
 * and skips them otherwise; lunar features and asteroids, which it cannot
 * find, are left out.
 */
class PiFinderList
{
    /**
     * DeepskyLog's object types as the type codes of the PiFinder
     * (`OBJ_TYPES` of its obj_types.py). A code outside that set gets no
     * symbol on the PiFinder and is hidden by its Type filter.
     */
    public const TYPES = [
        'GALXY' => 'Gx', 'GALCL' => 'Gx', 'QUASR' => 'Gx',
        'OPNCL' => 'OC', 'LMCOC' => 'OC', 'SMCOC' => 'OC',
        'GLOCL' => 'Gb', 'GXAGC' => 'Gb', 'LMCGC' => 'Gb', 'SMCGC' => 'Gb',
        'GACAN' => 'C+N', 'LMCCN' => 'C+N', 'SMCCN' => 'C+N',
        'PLNNB' => 'PN',
        'EMINB' => 'Nb', 'REFNB' => 'Nb', 'BRTNB' => 'Nb', 'HII' => 'Nb', 'SNREM' => 'Nb',
        'WRNEB' => 'Nb', 'GXADN' => 'Nb', 'LMCDN' => 'Nb', 'SMCDN' => 'Nb',
        'DRKNB' => 'DN',
        'ASTER' => 'Ast', 'AA4STAR' => 'Ast', 'AA8STAR' => 'Ast',
        'AA1STAR' => '*', 'SNOVA' => '*',
        'DS' => 'D*', 'AA2STAR' => 'D*',
        'AA3STAR' => '***',
    ];

    /** @var list<array<string, mixed>> */
    private array $objects = [];

    /** @var array<string, true> */
    private array $written = [];

    /**
     * Add a deep-sky object: its type code, RA in hours, declination in
     * degrees, and the magnitude and sizes (arcseconds) as the objects table
     * stores them. Returns false for an object already added or without a
     * position.
     */
    public function addDeepsky(string $name, ?string $type, mixed $raHours, mixed $decDeg, mixed $mag = null, mixed $diam1 = null, mixed $diam2 = null, mixed $pa = null, ?string $notes = null): bool
    {
        $name = self::plain($name);
        if ($name === '' || ! is_numeric($raHours) || ! is_numeric($decDeg) || isset($this->written['objects|' . $name])) {
            return false;
        }
        $this->written['objects|' . $name] = true;

        $code = self::TYPES[strtoupper(trim((string) $type))] ?? '?';
        $ra = round(fmod((float) $raHours * 15.0 + 360.0, 360.0), 5);
        $object = [
            'name' => $name,
            'obj_type' => $code,
            'ra' => $ra >= 360.0 ? 0.0 : $ra,
            'dec' => round((float) $decDeg, 5),
        ];
        if (is_numeric($mag) && (float) $mag !== 99.9 && (float) $mag !== 0.0) {
            $object['mag'] = round((float) $mag, 2);
        }
        // A double star stores its separation in diam1, not a size.
        $major = is_numeric($diam1) ? (float) $diam1 : 0.0;
        $minor = is_numeric($diam2) ? (float) $diam2 : 0.0;
        if ($major > 0 && $code !== 'D*' && $code !== '***') {
            $extents = ['shape' => $minor > 0 && $minor < $major ? [round($major, 1), round($minor, 1)] : [round($major, 1)]];
            // 999 is the objects table's unknown position angle.
            if (count($extents['shape']) === 2 && is_numeric($pa) && (float) $pa > 0 && (float) $pa < 360) {
                $extents['position_angle'] = (float) $pa;
            }
            $object['extents'] = $extents;
        }
        $this->addNotes($object, $notes);
        $this->objects[] = $object;

        return true;
    }

    /**
     * Add a target of another table of `search_index` by name: planets and
     * moons, and comets. Other tables (lunar features, asteroids) are left out.
     */
    public function addBody(string $table, string $name, ?string $notes = null): bool
    {
        $code = match (strtolower($table)) {
            'planets', 'moons' => 'Pla',
            'cometobjects' => 'CM',
            default => null,
        };
        $name = self::plain($name);
        if ($code === null || $name === '' || isset($this->written[$table . '|' . $name])) {
            return false;
        }
        $this->written[$table . '|' . $name] = true;

        $object = ['name' => $name, 'obj_type' => $code, 'ra' => 0.0, 'dec' => 0.0];
        $this->addNotes($object, $notes);
        $this->objects[] = $object;

        return true;
    }

    /**
     * Add a row of the object searches (`search_index.*` with the object's
     * `obj_name`, `obj_type`, `obj_ra`, `obj_decl`, `mag`, `diam1`, `diam2`,
     * `pa`), as the observing list and search exports read them.
     */
    public function addSearchRow(object $row, ?string $notes = null): bool
    {
        $table = strtolower(trim((string) ($row->source_table ?? '')));
        if ($table === 'objects') {
            return $this->addDeepsky(
                (string) ($row->obj_name ?? $row->name ?? ''), $row->obj_type ?? null, $row->obj_ra ?? null, $row->obj_decl ?? null,
                $row->mag ?? null, $row->diam1 ?? null, $row->diam2 ?? null, $row->pa ?? null, $notes,
            );
        }

        return $this->addBody($table, (string) ($row->name ?? $row->display_name ?? ''), $notes);
    }

    /** @return list<array<string, mixed>> */
    public function objects(): array
    {
        return $this->objects;
    }

    public function toJson(string $name): string
    {
        $document = [
            'version' => 1,
            'name' => self::plain($name),
            'epoch' => 'J2000',
            'objects' => $this->objects,
        ];

        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }

    public function download(string $name, string $filename): StreamedResponse
    {
        $content = $this->toJson($name);

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $filename, ['Content-Type' => 'application/json']);
    }

    /** @param array<string, mixed> $object */
    private function addNotes(array &$object, ?string $notes): void
    {
        $notes = trim((string) preg_replace('/\s+/u', ' ', self::plain(strip_tags((string) $notes))));
        if ($notes !== '') {
            $object['notes'] = $notes;
        }
    }

    private static function plain(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}

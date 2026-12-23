<?php

namespace App\Console\Commands;

use App\Services\DeepskyObjectCreator;
use App\Services\ObjectSearchIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\ResponseCache\Facades\ResponseCache;

/**
 * Repair the LDN dark nebulae with Lynds's own catalogue (1962, VizieR
 * VII/7A, database/ldn.csv: position J2000, area in square degrees, opacity
 * class).
 *
 * - Sizes: the import of the LDN stored the side of a square of the cloud's
 *   area in arcminutes (LDN 1: 13.9) as arcseconds, 60 times too small; some
 *   got the size of a Barnard object in the cloud in the same wrong unit, or
 *   a placeholder (0.1, 99.9, 132). An object of at most MAX_WRONG_DIAMETER
 *   and less than half the size of its area gets that size. Larger ones,
 *   entered in arcseconds, are left alone.
 * - Magnitudes (only with --drop-magnitudes): the import gave each object a
 *   magnitude for its opacity class (16.8 for 1 to 14 for 6). A dark nebula has no
 *   magnitude, and over its real size this one makes every LDN object
 *   "not visible"; it becomes unknown, as that of the Barnard objects.
 * - Positions far from Lynds's are listed, and only moved when named with
 *   --move: some may be deliberate. "sign" names those with the wrong sign of
 *   the declination (LDN 591 at +0° 47' instead of -0° 47').
 *
 * The stored metrics of the objects it changes are deleted. Safe to run more
 * than once; run it after an SQL import.
 */
class RepairDarkNebulae extends Command
{
    /** The largest stored diameter (arcseconds) that can be the wrong unit: the largest number of the import is 144. */
    public const MAX_WRONG_DIAMETER = 150.0;

    /** A position is doubtful from this distance (arcminutes) to Lynds's, or half the size of a larger cloud. */
    public const DOUBTFUL_ARCMIN = 15.0;

    /** Closer than this (arcminutes) with the other sign of the declination, the sign is wrong. */
    private const MIRRORED_ARCMIN = 8.0;

    private const UNKNOWN_MAGNITUDE = 99.9;

    protected $signature = 'objects:repair-dark-nebulae
        {--apply : Write the changes to the database}
        {--drop-magnitudes : Also make the magnitudes unknown, which the import derived from the opacity class}
        {--move= : Move these objects to the position of Lynds, separated by commas ("LDN 1630,LDN 1547"); "sign" for those with the wrong sign of the declination, "all" for all that are listed}';

    protected $description = 'Repair the sizes of the LDN dark nebulae, stored in arcminutes as arcseconds, from Lynds\'s catalogue';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to write the changes.');
        }

        $catalogue = self::catalogue();
        $sizes     = $magnitudes = $doubtful = [];
        foreach (DB::table('objects')->where('name', 'like', 'LDN %')->orderBy('name')->get(['name', 'ra', 'decl', 'mag', 'diam1', 'diam2']) as $object) {
            if ((float) $object->mag < 99) {
                $magnitudes[$object->name] = $object;
            }
            $lynds = $catalogue[substr($object->name, 4)] ?? null;
            if ($lynds === null) {
                continue;
            }
            $size = round(sqrt($lynds['area']) * 3600, 1);
            if ((float) $object->diam1 <= self::MAX_WRONG_DIAMETER && (float) $object->diam1 < $size / 2) {
                $sizes[$object->name] = ['old' => (float) $object->diam1, 'new' => $size];
            }
            $offset = RepairNebulaPositions::separationArcmin((float) $object->ra, (float) $object->decl, $lynds['ra'], $lynds['decl']);
            if ($offset > max(self::DOUBTFUL_ARCMIN, $size / 120)) {
                $mirrored                = RepairNebulaPositions::separationArcmin((float) $object->ra, -(float) $object->decl, $lynds['ra'], $lynds['decl']);
                $doubtful[$object->name] = ['sign' => $mirrored <= self::MIRRORED_ARCMIN, 'from' => [(float) $object->ra, (float) $object->decl], 'to' => [$lynds['ra'], $lynds['decl']], 'offset' => $offset];
            }
        }

        $moves = $this->moves($doubtful);

        if ($this->output->isVerbose() && $sizes !== []) {
            $this->table(['Object', 'Size (")', 'New size (")', 'New size (\')'], array_map(
                fn (string $name, array $size) => [$name, $size['old'], $size['new'], round($size['new'] / 60, 1)],
                array_keys($sizes),
                $sizes
            ));
        }
        if ($doubtful !== []) {
            uasort($doubtful, fn (array $a, array $b) => $b['offset'] <=> $a['offset']);
            $this->line('');
            $this->warn('Far from the position of Lynds ('.count($doubtful).'); --move moves them:');
            $this->table(['Object', 'DeepskyLog', 'Lynds', 'Offset (\')', 'Sign', ''], array_map(fn (string $name, array $d) => [
                $name, sprintf('%.4fh %+.3f°', ...$d['from']), sprintf('%.4fh %+.3f°', ...$d['to']), round($d['offset']), $d['sign'] ? 'wrong' : '', isset($moves[$name]) ? 'move' : '',
            ], array_keys($doubtful), $doubtful));
        }

        $drop = (bool) $this->option('drop-magnitudes');
        $this->line('');
        $this->info(count($sizes).' sizes to repair.');
        $this->info(count($magnitudes).' magnitudes, derived from the opacity class,'.($drop ? ' to make unknown.' : ' left as they are without --drop-magnitudes.'));
        $this->info(count($moves).' objects to move.');

        if ($apply) {
            self::apply($sizes, $drop ? array_keys($magnitudes) : [], $moves);
            $this->info('Written; the contrast reserves of these objects are calculated again when needed.');
        }

        return self::SUCCESS;
    }

    /**
     * The listed objects --move names.
     *
     * @param  array<string, array<string, mixed>>  $doubtful
     * @return array<string, array<string, mixed>>
     */
    private function moves(array $doubtful): array
    {
        $names = array_filter(array_map('trim', explode(',', (string) $this->option('move'))));
        if ($names === ['all']) {
            return $doubtful;
        }
        if (in_array('sign', $names, true)) {
            $names = array_merge(array_diff($names, ['sign']), array_keys(array_filter($doubtful, fn (array $d) => $d['sign'])));
        }
        $unknown = array_diff($names, array_keys($doubtful));
        if ($unknown !== []) {
            $this->warn('Not moved, as not at a doubtful position (any more): '.implode(', ', $unknown));
        }

        return array_intersect_key($doubtful, array_flip($names));
    }

    /**
     * @param  array<string, array{old: float, new: float}>  $sizes
     * @param  list<string>  $magnitudes  the objects whose magnitude becomes unknown
     * @param  array<string, array<string, mixed>>  $moves
     */
    private static function apply(array $sizes, array $magnitudes, array $moves): void
    {
        $changes = [];
        foreach ($sizes as $name => $size) {
            $changes[$name] = ['diam1' => $size['new'], 'diam2' => 0.0];
        }
        foreach ($magnitudes as $name) {
            $changes[$name]['mag'] = self::UNKNOWN_MAGNITUDE;
        }
        foreach ($moves as $name => $move) {
            [$ra, $decl]    = $move['to'];
            $changes[$name] = array_merge($changes[$name] ?? [], ['ra' => $ra, 'decl' => $decl], DeepskyObjectCreator::coordinateDerivedFields($ra, $decl, 'repair dark nebulae'));
        }
        if ($changes === []) {
            return;
        }

        foreach (array_chunk($changes, 200, true) as $chunk) {
            DB::transaction(function () use ($chunk) {
                $rows = DB::table('objects')->whereIn('name', array_keys($chunk))->get(['name', 'mag', 'diam1', 'diam2'])->keyBy('name');
                foreach ($chunk as $name => $change) {
                    $new             = $change + (array) $rows[$name];
                    $known           = $new['mag'] > 0 && $new['mag'] < 99;
                    $change['SBObj'] = ($known ? DeepskyObjectCreator::surfaceBrightness((float) $new['mag'], (float) $new['diam1'], (float) $new['diam2']) : null) ?? -999;
                    DB::table('objects')->where('name', $name)->update($change + ['timestamp' => now()]);
                }
                DB::table('user_object_metrics')->whereIn('object_name', array_keys($chunk))->delete();
            });
        }
        foreach (array_keys($moves) as $name) {
            ObjectSearchIndex::syncObject($name);
        }
        ResponseCache::clear();
    }

    /**
     * Lynds's clouds by their number: J2000 position in hours and degrees,
     * area in square degrees.
     *
     * @return array<string, array{ra: float, decl: float, area: float}>
     */
    private static function catalogue(): array
    {
        $clouds = [];
        foreach (array_slice(file(database_path('ldn.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1) as $line) {
            [$number, $ra, $decl, $area] = explode(',', $line);
            $clouds[$number]             = ['ra' => (float) $ra, 'decl' => (float) $decl, 'area' => (float) $area];
        }

        return $clouds;
    }
}

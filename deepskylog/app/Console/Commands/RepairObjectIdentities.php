<?php

namespace App\Console\Commands;

use App\Models\Observation;
use App\Services\ObjectMerger;
use App\Services\ObjectSearchIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repair objects that are another object, another kind of object, or no
 * object at all, found by objects:repair-measurements as far too bright for
 * their size and checked against SIMBAD and the PGC (VizieR VII/237):
 *
 * - MERGES: duplicates, merged into the object they are (ObjectMerger), so
 *   their names become its alternative names. database/ldn_barnard.csv has
 *   the LDN dark nebulae that are a Barnard object DeepskyLog has too: Lynds
 *   (VizieR VII/7A) names just that Barnard object, or DeepskyLog did and the
 *   position agrees; at most 20' apart in the two catalogues (VII/220A), and
 *   the cloud not four times larger, as it then only contains the Barnard
 *   object (LDN 1630 and B 33); and some pairs checked by hand that are just
 *   outside these limits (LDN 705 is B 337 with its 17' extension) or at the
 *   same position under a number Lynds's catalogue lacks (LDN 1792);
 * - NAMES: alternative names that belong to another object, removed;
 * - PARTS: objects that are part of another one, linked in objectpartof;
 * - TYPES: objects of the wrong type;
 * - DELETES: objects that do not exist, deleted unless they have
 *   observations.
 *
 * Safe to run more than once; run it after an SQL import.
 */
class RepairObjectIdentities extends Command
{
    /** Duplicate => the object it is. */
    public const MERGES = [
        // the planetary nebula, which already has IC 1108 as alternative name
        'IC 1108' => 'NGC 5882',
        // 2' from NGC 3450 (PGC 32270)
        'MCG -03-28-004' => 'NGC 3450',
        // 2' from UGC 12889 (PGC 2), across 0h
        'MCG +08-01-018' => 'UGC 12889',
        // the same galaxy in the PGC (54470) and SIMBAD, stored as 14.5 mag and 6"
        'NGC 5906' => 'NGC 5907',
        // at the same position; Lynds's catalogue has no 1603
        'LDN 1603' => 'LDN 1602',
    ];

    /** Object => the alternative name of another object it has. */
    public const NAMES = [
        // LDN 1773 is B 67 (4' apart); B 59 is LDN 1746
        'B 59' => 'LDN 1773',
        // LDN 112 in Lynds's catalogue; LDN 91 is 35' away
        'B 75' => 'LDN 91',
        // 7.5° apart
        'B 152' => 'LDN 1152',
        // 66' apart, with LDN 1110 and 1111 at 8'
        'B 161' => 'LDN 1103',
        // a part of the other object, see PARTS
        'B 44'     => 'LDN 1712',
        'B 45'     => 'LDN 1744',
        'B 63'     => 'LDN 99',
        'B 97'     => 'LDN 435',
        'B 110'    => 'LDN 530',
        'B 144'    => 'LDN 857',
        'B 312'    => 'LDN 379',
        'NGC 2313' => 'LDN 1653',
    ];

    /** Object => the object it is part of. */
    public const PARTS = [
        'LDN 99'   => 'B 63',
        'LDN 379'  => 'B 312',
        'LDN 857'  => 'B 144',
        'LDN 1712' => 'B 44',
        'LDN 1744' => 'B 45',
        'B 97'     => 'LDN 435',
        'B 107'    => 'LDN 530',
        'B 110'    => 'LDN 530',
        // the reflection nebula in the dark cloud
        'NGC 2313' => 'LDN 1653',
    ];

    /** Object => its type. */
    public const TYPES = [
        // a galactic nebula in SIMBAD (1.4' × 1.2'), in the Milky Way in Serpens
        'MCG +01-48-001' => 'BRTNB',
    ];

    /** Objects that do not exist. */
    public const DELETES = [
        // in neither SIMBAD nor the PGC
        'KAZ 50',
    ];

    protected $signature = 'objects:repair-identities
        {--apply : Write the changes to the database}';

    protected $description = 'Merge duplicate objects, remove wrong names, correct wrong types and delete objects that do not exist';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to write the changes.');
        }

        $exists = fn (string $name) => DB::table('objects')->where('name', $name)->exists();
        $rows   = [];

        foreach (self::NAMES as $name => $wrong) {
            $row = DB::table('objectnames')->where('objectname', $name)->where('altname', $wrong);
            if (! $exists($name) || ! $row->exists()) {
                continue;
            }
            $rows[] = ['Remove name', $name, $wrong, ''];
            if ($apply) {
                $slugs = $row->pluck('slug')->all();
                $row->delete();
                ObjectSearchIndex::syncObject($name);
                // the name leads to its own object again
                ObjectSearchIndex::syncObject($wrong, $slugs);
            }
        }

        foreach (self::merges() as $duplicate => $into) {
            if (! $exists($duplicate)) {
                continue;
            }
            if (! $exists($into)) {
                $this->warn("{$into} is not there: {$duplicate} is not merged.");

                continue;
            }
            $rows[] = ['Merge', $duplicate, $into, $this->references($duplicate)];
            if ($apply) {
                ObjectMerger::merge($duplicate, $into);
            }
        }

        foreach (self::PARTS as $part => $whole) {
            if (! $exists($part) || ! $exists($whole)
                                 || DB::table('objectpartof')->where('objectname', $part)->where('partofname', $whole)->exists()) {
                continue;
            }
            $rows[] = ['Part of', $part, $whole, ''];
            if ($apply) {
                DB::table('objectpartof')->insert(['objectname' => $part, 'partofname' => $whole, 'timestamp' => now()]);
            }
        }

        foreach (self::TYPES as $name => $type) {
            $current = DB::table('objects')->where('name', $name)->value('type');
            if ($current === null || $current === $type) {
                continue;
            }
            $rows[] = ['Type', $name, "{$current} → {$type}", ''];
            if ($apply) {
                DB::table('objects')->where('name', $name)->update(['type' => $type]);
                ObjectSearchIndex::syncObject($name);
            }
        }

        foreach (self::DELETES as $name) {
            if (! $exists($name)) {
                continue;
            }
            $observations = Observation::ofDeepskyObject($name)->count();
            if ($observations > 0) {
                $this->warn("{$name} has {$observations} observation(s) and is not deleted.");

                continue;
            }
            $rows[] = ['Delete', $name, '', $this->references($name)];
            if ($apply) {
                ObjectMerger::delete($name);
            }
        }

        if ($rows !== []) {
            $this->table(['Change', 'Object', 'Into / name / type', 'Observations, list items'], $rows);
        }
        $this->info(count($rows).' repairs.'.($apply && $rows !== [] ? ' Written.' : ''));

        return self::SUCCESS;
    }

    /**
     * Duplicate => the object it is: MERGES and the LDN dark nebulae that are
     * a Barnard object.
     *
     * @return array<string, string>
     */
    public static function merges(): array
    {
        $merges = self::MERGES;
        foreach (array_slice(file(database_path('ldn_barnard.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1) as $line) {
            [$ldn, $barnard]      = explode(',', $line);
            $merges["LDN {$ldn}"] = "B {$barnard}";
        }

        return $merges;
    }

    private function references(string $name): string
    {
        return Observation::ofDeepskyObject($name)->count()
            .', '.DB::table('observing_list_items')->where('object_name', $name)->count();
    }
}

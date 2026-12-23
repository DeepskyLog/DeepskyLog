<?php

namespace App\Console\Commands;

use App\Services\DeepskyObjectCreator;
use App\Services\ObjectMerger;
use App\Services\ObjectSearchIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\ResponseCache\Facades\ResponseCache;

/**
 * Correct the Hickson compact groups and their member galaxies with Hickson's
 * catalogue (1982, 1989; VizieR VII/213, the members in
 * database/hickson_galaxies.csv), checked against the PGC (VII/237).
 *
 * - The centre of a group is that of the smallest circle around its galaxies,
 *   as Hickson defined it. GROUPS holds the groups whose stored centre was
 *   more than half an arcminute from it while the circle has the size Hickson
 *   gives. The positions of his table of groups are not used as such: several
 *   are off themselves (Hickson 48 by 4 degrees).
 * - MEMBERS are galaxies at a wrong position (Hickson 43D, E and F had the
 *   wrong sign of the declination), and those that had the position, magnitude
 *   and size of their whole group.
 * - The galaxies objects:import-hickson-members added at first had Hickson's
 *   semi-axes as their diameters: they get twice that.
 * - MERGES are galaxies and a group DeepskyLog had twice.
 *
 * Safe to run more than once.
 */
class RepairHicksonGroups extends Command
{
    /** duplicate => the object that stays */
    public const MERGES = [
        'Arp 321'     => 'Hickson 40',
        'Hickson 82A' => 'NGC 6162',
        'Hickson 95B' => 'MCG +01-59-048',
        'Hickson 95C' => 'MCG +01-59-046',
        'Hickson 95D' => 'PGC 71077',
        'PGC 58'      => 'CGCG 498-061',
    ];

    /**
     * The fields of the groups that were wrong or missing (RA in hours, sizes in
     * arcseconds, the magnitude of the brightest galaxy).
     */
    public const GROUPS = [
        'Hickson 9'  => ['mag' => 13.6],
        'Hickson 17' => ['diam1' => 60.0, 'diam2' => 60.0],
        'Hickson 19' => ['ra' => 2.71244, 'decl' => -12.4225],
        'Hickson 22' => ['ra' => 3.05905, 'decl' => -15.6460],
        'Hickson 33' => ['ra' => 5.18039, 'decl' => 18.0262],
        // Hickson's own centre: his circle leaves out 43D
        'Hickson 43' => ['ra' => 10.18717, 'decl' => -0.0317],
        'Hickson 44' => ['ra' => 10.30052, 'decl' => 21.7905, 'mag' => 10.0],
        'Hickson 46' => ['ra' => 10.37006, 'decl' => 17.8600],
        'Hickson 52' => ['ra' => 11.43831, 'decl' => 21.0808],
        'Hickson 56' => ['ra' => 11.54436, 'decl' => 52.9401],
        'Hickson 66' => ['ra' => 13.64389, 'decl' => 57.3083],
        'Hickson 67' => ['ra' => 13.81822, 'decl' => -7.2090],
        'Hickson 68' => ['ra' => 13.89465, 'decl' => 40.3183, 'mag' => 10.5],
        'Hickson 88' => ['mag' => 12.2],
        'Hickson 90' => ['ra' => 22.03450, 'decl' => -31.9322, 'mag' => 10.1],
        'Hickson 92' => ['mag' => 12.0],
        'Hickson 94' => ['mag' => 13.1],
        // Hickson 95, stored as one small galaxy; the magnitude is that of the
        // brightest galaxy, as for the other groups
        'Arp 150'    => ['type' => 'GALCL', 'ra' => 23.32524, 'decl' => 9.4962, 'mag' => 13.1, 'diam1' => 90.0, 'diam2' => 90.0],
        'Hickson 96' => ['ra' => 23.46708, 'decl' => 8.7733],
    ];

    /** Members that get their position from the catalogue; true: also its magnitude and size. */
    public const MEMBERS = [
        '8D'  => false,
        '17A' => false,
        '40A' => true,
        '40B' => true,
        '40C' => true,
        '40D' => true,
        '40E' => true,
        '43D' => false,
        '43E' => false,
        '43F' => false,
        '87A' => false,
        '95B' => true,
        '95C' => true,
        '95D' => true,
    ];

    /** Objects with a wrong type. */
    public const TYPES = ['PGC 16863' => 'GALXY'];

    /** object => the name of another galaxy it has: PGC 8560 is Hickson 17C, which the import then names. */
    public const WRONG_NAMES = ['PGC 8560' => 'Hickson 71C'];

    /** part => a group it is not in: MCG -04-02-019 is Hickson 4B, PGC 8560 is 17C. */
    public const WRONG_PARTS = ['MCG -04-02-019' => 'Hickson 15', 'PGC 8560' => 'Hickson 71'];

    protected $signature = 'objects:repair-hickson-groups
        {--apply : Write the changes; without it they are only listed}';

    protected $description = 'Correct the positions, sizes and duplicates of the Hickson groups and their galaxies';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to write the changes.');
        }

        $merges  = $this->merges();
        $changes = $this->changes($merges);
        $links   = $this->wrongLinks();
        $names   = $this->doubleNames();
        $unnamed = $this->unnamedGroups();
        $wrong   = $this->wrongNames();

        $rows = [];
        foreach ($merges as $duplicate => $into) {
            $rows[] = ['Merge', $duplicate, "into {$into}"];
        }
        foreach ($changes as $name => $change) {
            $rows[] = ['Correct', $name, $change['text']];
        }
        foreach ($links as $link) {
            $rows[] = ['Remove part of', $link->objectname, $link->partofname];
        }
        foreach ($names as $row) {
            $rows[] = ['Remove double name', $row->objectname, $row->slug];
        }
        foreach ($wrong as $row) {
            $rows[] = ['Remove name', $row->objectname, $row->altname];
        }
        foreach ($unnamed as $name) {
            $rows[] = ['Add to the catalog', $name, ''];
        }
        if ($rows !== []) {
            $this->table(['Change', 'Object', ''], $rows);
        }

        if ($apply && $rows !== []) {
            foreach ($merges as $duplicate => $into) {
                ObjectMerger::merge($duplicate, $into);
            }
            DB::transaction(function () use ($changes, $links, $names, $unnamed, $wrong) {
                foreach ($changes as $name => $change) {
                    self::write($name, $change['fields']);
                }
                DB::table('objectpartof')->whereIn('id', array_column($links, 'id'))->delete();
                DB::table('objectnames')->whereIn('id', array_column([...$names, ...$wrong], 'id'))->delete();
                foreach ($unnamed as $name) {
                    DB::table('objectnames')->insert([
                        'objectname' => $name,
                        'catalog'    => 'Hickson',
                        'catindex'   => substr($name, 8),
                        'altname'    => $name,
                        'slug'       => DB::table('objects')->where('name', $name)->value('slug'),
                        'timestamp'  => now(),
                    ]);
                }
            });
            foreach (array_unique([...array_keys($changes), ...array_column($names, 'objectname'), ...array_column($wrong, 'objectname'), ...$unnamed]) as $name) {
                ObjectSearchIndex::syncObject($name);
            }
            foreach ($wrong as $row) {
                // the name leads to its own galaxy again
                ObjectSearchIndex::syncObject(self::WRONG_NAMES[$row->objectname], [$row->slug]);
            }
            ResponseCache::clear();
        }
        $this->info(count($rows).' repairs.'.($apply && $rows !== [] ? ' Written.' : ''));

        return self::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function merges(): array
    {
        // a member the import added while its galaxy was there under its PGC name
        $merges = self::MERGES;
        foreach (ImportHicksonMembers::OWN_GALAXIES as $letter => $pgc) {
            $merges['Hickson '.$letter] = $pgc;
        }
        $there = DB::table('objects')->whereIn('name', [...array_keys($merges), ...array_values($merges)])->pluck('name')->flip();

        return array_filter($merges, fn (string $into, string $duplicate) => isset($there[$duplicate], $there[$into]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The fields to change per object, only those that differ.
     *
     * @param  array<string, string>  $merges
     * @return array<string, array{fields: array<string, mixed>, text: string}>
     */
    private function changes(array $merges): array
    {
        $catalogue = [];
        foreach (ImportHicksonMembers::members() as $member) {
            $catalogue[$member['hcg'].$member['member']] = $member;
        }

        $wanted = self::GROUPS;
        foreach (self::TYPES as $name => $type) {
            $wanted[$name] = ['type' => $type];
        }
        foreach (self::MEMBERS as $letter => $all) {
            $name = DB::table('objectnames')->where('altname', 'Hickson '.$letter)->value('objectname');
            if ($name === null) {
                continue;
            }
            $member                          = $catalogue[$letter];
            $wanted[$merges[$name] ?? $name] = ['ra' => (float) $member['ra_hours'], 'decl' => (float) $member['decl_deg']] + ($all ? [
                'mag'   => (float) $member['bt_mag'],
                'diam1' => (float) $member['diam1_arcsec'],
                'diam2' => (float) $member['diam2_arcsec'],
            ] : []);
        }
        foreach (DB::table('objects')->where('datasource', ImportHicksonMembers::DATASOURCE)->get(['name', 'diam1', 'diam2']) as $object) {
            $member = $catalogue[substr($object->name, 8)] ?? null;
            if ($member === null || isset($merges[$object->name])
                                 || abs((float) $object->diam1 * 2 - (float) $member['diam1_arcsec']) > 0.2
                                 || abs((float) $object->diam2 * 2 - (float) $member['diam2_arcsec']) > 0.2) {
                continue;
            }
            $wanted[$object->name] = ['diam1' => (float) $member['diam1_arcsec'], 'diam2' => (float) $member['diam2_arcsec']] + ($wanted[$object->name] ?? []);
        }

        $changes = [];
        foreach (DB::table('objects')->whereIn('name', array_keys($wanted))->get(['name', 'type', 'ra', 'decl', 'mag', 'diam1', 'diam2'])->keyBy('name') as $name => $object) {
            $new    = $wanted[$name];
            $fields = [];
            $text   = [];
            if (isset($new['type']) && $object->type !== $new['type']) {
                $fields['type'] = $new['type'];
                $text[]         = "{$object->type} → {$new['type']}";
            }
            if (isset($new['ra'])) {
                $offset = RepairNebulaPositions::separationArcmin((float) $object->ra, (float) $object->decl, $new['ra'], $new['decl']);
                if ($offset > 0.1) {
                    $fields += ['ra' => $new['ra'], 'decl' => $new['decl']];
                    $text[] = sprintf("moved %.1f'", $offset);
                }
            }
            if (isset($new['mag']) && abs((float) $object->mag - $new['mag']) > 0.01) {
                $fields['mag'] = $new['mag'];
                $text[]        = sprintf('mag %s → %s', (float) $object->mag, $new['mag']);
            }
            if (isset($new['diam1']) && (abs((float) $object->diam1 - $new['diam1']) > 0.1 || abs((float) $object->diam2 - $new['diam2']) > 0.1)) {
                $fields += ['diam1' => $new['diam1'], 'diam2' => $new['diam2']];
                $text[] = sprintf('%s″ × %s″ → %s″ × %s″', (float) $object->diam1, (float) $object->diam2, $new['diam1'], $new['diam2']);
            }
            if ($fields !== []) {
                $changes[$name] = ['fields' => $fields, 'text' => implode(', ', $text)];
            }
        }

        return $changes;
    }

    /**
     * @return list<object>
     */
    private function wrongNames(): array
    {
        $rows = [];
        foreach (self::WRONG_NAMES as $name => $wrong) {
            array_push($rows, ...DB::table('objectnames')->where('objectname', $name)->where('altname', $wrong)->get(['id', 'objectname', 'altname', 'slug'])->all());
        }

        return $rows;
    }

    /**
     * The part-of links of WRONG_PARTS, and those to "Hickson <n>" of a group
     * that is an object with another name (Arp 150) and is linked as that too.
     *
     * @return list<object>
     */
    private function wrongLinks(): array
    {
        $links = [];
        foreach (self::WRONG_PARTS as $part => $whole) {
            array_push($links, ...DB::table('objectpartof')->where('objectname', $part)->where('partofname', $whole)->get()->all());
        }

        return [...$links, ...DB::table('objectpartof as p')
            ->join('objectnames as n', 'n.altname', '=', 'p.partofname')
            ->where('p.partofname', 'like', 'Hickson %')
            ->whereColumn('n.objectname', '!=', 'p.partofname')
            ->whereNotExists(fn ($q) => $q->from('objects')->whereColumn('objects.name', 'p.partofname'))
            ->whereExists(fn ($q) => $q->from('objectpartof as other')->whereColumn('other.objectname', 'p.objectname')->whereColumn('other.partofname', 'n.objectname'))
            ->get(['p.id', 'p.objectname', 'p.partofname'])->all()];
    }

    /**
     * The rows that give a group its own name a second time.
     *
     * @return list<object>
     */
    private function doubleNames(): array
    {
        return DB::table('objectnames as n')
            ->join('objects as o', 'o.name', '=', 'n.objectname')
            ->where('n.catalog', 'Hickson')
            ->whereColumn('n.altname', 'n.objectname')
            ->whereColumn('n.slug', '!=', 'o.slug')
            ->whereExists(fn ($q) => $q->from('objectnames as other')->whereColumn('other.objectname', 'n.objectname')
                ->whereColumn('other.altname', 'n.altname')->whereColumn('other.slug', 'o.slug'))
            ->get(['n.id', 'n.objectname', 'n.slug'])->all();
    }

    /**
     * The groups without a name in the catalog, so /catalogs does not count them.
     *
     * @return list<string>
     */
    private function unnamedGroups(): array
    {
        return array_values(array_filter(
            DB::table('objects')->where('name', 'like', 'Hickson %')
                ->whereNotExists(fn ($q) => $q->from('objectnames')->whereColumn('objectnames.altname', 'objects.name'))
                ->pluck('name')->all(),
            fn (string $name) => preg_match('/^Hickson \d+$/', $name) === 1
        ));
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function write(string $name, array $fields): void
    {
        $object = (array) DB::table('objects')->where('name', $name)->first(['mag', 'diam1', 'diam2']);
        if (isset($fields['ra'])) {
            $fields = array_merge($fields, DeepskyObjectCreator::coordinateDerivedFields($fields['ra'], $fields['decl'], 'repair Hickson groups'));
        }
        $new             = $fields + $object;
        $known           = $new['mag'] > 0 && $new['mag'] < 99;
        $fields['SBObj'] = ($known ? DeepskyObjectCreator::surfaceBrightness((float) $new['mag'], (float) $new['diam1'], (float) $new['diam2']) : null) ?? -999;
        DB::table('objects')->where('name', $name)->update($fields + ['timestamp' => now()]);
        DB::table('user_object_metrics')->where('object_name', $name)->delete();
    }
}

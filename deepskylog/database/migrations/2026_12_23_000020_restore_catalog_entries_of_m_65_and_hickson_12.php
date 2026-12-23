<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * M 65 and Hickson 12 have no row of their own in objectnames, so they are
     * not in the Messier and Hickson catalogs. M 65 lost it again after the
     * migration 2026_04_15_133433: the object edit form of that time deleted
     * it (fixed on 16 April 2026).
     */
    public function up(): void
    {
        foreach ([['M', '65', 'm-65'], ['Hickson', '12', 'hickson-12']] as [$catalog, $index, $slug]) {
            $name = $catalog . ' ' . $index;

            if (! DB::table('objects')->where('name', $name)->exists()
                || DB::table('objectnames')->where('altname', $name)->orWhere('slug', $slug)->exists()) {
                continue;
            }

            DB::table('objectnames')->insert([
                'objectname' => $name,
                'catalog' => $catalog,
                'catindex' => $index,
                'altname' => $name,
                'slug' => $slug,
                'timestamp' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // The rows belong there
    }
};

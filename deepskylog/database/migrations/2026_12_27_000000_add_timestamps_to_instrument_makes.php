<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The instrument makes had no creation date, unlike the makes of the
 * eyepieces, lenses and filters. The makes already there get an estimate:
 * those of the create migration the date the eyepiece makes were filled,
 * those observers added later the date of their first instrument (never
 * before the former, as an old instrument can get a new make).
 */
return new class extends Migration
{
    /** The makes the create migration inserted: the first ids. */
    private const BUILT_IN = 39;

    public function up(): void
    {
        Schema::table('instrument_makes', function (Blueprint $table) {
            $table->timestamps();
        });

        $filled = DB::table('eyepiece_makes')->min('created_at');
        if ($filled === null) {
            return;
        }

        DB::table('instrument_makes')->where('id', '<=', self::BUILT_IN)->update(['created_at' => $filled]);

        $first = DB::table('instruments')
            ->where('make_id', '>', self::BUILT_IN)
            ->groupBy('make_id')
            ->selectRaw('make_id, MIN(created_at) AS first_created')
            ->pluck('first_created', 'make_id');
        foreach ($first as $make => $date) {
            if ($date !== null) {
                DB::table('instrument_makes')->where('id', $make)->update(['created_at' => max($date, $filled)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('instrument_makes', function (Blueprint $table) {
            $table->dropTimestamps();
        });
    }
};

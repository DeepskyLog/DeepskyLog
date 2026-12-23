<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The object page of a logged-in observer and the eyepiece pages look up the
 * instruments and the first and last observation of eyepieces; without an
 * index each of these queries read all observations.
 */
return new class extends Migration
{
    private const INDEX = 'idx_obs_eyepiece_observed_on';

    public function up(): void
    {
        if (! Schema::hasIndex('observations', self::INDEX)) {
            Schema::table('observations', function (Blueprint $table) {
                $table->index(['eyepiece_id', 'observed_on'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('observations', self::INDEX)) {
            Schema::table('observations', function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }
    }
};

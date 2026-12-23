<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * An observing goal may be for one instrument: only the observations made
     * with it count. No foreign key that empties it: the goal of a deleted
     * instrument must not become one for any instrument.
     */
    public function up(): void
    {
        Schema::table('observing_goals', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id')->nullable()->after('observing_list_id');
        });
    }

    public function down(): void
    {
        Schema::table('observing_goals', function (Blueprint $table) {
            $table->dropColumn('instrument_id');
        });
    }
};

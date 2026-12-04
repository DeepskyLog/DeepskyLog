<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The magnification of an observation of a planet, the Moon, a lunar
     * feature, a moon of a planet or an asteroid: these have no detail table,
     * so the form dropped the magnification entered for them. Deep-sky and
     * comet observations keep theirs in deepsky_observation_details and
     * comet_observation_details (which the old site reads through its
     * views), so this column stays null for them.
     */
    public function up(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->string('magnification', 16)->nullable()->after('lens_id');
        });
    }

    public function down(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->dropColumn('magnification');
        });
    }
};

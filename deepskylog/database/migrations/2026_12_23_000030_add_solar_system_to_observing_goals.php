<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * An observing goal or challenge may count solar system objects instead
     * of those of a catalog or observing list: a kind of
     * App\Services\SolarSystemSources ('planets', 'lunar_features', ...).
     */
    public function up(): void
    {
        foreach (['observing_goals', 'observing_challenges'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('solar_system', 32)->nullable()->after('catalog');
            });
        }
    }

    public function down(): void
    {
        foreach (['observing_goals', 'observing_challenges'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('solar_system');
            });
        }
    }
};

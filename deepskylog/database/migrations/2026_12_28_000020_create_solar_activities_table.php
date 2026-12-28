<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * The counts and activity numbers of the observations of the Sun
     * (App\Models\SolarActivity): one row per observation. 0 is a spotless
     * Sun, null a number the observer did not give.
     */
    public function up(): void
    {
        Schema::create('solar_activities', function (Blueprint $table) {
            $table->unsignedBigInteger('observation_id')->primary();
            $table->unsignedSmallInteger('sunspot_groups')->nullable();
            $table->unsignedSmallInteger('sunspots')->nullable();
            $table->decimal('wolf_number', 7, 1)->nullable();
            $table->decimal('beck_number', 7, 1)->nullable();
            $table->decimal('cv_number', 7, 1)->nullable();
            $table->decimal('sn_number', 7, 1)->nullable();
            $table->decimal('is_number', 7, 1)->nullable();

            $table->foreign('observation_id')->references('id')->on('observations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solar_activities');
    }
};

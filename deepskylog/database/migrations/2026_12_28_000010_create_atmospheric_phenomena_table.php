<?php

use App\Services\Atmosphere\AtmosphericPhenomena;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The atmospheric phenomena observers can record (halos, rainbows, aurora,
     * ...), filled from App\Services\Atmosphere\AtmosphericPhenomena.
     */
    public function up(): void
    {
        Schema::create('atmospheric_phenomena', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->string('kind', 20);
            $table->timestamps();
        });

        AtmosphericPhenomena::sync();
    }

    public function down(): void
    {
        DB::table('search_index')->where('source_table', 'atmospheric_phenomena')->delete();
        Schema::dropIfExists('atmospheric_phenomena');
    }
};

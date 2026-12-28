<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The event an observation of the Sun, the Moon, a planet or a planet's
     * moon is of: an eclipse, a transit or an occultation
     * (App\Services\Observations\ObservedEvents::TYPES); null for all others.
     */
    public function up(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->string('observed_event', 30)->nullable()->after('observer_class');
            $table->index(['observed_event', 'observed_on']);
        });
    }

    public function down(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->dropIndex(['observed_event', 'observed_on']);
            $table->dropColumn('observed_event');
        });
    }
};

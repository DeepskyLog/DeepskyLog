<?php

namespace App\Console\Commands;

use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Services\Observations\ApertureRecords;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\ResponseCache\Facades\ResponseCache;

/**
 * Give the "naked eye" instruments that are not the naked eye their type.
 *
 * The naked eye is a pupil of a few millimetres; an instrument of type Naked
 * Eye with an aperture above Instrument::NAKED_EYE_MAX_APERTURE_MM is
 * binoculars or a finder stored with the wrong type (Jan Borms's Omegon
 * 20x80 Nightstar), which put its observations at the top of the naked-eye
 * aperture records. It becomes Finderscope when its name says so (finder,
 * zoeker, chercheur, Sucher, buscador, sökare), else Binoculars, with that
 * type's image orientation. Its stored contrast reserves are deleted (binoculars
 * get the gain of both eyes, ContrastReserveCalculator::BINOCULAR_GAIN) and
 * calculated again when needed; the cached aperture records are forgotten.
 *
 * Safe to run more than once: only naked-eye instruments above the limit are
 * touched. The instrument form refuses them from now on.
 */
class RepairNakedEyeInstruments extends Command
{
    /** Words in the name of a finder, in the languages of the site. */
    private const FINDER_PATTERN = '/finder|zoeker|chercheur|sucher|buscador|sökare/iu';

    protected $signature = 'instruments:repair-naked-eye
        {--apply : Apply fixes to the database}';

    protected $description = 'Give naked-eye instruments with an aperture above 10 mm the type Binoculars or Finderscope';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to persist changes.');
        }

        $nakedEye = InstrumentType::where('name', Instrument::NAKED_EYE_TYPE)->first();
        $binoculars = InstrumentType::where('name', Instrument::BINOCULARS_TYPE)->first();
        $finder = InstrumentType::where('name', 'Finderscope')->first();
        if ($nakedEye === null || $binoculars === null || $finder === null) {
            $this->error('The instrument types Naked Eye, Binoculars and Finderscope are needed.');

            return self::FAILURE;
        }

        $instruments = Instrument::where('instrument_type_id', $nakedEye->id)
            ->where('aperture_mm', '>', Instrument::NAKED_EYE_MAX_APERTURE_MM)
            ->orderBy('id')
            ->get();

        if ($instruments->isEmpty()) {
            $this->info('No naked-eye instruments with an aperture above '.Instrument::NAKED_EYE_MAX_APERTURE_MM.' mm.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($instruments as $instrument) {
            $type = preg_match(self::FINDER_PATTERN, (string) $instrument->name) ? $finder : $binoculars;
            $observations = DB::table('observations')->where('instrument_id', $instrument->id)->count();
            $rows[] = [$instrument->id, html_entity_decode((string) $instrument->name), $instrument->observer,
                $instrument->aperture_mm, $instrument->fixedMagnification, $observations, $type->name];

            if ($apply) {
                DB::transaction(function () use ($instrument, $type) {
                    $instrument->instrument_type_id = $type->id;
                    $instrument->flip_image = (bool) $type->flip_image;
                    $instrument->flop_image = (bool) $type->flop_image;
                    $instrument->save();

                    DB::table('user_object_metrics')->where('instrument_id', $instrument->id)->delete();
                });
            }
        }

        $this->table(['Instrument', 'Name', 'Observer', 'Aperture (mm)', 'Magnification', 'Observations', 'New type'], $rows);

        if ($apply) {
            ApertureRecords::forgetRankings();
            ResponseCache::clear();
            $this->info(count($rows).' instruments corrected.');
        } else {
            $this->info(count($rows).' instruments would be corrected.');
        }

        return self::SUCCESS;
    }
}

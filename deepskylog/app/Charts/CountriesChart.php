<?php

namespace App\Charts;

use App\Models\Country;
use App\Models\User;
use App\Support\ObserverPageCache;
use Countries;
use Illuminate\Support\Facades\DB;
use marineusde\LarapexCharts\Charts\PieChart as OriginalPieChart;

/**
 * Class CountriesChart
 *
 * This class is responsible for building a pie chart that represents the number of observations per country.
 */
class CountriesChart
{
    /**
     * Builds a pie chart of observations per country for a given user.
     *
     * This method counts the observations (of all target types) made by the user for each country. The query joins
     * the 'locations' table on the 'location_id' column of the 'observations' table and groups by the 'country' column.
     * Country names are localized, and counts of names that end up the same are merged.
     *
     * Finally, the method creates a new OriginalPieChart object, sets its properties, and adds the count of observations as data and the countries as labels.
     *
     * @param  User  $user  The user for whom the chart is to be built.
     * @return OriginalPieChart The built pie chart.
     */
    public function build(User $user): OriginalPieChart
    {
        $deepsky = collect(self::counts($user))->map(fn (array $row) => (object) $row);

        // The Country models of all these countries, in one query. Keyed on the lower
        // case name, as the column compares case-insensitively in the database.
        $countryModels = Country::whereIn('country', $deepsky->pluck('country')->filter()->unique()->values())
            ->get()
            ->keyBy(fn (Country $country) => mb_strtolower(rtrim((string) $country->country)));

        $countries = [];
        $values = [];

        // Build country labels and values.
        foreach ($deepsky as $item) {
            $countryModel = $countryModels->get(mb_strtolower(rtrim((string) $item->country)));

            // Prefer localized name from Countries::getOne when we have a code.
            if ($countryModel && $countryModel->code) {
                $countryName = Countries::getOne($countryModel->code, app()->getLocale()) ?? $countryModel->country;
            } else {
                // Fallback to the country text from the locations table if no Country model is found,
                // without the characters that could make markup of the legend and tooltip.
                $countryName = Country::chartLabel((string) $item->country);
            }

            // Skip empty country names.
            if (empty($countryName)) {
                continue;
            }

            // Merge counts when the same country appears multiple times.
            if (in_array($countryName, $countries, true)) {
                $values[array_search($countryName, $countries, true)] += $item->count;
            } else {
                $countries[] = $countryName;
                $values[] = $item->count;
            }
        }

        return (new OriginalPieChart)
            ->setTitle(__('Observations per country: ') . $user->name)
            ->setSubtitle(__('Source: ') . config('app.url'))
            ->addData($values)
            ->setLabels($countries)
            ->setTheme('dark')
            ->setFontColor('#bbbbbb')
            ->setToolbar(true);

    }

    /**
     * The number of observations of the observer per country of the location,
     * also used for the number of countries on the observer page.
     *
     * @return list<array{country: ?string, count: int}>
     */
    public static function counts(User $user): array
    {
        return ObserverPageCache::remember($user, ObserverPageCache::COUNTRIES, fn () => DB::table('observations')
            ->join('locations', 'observations.location_id', '=', 'locations.id')
            ->where('observations.observer_username', $user->username)
            ->groupBy('locations.country')
            ->selectRaw('locations.country, COUNT(*) as count')
            ->get()
            ->map(fn (object $row) => ['country' => $row->country, 'count' => (int) $row->count])
            ->all());
    }
}

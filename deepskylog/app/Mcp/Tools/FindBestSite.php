<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Services\Weather\NightForecast;
use App\Services\Weather\SiteComparison;
use App\Support\EphemerisDate;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Compare the observer\'s own sites for the coming nights: which one has the best forecast and sky, with a score from 0 to 100 per site and night. For deep-sky objects the score combines the clear hours without Moon with how dark the site is, for planets and double stars the clear hours with the seeing. Gives the ranking of the sites in one night (default tonight) and the best site of each coming night. Use this instead of get-night-forecast for each location; get-night-forecast gives the details of one site.')]
#[IsReadOnly]
class FindBestSite extends Tool
{
    /** seconds spent fetching forecasts; those of the other sites follow after the response */
    public const FETCH_SECONDS = 15.0;

    /** nobody drives to a holiday site abroad for tonight */
    public const DEFAULT_RADIUS_KM = 250;

    private const SKY_SOURCES = ['measured' => 'measured at the site', 'location' => 'entered for the location', 'unknown' => 'not known, assumed'];

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'night'     => ['nullable', 'date_format:Y-m-d'],
            'for'       => ['nullable', 'string', 'in:' . implode(',', SiteComparison::MODES)],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:20000'],
        ]);
        $user = $request->user();
        if (! NightForecast::enabled()) {
            return Response::error('The weather forecast is turned off on this DeepskyLog server.');
        }
        $nights = SiteComparison::nights($user);
        if ($nights === []) {
            return Response::error('The observer has no active location with coordinates.');
        }
        $night = $validated['night'] ?? $nights[0];
        if (! in_array($night, $nights, true)) {
            return Response::error('The forecast covers the nights ' . $nights[0] . ' to ' . end($nights) . '.');
        }

        $mode    = $validated['for'] ?? SiteComparison::MODE_DEEPSKY;
        $radius  = (float) ($validated['radius_km'] ?? self::DEFAULT_RADIUS_KM);
        $sites   = SiteComparison::compare($user, $nights, $mode, true, $radius, self::FETCH_SECONDS);
        $waiting = array_values(array_filter($sites, fn (array $site) => $site['nights'] === null));
        $best    = fn (string $date) => SiteComparison::ranked($sites, $date)[0] ?? null;

        return Response::structured(array_filter([
            'for'                => $mode,
            'night'              => $night,
            'within_km'          => $radius,
            'sites_further_away' => (SiteComparison::sites($user)->count() - count($sites)) ?: null,
            'ranking'            => array_map(fn (array $site) => $this->present($site, $night), SiteComparison::ranked($sites, $night)),
            'nights'             => array_map(fn (string $date) => array_filter([
                'night' => $date,
                // no site is best when it is cloudy at all of them
                'best_site' => ($site = $best($date)) && $site['nights'][$date]['score'] > 0 ? McpData::plain($site['location']->name) : null,
                'score'     => $site['nights'][$date]['score'] ?? null,
                'verdict'   => $site ? NightForecast::verdictLabel($site['nights'][$date]['forecast']['verdict'], 'en') : null,
            ], fn ($value) => $value !== null), $nights),
            'no_forecast_yet' => $waiting !== [] ? array_map(fn (array $site) => McpData::plain($site['location']->name), $waiting) : null,
            'note'            => $waiting !== [] ? 'The forecast of some sites is still being fetched or the weather service did not answer; ask again in a minute for the complete comparison.' : null,
            'url'             => route('location.best-site', ['night' => $night, 'mode' => $mode]),
            'credit'          => 'Weather data by Open-Meteo.com (CC BY 4.0)',
        ], fn ($value) => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $site  as SiteComparison::compare() gives it
     * @return array<string, mixed>
     */
    private function present(array $site, string $night): array
    {
        $forecast = $site['nights'][$night]['forecast'];

        return array_filter([
            'location_id'        => $site['location']->id,
            'name'               => McpData::plain($site['location']->name),
            'score'              => $site['nights'][$night]['score'],
            'distance_km'        => $site['distance'] !== null ? (int) round($site['distance']) : null,
            'sky_sqm'            => $site['sky']['sqm'],
            'sky_source'         => self::SKY_SOURCES[$site['sky']['source']] ?? null,
            'forecast'           => NightForecast::summary($forecast, 'en'),
            'timezone'           => EphemerisDate::timezone($site['location']),
            'clear_minutes'      => $forecast['clear_minutes']      ?? null,
            'clear_dark_minutes' => $forecast['clear_dark_minutes'] ?? null,
        ], fn ($value) => $value !== null);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'night'     => $schema->string()->format('date')->description('Rank the sites for this night (its evening, Y-m-d), one of the ' . NightForecast::NIGHTS . ' coming ones; default tonight.'),
            'for'       => $schema->string()->enum(SiteComparison::MODES)->description('deepsky (default): a dark sky without Moon counts; planets: also for double stars and the Moon, the seeing counts.'),
            'radius_km' => $schema->number()->min(1)->description('Only sites within this distance of the standard location (default ' . self::DEFAULT_RADIUS_KM . '; 20000 for all of them, such as holiday sites).'),
        ];
    }
}

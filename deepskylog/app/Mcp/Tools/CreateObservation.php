<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Models\Observation;
use App\Services\Import\CsvObservationImporter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission (only
 * offered to such a token, and checked again when called).
 *
 * It saves an observation as the observation form does (date and time local
 * at the location, stored in UT; the horizon check; the details of a
 * deep-sky or comet observation), with the object looked up and an
 * observation already there found as the CSV import and the eyepiece's
 * Quick note do (CsvObservationImporter). It never changes an observation
 * that is already there: that is reported with its id (update-observation
 * changes it).
 */
#[Description('Log a new observation for the observer: an object (deep-sky object, planet, the Moon or a lunar feature, a planet\'s moon, asteroid, comet or atmospheric phenomenon such as a halo, sun dog, rainbow or aurora), the night (or the calendar date) and local time, the location and equipment (default the standard telescope and location; ids from get-my-profile) and the description of what they saw. Only for what they saw with their own eyes: do not log an object they only photographed or saw on a camera\'s screen, and of one they also saw only the visual part. Write down the observer\'s own words, do not invent or embellish a description. Show the observer what will be saved and ask before saving. An object below the horizon at that moment is refused unless below_horizon_ok is true (check the date, time and location with the observer first); an observation of the same object, moment and instrument that is already there is reported, not changed (update-observation changes it). An atmospheric phenomenon is saved without an instrument unless instrument_id is given; night is the day itself for one seen from 06:00 on. Drawings (no photographs of the object) are added on the site. For more than one observation use create-observations.')]
#[IsDestructive(false)]
class CreateObservation extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to log observations.');
        }
        $validated = $request->validate(McpObservations::createRules());
        $user      = $request->user();

        $saved = McpObservations::create($user, $validated, new CsvObservationImporter($user));
        if (is_string($saved)) {
            return Response::error($saved);
        }
        // The detail rows are written without model events
        Observation::clearResponseCache();

        return Response::structured($saved);
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpObservations::schema($schema);
        $fields['object']->required();
        $fields['description']->required();
        $fields['time']->description('The local time at the location (H:i, 24 h); a time before 12:00 is the morning after the evening of night, but not for the Sun or with date. Leave out when the observer does not know it.');
        $fields['location_id']->description('One of the observer\'s locations (default the standard location; get-my-profile).');
        $fields['instrument_id']->description('One of the observer\'s instruments (default the standard telescope, none for an atmospheric phenomenon; get-my-profile).');
        $fields['lens_id']->description('One of the observer\'s lenses (Barlow, reducer; default the lens always used with the instrument).');
        $fields['language']->description('The language of the description, two letters ("en", "nl"; default the observer\'s observation language).');

        return $fields;
    }
}

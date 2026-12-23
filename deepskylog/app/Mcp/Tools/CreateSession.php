<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Mcp\Support\McpSessions;
use App\Models\ObservationSession;
use App\Services\SessionObservationLinker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * A tool that writes: it needs a token with the 'write' permission (only
 * offered to such a token, and checked again when called). It takes no
 * co-observers: they would get a message and a copy of the session.
 */
#[Description('Save an observing session of the observer: the report of a night (or a few nights) at one location. The observer\'s observations of those dates are in it by themselves, also those logged later, so there is nothing to link. The session is public at once. Write down the observer\'s own words, show them what will be saved and ask before saving. Other observers who were there and a picture are added on the page of the session (url), as DeepskyLog sends those observers an invitation.')]
#[IsDestructive(false)]
class CreateSession extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to save sessions.');
        }
        $validated = $request->validate([
            'name'  => ['required', 'string', 'min:3', 'max:200'],
            'night' => ['required', 'date_format:Y-m-d'],
        ] + McpSessions::rules());
        $user     = $request->user();
        $location = McpData::location($user, $validated['location_id'] ?? null);
        if ($location === null) {
            return Response::error(! empty($validated['location_id'])
                ? 'That location is not one of the observer\'s. get-my-profile lists their locations.'
                : 'The observer has no standard location; pass location_id.');
        }
        $name = trim(strip_tags($validated['name']));
        if (mb_strlen($name) < 3) {
            return Response::error('The name needs at least 3 characters.');
        }
        $dates = McpSessions::dates($validated['night'], $validated['until'] ?? null, $validated['start_time'] ?? null, $validated['end_time'] ?? null, $location);
        if (is_string($dates)) {
            return Response::error($dates);
        }

        $session = new ObservationSession([
            'name'       => $name,
            'observerid' => $user->username,
            'locationid' => $location->id,
            'begindate'  => $dates['begin'],
            'enddate'    => $dates['end'],
            'weather'    => McpObservations::html((string) ($validated['weather'] ?? '')),
            'equipment'  => McpObservations::html((string) ($validated['equipment'] ?? '')),
            'comments'   => McpObservations::html((string) ($validated['comments'] ?? '')),
            'language'   => ObservationSession::languageOf($user),
            'active'     => 1,
        ]);
        $others = McpSessions::sameNights($session);
        if ($others !== [] && empty($validated['another_ok'])) {
            return Response::error(McpSessions::sameNightsError($others));
        }
        $session->save();
        SessionObservationLinker::syncSession($session);

        return Response::structured(McpSessions::saved($session, $user, $dates['without_times']));
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpSessions::schema($schema);
        $fields['name']->required();
        $fields['night']->required();
        $fields['location_id']->description('One of the observer\'s locations (default the standard location; get-my-profile).');

        return $fields;
    }
}

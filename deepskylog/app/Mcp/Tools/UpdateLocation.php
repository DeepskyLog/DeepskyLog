<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpLocations;
use App\Mcp\Support\McpObservations;
use App\Models\Location;
use App\Models\StarParty;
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
 */
#[Description('Change one of the observer\'s own locations (ids from get-my-profile): its name, position, sky, elevation, country, time zone, description, whether others see it, whether it is active, or make it the standard location. Only the fields given change. A new sky value (SQM, limiting magnitude or Bortle class) replaces the others, which follow from it. With new coordinates DeepskyLog looks up the elevation, country and time zone again. The observations made there keep the location, so for another site use create-location instead. Show the observer what will change and ask before changing it.')]
#[IsDestructive]
class UpdateLocation extends Tool
{
    /** A location with observations that moves further is probably another site. */
    public const MOVED_KM = 5.0;

    public const CLEARABLE = ['sky', 'description'];

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to change locations.');
        }
        $validated = $request->validate([
            'id'        => ['required', 'integer'],
            'name'      => ['nullable', 'string', 'max:255'],
            'latitude'  => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'active'    => ['nullable', 'boolean'],
            'move_ok'   => ['nullable', 'boolean'],
            'clear'     => ['nullable', 'array'],
            'clear.*'   => ['string', 'in:' . implode(',', self::CLEARABLE)],
        ] + McpLocations::rules());
        $user     = $request->user();
        $location = Location::query()->where('user_id', $user->id)->find((int) $validated['id']);
        if ($location === null) {
            return Response::error('No location of the observer with that id. get-my-profile lists their locations.');
        }
        if (($validated['standard'] ?? null) === false) {
            return Response::error('To change the standard location, call this with standard true for the new one.');
        }
        $clear = $validated['clear'] ?? [];

        $changes = McpLocations::sky($validated, $user);
        if (is_string($changes)) {
            return Response::error($changes);
        }
        if (in_array('sky', $clear, true)) {
            if ($changes !== []) {
                return Response::error('Give a new sky value or clear the sky, not both.');
            }
            $changes = McpLocations::noSky();
        }
        if (isset($validated['description'])) {
            if (in_array('description', $clear, true)) {
                return Response::error('Give a new description or clear it, not both.');
            }
            $changes['description'] = McpObservations::html($validated['description']);
        } elseif (in_array('description', $clear, true)) {
            $changes['description'] = '';
        }
        if (isset($validated['name'])) {
            $changes['name'] = McpLocations::name($validated['name']);
            if ($changes['name'] === null) {
                return Response::error('The location needs a name.');
            }
        }
        foreach (['hidden', 'active'] as $field) {
            if (isset($validated[$field])) {
                $changes[$field] = (bool) $validated[$field];
            }
        }

        [$latitude, $longitude] = [(float) $location->latitude, (float) $location->longitude];
        $moves                  = false;
        if (isset($validated['latitude'])) {
            [$latitude, $longitude] = [(float) $validated['latitude'], (float) $validated['longitude']];
            $moves                  = abs($latitude - (float) $location->latitude) > 1e-5 || abs($longitude - (float) $location->longitude) > 1e-5;
        }
        if ($moves) {
            $km           = $location->hasValidCoordinates() ? StarParty::distanceKm((float) $location->latitude, (float) $location->longitude, $latitude, $longitude) : 0.0;
            $observations = $km > self::MOVED_KM ? McpLocations::observations($location) : 0;
            if ($observations > 0 && empty($validated['move_ok'])) {
                return Response::error('This moves the location ' . round($km) . " km, and the {$observations} observation(s) made there with it. For another site use create-location; to correct a wrong position, ask the observer and pass move_ok.");
            }
            $changes['latitude']  = $latitude;
            $changes['longitude'] = $longitude;
        }
        if (empty($validated['another_ok']) && ($moves || isset($changes['name']))) {
            $there = McpLocations::alreadyThere($user, $changes['name'] ?? McpData::plain($location->name), $latitude, $longitude, $location->id);
            if ($there !== null) {
                return Response::error($there);
            }
        }
        $place = McpLocations::place($validated, $latitude, $longitude, $moves);
        if (is_string($place)) {
            return Response::error($place);
        }
        $changes += $place['columns'];
        $standard = ! empty($validated['standard']);
        if ($changes === [] && ! $standard) {
            return Response::error('Give something to change.');
        }

        $previous = McpLocations::row($location, $user);
        if ($changes !== []) {
            $location->update($changes);
        }
        if ($standard) {
            McpLocations::makeStandard($location, $user);
        }

        return Response::structured(McpLocations::row($location, $user) + McpLocations::warnings($location, $place['not_found']) + ['previous' => $previous]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The id of the location (get-my-profile).')->required()] + McpLocations::schema($schema) + [
            'active'  => $schema->boolean()->description('false for a location the observer no longer uses: its observations stay, but it is not offered any more.'),
            'clear'   => $schema->array()->items($schema->string()->enum(self::CLEARABLE))->description('Values to remove.'),
            'move_ok' => $schema->boolean()->description('Move a location with observations more than ' . self::MOVED_KM . ' km, to correct a wrong position; only after asking.'),
        ];
    }
}

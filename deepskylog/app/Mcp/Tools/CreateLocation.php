<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpLocations;
use App\Mcp\Support\McpObservations;
use App\Models\Location;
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
#[Description('Add an observing location for the observer: a name and coordinates, optionally the sky (SQM, limiting magnitude or Bortle class). DeepskyLog looks up the elevation, country and time zone. Other observers can see where it is unless hidden is true, so ask for a location at home. Show the observer the name, coordinates and sky and ask before saving; never guess coordinates or the sky. For a trip to a place that needs no location, use plan-trip.')]
#[IsDestructive(false)]
class CreateLocation extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to add locations.');
        }
        $validated = $request->validate([
            'name'      => ['required', 'string', 'max:255'],
            'latitude'  => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ] + McpLocations::rules());
        $user                   = $request->user();
        [$latitude, $longitude] = [(float) $validated['latitude'], (float) $validated['longitude']];

        $name = McpLocations::name($validated['name']);
        if ($name === null) {
            return Response::error('The location needs a name.');
        }
        $sky = McpLocations::sky($validated, $user);
        if (is_string($sky)) {
            return Response::error($sky);
        }
        if (empty($validated['another_ok']) && ($there = McpLocations::alreadyThere($user, $name, $latitude, $longitude)) !== null) {
            return Response::error($there);
        }
        $place = McpLocations::place($validated, $latitude, $longitude, true);
        if (is_string($place)) {
            return Response::error($place);
        }

        $location = Location::create([
            'name'        => $name,
            'description' => McpObservations::html((string) ($validated['description'] ?? '')),
            'latitude'    => $latitude,
            'longitude'   => $longitude,
            'hidden'      => (bool) ($validated['hidden'] ?? false),
            'active'      => true,
            'user_id'     => $user->id,
            'observer'    => $user->username,
        ] + $place['columns'] + ($sky ?: McpLocations::noSky()));
        if (! empty($validated['standard'])) {
            McpLocations::makeStandard($location, $user);
        }

        return Response::structured(McpLocations::row($location, $user) + McpLocations::warnings($location, $place['not_found']));
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpLocations::schema($schema);
        foreach (['name', 'latitude', 'longitude'] as $field) {
            $fields[$field]->required();
        }
        $fields['description']->description('Plain text; a blank line starts a new paragraph.');

        return $fields;
    }
}

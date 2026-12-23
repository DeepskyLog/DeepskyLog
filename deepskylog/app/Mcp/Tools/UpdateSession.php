<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Mcp\Support\McpSessions;
use App\Services\SessionObservationLinker;
use App\Services\Weather\NightWeather;
use App\Support\Html;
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
#[Description('Change one of the observer\'s own sessions (ids from list-my-sessions). Only the fields given change; an empty weather, equipment or comments removes that text. A new text replaces the whole old one, with its formatting (bold, lists); append_comments adds a paragraph instead. With other nights, the observations in the session follow. A session shared with other observers changes only for this observer. publish makes a draft public. Show the observer what will change and ask before changing it.')]
#[IsDestructive]
class UpdateSession extends Tool
{
    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to change sessions.');
        }
        $validated = $request->validate([
            'id'              => ['required', 'integer'],
            'name'            => ['nullable', 'string', 'min:3', 'max:200'],
            'night'           => ['nullable', 'date_format:Y-m-d'],
            'append_comments' => ['nullable', 'string', 'max:20000'],
            'publish'         => ['nullable', 'boolean'],
        ] + McpSessions::rules());
        $user    = $request->user();
        $session = McpSessions::find($user, (int) $validated['id']);
        if ($session === null) {
            return Response::error('No session of the observer with that id. list-my-sessions gives the ids.');
        }
        if (isset($validated['append_comments']) && isset($request->all()['comments'])) {
            return Response::error('Give comments or append_comments, not both.');
        }

        $changes = [];
        if (isset($validated['name'])) {
            $changes['name'] = trim(strip_tags($validated['name']));
            if (mb_strlen($changes['name']) < 3) {
                return Response::error('The name needs at least 3 characters.');
            }
        }
        if (! empty($validated['location_id'])) {
            if (McpData::location($user, $validated['location_id']) === null) {
                return Response::error('That location is not one of the observer\'s. get-my-profile lists their locations.');
            }
            $changes['locationid'] = (int) $validated['location_id'];
        }
        foreach (['weather', 'equipment', 'comments'] as $field) {
            // an empty text removes it, null leaves it alone
            $text = $request->all()[$field] ?? null;
            if (is_string($text)) {
                $changes[$field] = McpObservations::html($text);
            }
        }
        if (trim((string) ($validated['append_comments'] ?? '')) !== '') {
            $changes['comments'] = Html::purify($session->comments, true) . McpObservations::html($validated['append_comments']);
        }
        if (! empty($validated['publish'])) {
            $changes['active'] = 1;
        }

        $withoutTimes = false;
        if (isset($validated['night']) || isset($validated['until']) || isset($validated['start_time'])) {
            $nights = array_column(NightWeather::sessionNights($session), 'night');
            $night  = $validated['night'] ?? $nights[0] ?? null;
            if ($night === null) {
                return Response::error('Give the night of the session.');
            }
            // a new night alone moves a session of one night; new times keep the nights
            $until    = $validated['until'] ?? (isset($validated['night']) ? null : end($nights));
            $kept     = McpSessions::hasTimes($session) && $session->enddate !== null;
            $location = McpData::location($user, $changes['locationid'] ?? $session->locationid);
            $dates    = McpSessions::dates(
                $night,
                $until ?: null,
                $validated['start_time'] ?? ($kept ? $session->begindate->format('H:i') : null),
                $validated['end_time']   ?? ($kept ? $session->enddate->format('H:i') : null),
                $location,
            );
            if (is_string($dates)) {
                return Response::error($dates);
            }
            $changes['begindate'] = $dates['begin'];
            $changes['enddate']   = $dates['end'];
            $withoutTimes         = $dates['without_times'];
        }
        if ($changes === []) {
            return Response::error('Give something to change.');
        }

        $previous = McpSessions::row($session, $user, null, true);
        $session->fill($changes);
        if (isset($changes['begindate']) && empty($validated['another_ok']) && ($others = McpSessions::sameNights($session)) !== []) {
            return Response::error(McpSessions::sameNightsError($others));
        }
        $session->save();
        if (isset($changes['begindate'])) {
            SessionObservationLinker::syncSession($session);
        }

        return Response::structured(McpSessions::saved($session, $user, $withoutTimes) + ['previous' => $previous]);
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpSessions::schema($schema);
        $fields['until']->description('The evening of the last night (Y-m-d). A new night without until makes it a session of one night.');

        return ['id' => $schema->integer()->description('The id of the session (list-my-sessions).')->required()] + $fields + [
            'append_comments' => $schema->string()->description('Text to add as a paragraph at the end of the comments, keeping the old ones as they are.'),
            'publish'         => $schema->boolean()->description('Make a draft public.'),
        ];
    }
}

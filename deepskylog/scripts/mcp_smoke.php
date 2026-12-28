<?php

// Calls every tool of the MCP server (/mcp) in-process as a given observer,
// through the HTTP kernel with a temporary personal access token, and prints
// the status, time and size of each answer (with -v the answers themselves):
// php scripts/mcp_smoke.php [username] [-v]
require __DIR__.'/../vendor/autoload.php';
$app    = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

$args    = array_values(array_filter(array_slice($argv, 1), fn ($arg) => $arg !== '-v'));
$verbose = in_array('-v', $argv, true);
$user    = App\Models\User::where('username', $args[0] ?? 'wim')->firstOrFail();
// A temporary token that may write, deleted again at the end (with the list,
// the observation, the session and the location it makes).
$token = $user->createToken('mcp_smoke', ['read', 'write']);

$id   = 0;
$call = function (string $method, array $params = []) use ($kernel, $token, &$id) {
    $request = Illuminate\Http\Request::create('/mcp', 'POST', [], [], [], [
        'CONTENT_TYPE'       => 'application/json',
        'HTTP_ACCEPT'        => 'application/json, text/event-stream',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token->plainTextToken,
    ], json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => $params]));
    $t        = microtime(true);
    $response = $kernel->handle($request);

    return [$response->getStatusCode(), (microtime(true) - $t) * 1000, $response->getContent()];
};

[$status, $ms, $body] = $call('tools/list');
$tools                = array_column(json_decode($body, true)['result']['tools'] ?? [], 'name');
printf("%-26s %d %6.0f ms %s\n", 'tools/list', $status, $ms, implode(', ', $tools));

$object      = App\Models\Observation::where('observer_username', $user->username)->where('target_type', 'deepsky')->latest('observed_on')->value('target_name') ?? 'M 31';
$observation = App\Models\Observation::where('observer_username', $user->username)->latest('observed_on')->value('id');
$list        = App\Models\ObservingList::where('owner_user_id', $user->id)->latest('updated_at')->value('id');

// the list create-observing-list made
$smokeList = fn () => App\Models\ObservingList::where('owner_user_id', $user->id)->where('name', 'like', 'mcp_smoke%')->value('id');

$calls = [
    ['get-my-profile', []],
    ['list-my-instrument-sets', []],
    ['search-objects', ['query' => 'andromeda']],
    ['search-objects', ['names' => ['Sh2-245', 'm31', 'NGC891', 'Nonsense 12']]],
    ['find-objects', ['types' => ['galaxies'], 'constellations' => ['Leo'], 'seen' => 'unseen', 'visible' => 'difficult']],
    ['find-objects', ['catalog' => 'H400', 'seen' => 'unseen', 'well_placed_month' => 4, 'visible' => 'easy']],
    // every object, the slowest question
    ['find-objects', ['visible' => 'difficult', 'sort' => 'contrast_reserve']],
    ['get-object', ['name' => $object]],
    ['get-object', ['name' => 'STF 2382']],
    ['get-solar-system-object', ['name' => 'Moon']],
    ['get-solar-system-object', ['name' => 'Jupiter']],
    ['get-solar-system-object', ['name' => 'Mars']],
    ['get-solar-system-object', ['name' => '13P/Olbers']],
    ['get-solar-system-object', ['name' => 'Copernicus']],
    ['list-my-observations', ['limit' => 25]],
    ['get-observation', ['id' => $observation]],
    // the most observed object, and a comet
    ['list-object-observations', ['object' => 'M 13']],
    ['list-object-observations', ['object' => '17P/Holmes', 'one_per_observer' => false, 'limit' => 50]],
    ['list-my-sessions', []],
    ['list-my-sessions', ['id' => App\Models\ObservationSession::where('observerid', $user->username)->latest('begindate')->value('id')]],
    ['get-my-statistics', []],
    ['get-my-statistics', ['year' => (int) date('Y') - 1]],
    ['get-tonights-best', []],
    // another telescope than the standard one
    ['get-tonights-best', ['instrument_id' => App\Models\Instrument::where('user_id', $user->id)->where('id', '!=', $user->stdtelescope)->where('aperture_mm', '>', 0)->latest('id')->value('id')]],
    ['get-next-for-you', []],
    ['get-next-for-you', ['well_placed_month' => 4]],
    ['get-object-of-the-month', ['previous' => 12]],
    ['get-objects-to-revisit', []],
    ['get-equipment-gain', ['planned_telescope' => ['aperture_mm' => 508, 'focal_length_mm' => 2000]]],
    ['get-equipment-gain', ['planned_binoculars' => ['aperture_mm' => 80, 'magnification' => 20], 'well_placed_month' => 8]],
    ['get-equipment-gain', ['planned_eyepiece' => ['focal_length_mm' => 6, 'apparent_field_deg' => 100]]],
    ['get-eyepiece-gaps', []],
    ['plan-trip', $trip = ['latitude' => -23.3, 'longitude' => 16.4, 'place' => 'mcp_smoke', 'from' => date('Y-m-d', strtotime('+20 days')), 'until' => date('Y-m-d', strtotime('+22 days')), 'times' => true]],
    ['get-night-forecast', []],
    ['find-best-site', []],
    ['list-sky-events', []],
    ['list-sky-events', ['until' => date('Y-m-d', strtotime('+3 years')), 'kinds' => ['solar_eclipse', 'lunar_eclipse']]],
    ['list-my-observing-lists', ['own_only' => true, 'public' => true, 'has_description' => false]],
    ['list-my-observing-lists', []],
    ['get-observing-list', ['id' => $list]],
    ['get-catalog-progress', ['catalog' => 'H400', 'limit' => 20]],
    ['list-my-goals', []],
    ['create-observations', ['shared' => ['night' => date('Y-m-d', strtotime('-2 days'))], 'observations' => [['object' => 'M 31', 'description' => 'Made by mcp_smoke']]]],
    ['create-observation', ['object' => 'M 31', 'night' => date('Y-m-d', strtotime('-1 day')), 'time' => '22:00', 'description' => 'Made by mcp_smoke', 'below_horizon_ok' => true]],
    // on the observation the call above made
    ['update-observation', fn () => ['id' => App\Models\Observation::where('observer_username', $user->username)->where('description', 'like', '%Made by mcp_smoke%')->value('id'), 'seeing' => 2, 'append_description' => 'Changed by mcp_smoke']],
    ['create-session', ['name' => 'mcp_smoke', 'night' => date('Y-m-d', strtotime('-1 day')), 'comments' => 'Made by mcp_smoke', 'another_ok' => true]],
    ['update-session', fn () => ['id' => App\Models\ObservationSession::where('observerid', $user->username)->where('name', 'mcp_smoke')->value('id'), 'append_comments' => 'Changed by mcp_smoke']],
    // looks the elevation, country and time zone up online
    ['create-location', ['name' => 'mcp_smoke', 'latitude' => 47.0714, 'longitude' => 12.6936, 'sqm' => 21.4, 'hidden' => true, 'another_ok' => true]],
    ['update-location', fn () => ['id' => App\Models\Location::where('user_id', $user->id)->where('name', 'mcp_smoke')->value('id'), 'bortle' => 3]],
    ['create-observing-list', ['name' => 'mcp_smoke', 'objects' => ['M 31', 'M 32', 'Nothing 1'], 'night' => date('Y-m-d'), 'times' => [['object' => 'M 31', 'time' => '23:30']]]],
    // on the list the call above made
    ['update-observing-list', fn () => ['id' => $smokeList(), 'description' => 'Made by mcp_smoke', 'public' => true]],
    ['edit-observing-list-objects', fn () => ['id' => $smokeList(), 'add' => ['m33', 'NGC 891', 'M 42'], 'remove' => ['M 32'], 'changes' => [['object' => 'M 31', 'note' => 'Made by mcp_smoke']]]],
    ['plan-observing-list', fn () => ['id' => $smokeList()]],
    ['save-observing-list-times', fn () => ['id' => $smokeList()]],
    ['create-trip-lists', ['night' => $trip['from'], 'types' => ['globular_clusters']] + array_diff_key($trip, ['times' => true])],
    // only checks; an error unless the observer works as administrator or database expert
    ['correct-object', ['source' => 'mcp_smoke', 'objects' => [['name' => 'M 42', 'magnitude' => 4]]]],
    ['add-names-and-parts', ['source' => 'mcp_smoke', 'objects' => [['name' => 'M 42', 'add_names' => ['Smoke 1'], 'contains' => ['M 43']]]]],
    ['add-objects', ['source' => 'mcp_smoke', 'objects' => [['name' => 'Smoke 1', 'type' => 'OPNCL', 'ra' => '05h34m31.9s', 'dec' => '+22d00m52s']]]],
];
foreach ($calls as [$tool, $arguments]) {
    $arguments            = is_callable($arguments) ? $arguments() : $arguments;
    [$status, $ms, $body] = $call('tools/call', ['name' => $tool, 'arguments' => $arguments]);
    $json                 = json_decode($body, true);
    $error                = $json['error']['message'] ?? (($json['result']['isError'] ?? false) ? ($json['result']['content'][0]['text'] ?? 'error') : null);
    printf("%-26s %d %6.0f ms %6d bytes %s\n", $tool, $status, $ms, strlen($body), $error !== null ? 'ERROR: '.$error : '');
    if ($verbose) {
        echo json_encode($json['result']['structuredContent'] ?? $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    }
}

App\Models\ObservingList::where('owner_user_id', $user->id)->where('name', 'like', 'mcp_smoke%')->each(fn ($list) => $list->delete());
// Through the model, so the statistics follow
App\Models\Observation::where('observer_username', $user->username)->where('description', 'like', '%Made by mcp_smoke%')->each(fn ($observation) => $observation->delete());
App\Models\ObservationSession::where('observerid', $user->username)->where('name', 'mcp_smoke')->each(function ($session) {
    DB::table('sessionObservations')->where('sessionid', $session->id)->delete();
    $session->delete();
});
App\Models\Location::where('user_id', $user->id)->where('name', 'mcp_smoke')->each(fn ($location) => $location->delete());
$token->accessToken->delete();

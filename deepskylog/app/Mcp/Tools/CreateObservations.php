<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpData;
use App\Mcp\Support\McpObservations;
use App\Models\Observation;
use App\Services\Import\CsvObservationImporter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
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
 * It saves several observations in one call, each as CreateObservation does
 * (McpObservations::create()) and each on its own: a refused one does not
 * stop the others, and as an observation that is already there is refused,
 * sending the same call again saves nothing twice.
 */
#[Description('Log several new observations for the observer in one call, up to ' . self::MAX_OBSERVATIONS . ': the notes of a night, or a page of a logbook. Each has the fields and checks of create-observation; what holds for all of them (night, location, equipment, sky) goes once in shared, and a value of an observation itself goes before it. Each is saved or refused on its own, with a result per observation: solve the refused ones with the observer and send only those again. An observation that is already there is refused, never changed. Only visual observations, no photographs. Write down the observer\'s own words, show the observer what will be saved and ask before saving. For about 100 observations or more do not use this tool: make a CSV file, with a script when the source is a file, that the observer imports on /observation/import. Its format: ' . McpObservations::CSV_FORMAT . '.')]
#[IsDestructive(false)]
class CreateObservations extends Tool
{
    public const MAX_OBSERVATIONS = 50;

    /** the fields that may be given once for all observations */
    public const SHARED = ['night', 'date', 'location_id', 'instrument_id', 'eyepiece_id', 'lens_id', 'filter_id', 'magnification', 'seeing', 'transparency', 'sqm', 'limiting_magnitude', 'language'];

    public function shouldRegister(Request $request): bool
    {
        return McpData::canWrite($request);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (! McpData::canWrite($request)) {
            return Response::error('This access token may only read. Make a token with the "write" permission on /user/api-tokens to log observations.');
        }
        $validated = $request->validate([
            'observations'   => ['required', 'array', 'min:1', 'max:' . self::MAX_OBSERVATIONS],
            'observations.*' => ['array'],
            'shared'         => ['nullable', 'array:' . implode(',', self::SHARED)],
        ]);
        $user     = $request->user();
        $importer = new CsvObservationImporter($user);
        $rules    = McpObservations::createRules();
        $given    = fn (array $values) => array_filter($values, fn ($value) => $value !== null);
        $shared   = $given($validated['shared'] ?? []);

        $results = [];
        foreach (array_values($validated['observations']) as $index => $observation) {
            $observation = $given($observation);
            // night and date are two ways to give the same thing
            $common = isset($observation['night']) || isset($observation['date']) ? array_diff_key($shared, ['night' => true, 'date' => true]) : $shared;
            $result = $this->save($user, $observation + $common, $rules, $importer);

            $results[] = ['number' => $index + 1] + (is_string($result)
                ? array_filter(['object' => is_string($observation['object'] ?? null) ? $observation['object'] : null]) + ['refused' => $result]
                : array_intersect_key($result, array_flip(['id', 'url', 'object', 'local_date', 'local_time', 'warnings'])));
        }
        // The detail rows are written without model events
        Observation::clearResponseCache();

        $refused = count(array_filter($results, fn ($result) => isset($result['refused'])));

        return Response::structured([
            'saved'   => count($results) - $refused,
            'refused' => $refused,
            'results' => $results,
        ]);
    }

    /**
     * What was saved of one observation, or why it was refused.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, list<string>>  $rules
     * @return array<string, mixed>|string
     */
    private function save(\App\Models\User $user, array $values, array $rules, CsvObservationImporter $importer): array|string
    {
        // A misspelt field would otherwise be lost without a word
        $unknown = array_diff(array_keys($values), array_keys($rules));
        if ($unknown !== []) {
            return 'Unknown fields: ' . implode(', ', $unknown) . '.';
        }
        $validator = Validator::make($values, $rules);
        if ($validator->fails()) {
            return implode(' ', $validator->errors()->all());
        }

        try {
            return McpObservations::create($user, $validator->validated(), $importer);
        } catch (\Throwable $e) {
            // The ones before it are saved: the assistant has to hear which
            report($e);

            return 'DeepskyLog could not save it because of an error. Try it again later.';
        }
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = McpObservations::schema($schema);
        $fields['object']->required();
        $fields['description']->required();

        return [
            'observations' => $schema->array()->items($schema->object($fields))->min(1)->max(self::MAX_OBSERVATIONS)
                ->description('The observations, each with at least object, description and night (or date), here or in shared.')->required(),
            'shared' => $schema->object(array_intersect_key(McpObservations::schema($schema), array_flip(self::SHARED)))
                ->description('What holds for every observation that does not give it itself, such as the night, location, instrument and SQM.'),
        ];
    }
}

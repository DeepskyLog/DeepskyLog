<?php

namespace App\Mcp\Tools;

use App\Models\ObjectOfTheMonth;
use App\Models\Observation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('The object (or objects) of the month of the Dutch-language forum Astroforum, which observers all observe in the same month: the latest one or that of a given month, with its objects, how many observers observed them in that month, whether the observer did (then or ever), and the link to the discussion. With previous also the ones before it. The titles are in Dutch. To tell how well the observer can see the objects, call get-object or get-solar-system-object; for how others saw them, list-object-observations.')]
#[IsReadOnly]
class GetObjectOfTheMonth extends Tool
{
    public const MAX_PREVIOUS = 24;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'month'    => ['nullable', 'date_format:Y-m'],
            'previous' => ['nullable', 'integer', 'min:0', 'max:' . self::MAX_PREVIOUS],
        ]);
        $month = $validated['month'] ?? null;
        // the first day of the month as such: with only Y-m Carbon takes today's day
        $first = $month !== null ? Carbon::createFromFormat('!Y-m', $month) : null;

        $items = ObjectOfTheMonth::published()
            ->whereDate('starts_on', '<=', $first ? $first->copy()->endOfMonth()->toDateString() : today()->toDateString())
            ->orderByDesc('starts_on')->orderByDesc('thread_id')
            ->limit(1 + (int) ($validated['previous'] ?? 0))->get();
        $latest = $items->first();
        if ($latest === null || ($first !== null && $latest->ends_on->lt($first))) {
            return Response::error('DeepskyLog has no object of the month' . ($month !== null ? " for {$month}" : '') . '. All of them: ' . route('objects-of-the-month.index'));
        }

        $user = $request->user();

        return Response::structured(array_filter([
            'object_of_the_month' => $this->row($latest, $user),
            'note'                => $month === null && $latest->ends_on->lt(today()) ? 'This is the latest one, but its months are over: DeepskyLog has none for this month yet.' : null,
            'previous'            => $items->skip(1)->map(fn (ObjectOfTheMonth $item) => $this->row($item, $user))->values()->all() ?: null,
            'all'                 => route('objects-of-the-month.index'),
        ], fn ($value) => $value !== null));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ObjectOfTheMonth $item, User $user): array
    {
        $counts = $item->counts();

        return [
            'title'      => $item->subtitle(),
            'period'     => $item->periodLabel(),
            'from'       => $item->starts_on->toDateString(),
            'until'      => $item->ends_on->toDateString(),
            'url'        => route('objects-of-the-month.show', $item),
            'discussion' => $item->url,
            'observers'  => $item->observerCount(),
            'objects'    => array_map(function (array $object) use ($counts, $item, $user) {
                $mine = Observation::query()->where('observer_username', $user->username)
                    ->where('target_type', $object['type'])->where('target_key', $object['key']);

                return [
                    'name' => $object['name'],
                    'kind' => $object['type'],
                    'url'  => route('object.show', $object['slug']),
                    ...$counts[ObjectOfTheMonth::key($object)],
                    'my_observations_in_time' => (clone $mine)->whereBetween('observed_on', [$item->starts_on->toDateString(), $item->ends_on->toDateString()])->count(),
                    'my_observations_ever'    => $mine->count(),
                ];
            }, $item->objects ?? []),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'month'    => $schema->string()->description('The month (Y-m, "2026-09"); default the latest one.'),
            'previous' => $schema->integer()->min(0)->max(self::MAX_PREVIOUS)->description('Also give this many before it (default 0).'),
        ];
    }
}

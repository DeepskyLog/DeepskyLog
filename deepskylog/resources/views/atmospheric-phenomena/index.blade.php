@php use App\Services\Atmosphere\AtmosphericPhenomena; @endphp
<x-app-layout>
    <div class="mx-auto max-w-screen-lg bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">
        <h1 class="text-xl font-semibold text-white">{{ __("Atmospheric phenomena") }}</h1>
        <p class="mt-2 text-gray-300">
            {{ __("Halos, rainbows, twilight colours and aurora: what light does in the atmosphere, by day and by night. Record the ones you see, with a description and a drawing.") }}
        </p>
        <p class="mt-2 text-sm">
            <a
                href="{{ route("search.observations.advanced.results", ["object_categories" => [AtmosphericPhenomena::TABLE]]) }}"
                class="text-blue-400 hover:underline"
                >{{ __("All observations of atmospheric phenomena") }}</a
            >
        </p>
        <p class="mt-2 text-sm text-amber-300">
            {{ __("Never look at the Sun without protection: cover it with a building or your hand when you look for a halo.") }}
        </p>

        <div class="mt-6 space-y-6">
            @foreach ($kinds as $kind => $slugs)
                <section class="rounded-lg bg-gray-800 p-4">
                    <h2 class="mb-2 text-lg font-semibold text-white">{{ AtmosphericPhenomena::kindLabel($kind) }}</h2>
                    <ul class="divide-y divide-gray-700">
                        @foreach ($slugs as $slug)
                            <li class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3">
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route("object.show", $slug) }}" class="font-semibold text-blue-400 hover:underline">{{ AtmosphericPhenomena::label($slug) }}</a>
                                    @if ($mine->has($slug))
                                        <span class="text-green-400" title="{{ __("You have observed this") }}" aria-label="{{ __("You have observed this") }}">✓</span>
                                    @endif
                                    <p class="mt-0.5 text-sm text-gray-300">{{ AtmosphericPhenomena::description($slug) }}</p>
                                </div>
                                <div class="text-sm text-gray-400">
                                    @if ($counts->has($slug))
                                        {{ __("Observations") }}: {{ $counts[$slug]->observations }} &middot;
                                        {{ __("Drawings") }}: {{ $counts[$slug]->drawings }}
                                    @endif
                                    @auth
                                        <a href="{{ route("observation.create", ["slug" => $slug]) }}" class="ml-2 text-blue-400 hover:underline">{{ __("Add observation") }}</a>
                                    @endauth
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    </div>
</x-app-layout>

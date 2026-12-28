@php use App\Services\Atmosphere\AtmosphericPhenomena; @endphp
<x-app-layout>
    @push ("head")
        <link rel="canonical" href="{{ route("object.show", $phenomenon->slug) }}" />
        <meta name="description" content="{{ $phenomenon->description() }}" />
    @endpush

    <div class="mx-auto max-w-screen-lg bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">
        <p class="mb-2 text-sm"><a href="{{ route("atmospheric-phenomena.index") }}" class="text-blue-400 hover:underline">&larr; {{ __("Atmospheric phenomena") }}</a></p>

        <div class="space-y-6">
            <section class="rounded-lg bg-gray-800 p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <h1 class="text-xl font-semibold text-white"><span aria-hidden="true">🌈</span> {{ $phenomenon->label() }}</h1>
                    <x-follow-object :target="$phenomenon->target()" />
                </div>
                <p class="mt-1 text-sm text-gray-400">{{ AtmosphericPhenomena::kindLabel($phenomenon->kind) }}</p>
                <p class="mt-3 text-gray-200">{{ $phenomenon->description() }}</p>
                @php $otherNames = array_diff(AtmosphericPhenomena::namesOf($phenomenon->slug, array_unique([app()->getLocale(), "en"])), [$phenomenon->label()]); @endphp
                @if ($otherNames !== [])
                    <p class="mt-2 text-sm text-gray-400">
                        {{ __("Also called") }}: {{ implode(", ", $otherNames) }}
                    </p>
                @endif
                <div class="mt-4 flex flex-wrap gap-4 text-sm">
                    @auth
                        <a href="{{ route("observation.create", ["slug" => $phenomenon->slug]) }}" class="rounded bg-blue-600 px-3 py-2 font-medium text-white hover:bg-blue-700">{{ __("Add observation") }}</a>
                        <a href="{{ route("observations.user.object", ["observer" => auth()->user()->slug, "object" => $phenomenon->slug]) }}" class="self-center text-blue-400 hover:underline">{{ __("My observations") }}</a>
                    @endauth
                    <a href="{{ route("observations.object", $phenomenon->slug) }}" class="self-center text-blue-400 hover:underline">{{ __("All observations") }}</a>
                </div>
            </section>

            @if ($drawings->isNotEmpty())
                <section class="rounded-lg bg-gray-800 p-4">
                    <h2 class="mb-2 text-lg font-semibold text-white">
                        {{ __("Drawings") }}
                        <span class="text-sm font-normal text-gray-400">({{ $drawingCount }})</span>
                    </h2>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        @foreach ($drawings as $drawing)
                            <x-sketch-thumbnail :observation="$drawing" />
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="rounded-lg bg-gray-800 p-4">
                <h2 class="mb-2 text-lg font-semibold text-white">{{ __("Observations") }}</h2>
                @if ($observations->isEmpty())
                    <p class="text-gray-300">{{ __("Nobody has recorded an observation of this phenomenon yet.") }}</p>
                @else
                    <p class="text-sm text-gray-400">{{ __("Observations") }}: {{ $observations->total() }} &middot; {{ __("Observers") }}: {{ $observers }}</p>
                    <ul class="divide-y divide-gray-700">
                        @foreach ($observations as $observation)
                            <x-observation-row :observation="$observation" />
                        @endforeach
                    </ul>
                    <div class="mt-4">{{ $observations->links() }}</div>
                @endif
            </section>

            <section class="rounded-lg bg-gray-800 p-4">
                <h2 class="mb-2 text-lg font-semibold text-white">{{ AtmosphericPhenomena::kindLabel($phenomenon->kind) }}</h2>
                <ul class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                    @foreach ($others as $other)
                        <li><a href="{{ route("object.show", $other) }}" class="text-blue-400 hover:underline">{{ AtmosphericPhenomena::label($other) }}</a></li>
                    @endforeach
                </ul>
            </section>
        </div>
    </div>
</x-app-layout>

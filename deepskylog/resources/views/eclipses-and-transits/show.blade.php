@php use App\Services\Observations\ObservedEvents; @endphp
<x-app-layout>
    <div class="mx-auto max-w-screen-lg bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">
        <p class="mb-2 text-sm"><a href="{{ route("eclipses-and-transits.index") }}" class="text-blue-400 hover:underline">&larr; {{ __("Eclipses and transits") }}</a></p>

        <div class="space-y-6">
            <section class="rounded-lg bg-gray-800 p-4">
                <h1 class="mb-2 text-xl font-semibold text-white">{{ ObservedEvents::title($occurrence, $location) }}</h1>
                @include ("news.partials.item", ["item" => $item, "location" => $location])
                <x-event-observation-links :item="$item" :location="$location" class="mt-4 text-sm" />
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
                    <p class="text-gray-300">{{ __("Nobody has recorded an observation of this event yet.") }}</p>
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
        </div>
    </div>
</x-app-layout>

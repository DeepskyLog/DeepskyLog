{{-- The moons of Jupiter or Saturn at the moment of the observation (App\Services\Planets\ObservedPlanetMoons) --}}
<div class="border-t border-gray-700 pt-5" id="observed-planet-moons" x-data="{ view: @js($planetMoons['orientation']) }">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xs uppercase tracking-wide text-gray-400">{{ __('The moons at the time of the observation') }}</h2>
        <select x-model="view" aria-label="{{ __('Orientation') }}" class="rounded-md border border-gray-600 px-2 py-1.5 bg-gray-900 text-sm text-gray-200 focus:border-blue-500 focus:ring-blue-500">
            <option value="north" @selected($planetMoons['orientation'] === 'north')>{{ __('North up (naked eye, binoculars)') }}</option>
            <option value="south" @selected($planetMoons['orientation'] === 'south')>{{ __('South up (telescope)') }}</option>
            <option value="mirror" @selected($planetMoons['orientation'] === 'mirror')>{{ __('North up, mirrored (star diagonal)') }}</option>
        </select>
    </div>
    <figure class="rounded-md bg-gray-950 p-2">
        @foreach ($planetMoons['views'] as $orientation => $view)
            <div x-show="view === '{{ $orientation }}'" @if ($orientation !== $planetMoons['orientation']) x-cloak @endif>
                {!! $view['svg'] !!}
                <div class="mx-auto w-full max-w-xs">{!! $view['close_up'] !!}</div>
            </div>
        @endforeach
        <figcaption class="mt-1 text-center text-xs text-gray-400">
            @if ($planetMoons['states'])
                <span class="block text-sm text-gray-200">{{ implode(' · ', $planetMoons['states']) }}</span>
            @endif
            {{ __("At :time. The planet's equator is horizontal; black dots on the disk are shadows, a grey moon is in the planet's shadow.", ['time' => $planetMoons['time']]) }}
            @if ($planetMoons['grs_unknown'])
                {{ __('The Great Red Spot is not drawn, as its longitude at that date is not known.') }}
            @endif
        </figcaption>
    </figure>
</div>

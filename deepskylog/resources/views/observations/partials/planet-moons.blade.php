{{-- The moons of Jupiter or Saturn at the moment of the observation (App\Services\Planets\ObservedPlanetMoons) --}}
<div class="border-t border-gray-700 pt-5" id="observed-planet-moons" x-data="{ view: @js($planetMoons['orientation']) }">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xs uppercase tracking-wide text-gray-400">{{ __('The moons at the time of the observation') }}</h2>
        @include('observations.partials.planet-orientation', ['orientation' => $planetMoons['orientation']])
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
            @if ($planetMoons['planet'] === 'jupiter')
                {{ $planetMoons['grs_hidden'] ? __('The Great Red Spot was on the far side of Jupiter.') : __('The Great Red Spot is drawn at the longitude it had then.') }}
                <a href="https://www.projectpluto.com/grs_lon.txt" target="_blank" rel="noopener" class="text-blue-400 hover:underline">{{ __('Source') }}: Project Pluto, JUPOS</a>
            @endif
        </figcaption>
    </figure>
</div>

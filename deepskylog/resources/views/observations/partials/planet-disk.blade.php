{{-- The disk of Mars or Venus at the moment of the observation (App\Services\Planets\ObservedPlanetDisk) --}}
@php
    $disk = $planetDisk['disk'];
    $facts = [
        __('Diameter') => number_format($disk['diameter'], 1) . '″',
        __('Illuminated') => round($disk['illuminated'] * 100) . '%',
        __('Magnitude') => $disk['magnitude'] === null ? null : number_format($disk['magnitude'], 1),
        __('Elongation') => round(abs($disk['elongation'])) . '° ' . ($disk['elongation'] >= 0 ? __('east of the Sun (evening sky)') : __('west of the Sun (morning sky)')),
    ];
    if ($planetDisk['planet'] === 'mars') {
        $facts[__('Central meridian')] = $planetDisk['time'] === null ? null : round($disk['cm']) . '° ' . __('W');
        $facts[__('Tilt towards us')] = $disk['de'] >= 0 ? __('north pole, :degrees°', ['degrees' => round($disk['de'])]) : __('south pole, :degrees°', ['degrees' => round(-$disk['de'])]);
        $facts[__('Turned towards us')] = implode(', ', $planetDisk['facing']);
    }
@endphp
<div class="border-t border-gray-700 pt-5" id="observed-planet-disk" x-data="{ view: @js($planetDisk['orientation']) }">
    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xs uppercase tracking-wide text-gray-400">{{ __('The planet at the time of the observation') }}</h2>
        @include('observations.partials.planet-orientation', ['orientation' => $planetDisk['orientation']])
    </div>
    <div class="grid grid-cols-1 items-center gap-4 rounded-md bg-gray-950 p-2 sm:grid-cols-2">
        <figure class="mx-auto w-full max-w-xs">
            @foreach ($planetDisk['views'] as $orientation => $svg)
                <div x-show="view === '{{ $orientation }}'" @if ($orientation !== $planetDisk['orientation']) x-cloak @endif>{!! $svg !!}</div>
            @endforeach
            <figcaption class="mt-1 text-center text-xs text-gray-400">
                @if ($planetDisk['time'] !== null)
                    {{ __('At :time.', ['time' => $planetDisk['time']]) }}
                    @if ($planetDisk['planet'] === 'mars')
                        {{ __('The features and polar caps are schematic; the dashed line is the central meridian.') }}
                    @endif
                @elseif ($planetDisk['planet'] === 'mars')
                    {{ __('On that date. Without a time it is not known which side of Mars was turned towards us.') }}
                @else
                    {{ __('On that date.') }}
                @endif
            </figcaption>
        </figure>
        <dl class="space-y-1 text-sm">
            @foreach (array_filter($facts) as $label => $value)
                <div>
                    <dt class="text-xs text-gray-400">{{ $label }}</dt>
                    <dd class="text-gray-200">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</div>

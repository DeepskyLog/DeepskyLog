{{-- The eclipse, transit or occultation an observation is of, linked to the page of the eclipse or transit; nothing for other observations --}}
@props (["observation" => null])

@php
    $type = $observation?->observed_event ?? null;
    $url = $type
        ? \App\Services\Observations\ObservedEvents::urlFor($type, $observation->observed_on ?? null)
        : null;
    $class =
        "inline-flex items-center rounded border border-violet-400 px-1.5 text-xs font-semibold leading-5 text-violet-300";
@endphp
@if ($type)
    @if ($url)
        <a
            href="{{ $url }}"
            {{ $attributes->merge(["class" => $class . " hover:underline"]) }}
            title="{{ __("Everybody's observations of this event") }}"
            >{{ \App\Services\Observations\ObservedEvents::label($type) }}</a
        >
    @else
        <span {{ $attributes->merge(["class" => $class]) }}>{{ \App\Services\Observations\ObservedEvents::label($type) }}</span>
    @endif
@endif

{{-- The activity numbers of an observation of the Sun in short (Wolf 45 · Beck 312); nothing for other observations --}}
@props (["observation" => null])

@php
    $activity = $observation instanceof \App\Models\Observation
        ? \App\Services\Observations\ObservationCardData::instance()->solarActivity($observation)
        : null;
@endphp
@if ($activity)
    <span
        {{ $attributes->merge(["class" => "inline-flex items-center rounded border border-amber-400 px-1.5 text-xs font-semibold leading-5 text-amber-300"]) }}
        title="{{ __("Solar activity") }}"
        >{{ $activity->summary() }}</span
    >
@endif

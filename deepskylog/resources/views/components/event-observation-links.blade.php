{{--
    Under the news item of an eclipse, a lunar occultation or shadows on
    Jupiter or Saturn: the page with everybody's observations (eclipses) and,
    once it has begun, the observation form filled in for it.
--}}
@props (["item", "location" => null])

@php
    use App\Services\Observations\ObservedEvents;

    $data = $item->data ?? [];
    [$slug, $event] = match ($item->kind) {
        "solar_eclipse", "mercury_transit", "venus_transit" => ["sun", $item->kind],
        "lunar_eclipse", "lunar_occultation" => ["moon", $item->kind],
        "double_shadow_transit", "titan_shadow_transit" => [$data["planet"] ?? "jupiter", "shadow_transit"],
        default => [null, null],
    };
    $page = $slug && $item->id ? ObservedEvents::urlFor($event, $item->event_at) : null;
    $begin = $slug
        ? ObservedEvents::period(["at" => $item->event_at->timestamp, "data" => $data])[0]
        : null;
    $own = $location && auth()->check() && (int) $location->user_id === (int) auth()->id();
    $add =
        $slug && auth()->check() && $begin <= now()->timestamp
            ? route(
                "observation.create",
                array_filter([
                    "slug" => $slug,
                    "event" => $event,
                    "observed_on" => $item->event_at
                        ->copy()
                        ->setTimezone($location?->timezone ?: "UTC")
                        ->toDateString(),
                    "location" => $own ? $location->id : null,
                ]),
            )
            : null;
@endphp
@if ($page || $add)
    <p {{ $attributes->merge(["class" => "flex flex-wrap gap-x-4 gap-y-1"]) }}>
        @if ($add)
            <a href="{{ $add }}" class="text-blue-400 hover:underline">{{ __("Add your observation") }}</a>
        @endif
        @if ($page)
            <a href="{{ $page }}" class="text-blue-400 hover:underline">{{ __("Everybody's observations of this event") }}</a>
        @endif
    </p>
@endif

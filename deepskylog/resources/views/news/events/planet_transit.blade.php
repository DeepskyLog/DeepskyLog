@php use App\Services\News\EventTexts; @endphp
{{-- A transit of Mercury or Venus across the Sun, with the altitude of the Sun at each contact --}}
<p>
    {{
        ($data["planet"] ?? "mercury") === "venus"
            ? __("Venus passes in front of the Sun as a small black disk, visible without magnification through eclipse glasses.")
            : __("Mercury passes in front of the Sun as a tiny black disk: a telescope with a solar filter is needed to see it.")
    }}
    {{
        __("Its disk is :diameter″ across; at the middle of the transit it is :separation′ from the centre of the Sun.", [
            "diameter" => EventTexts::number($data["diameter"] ?? 0, 0),
            "separation" => EventTexts::number($data["separation"] ?? 0, 1),
        ])
    }}
</p>

@php
    $labels = [
        "t1" => __("First contact: the planet reaches the edge of the Sun"),
        "t2" => __("Second contact: the planet is completely in front of the Sun"),
        "max" => __("Middle of the transit"),
        "t3" => __("Third contact: the planet reaches the other edge"),
        "t4" => __("Fourth contact: the planet leaves the Sun"),
    ];
    $altitudes = $local["altitudes"] ?? [];
@endphp
<div class="relative mt-3 overflow-x-auto">
    <table class="text-sm">
        <thead>
            <tr class="text-left text-gray-400">
                <th class="pr-4 font-normal"><span class="sr-only">{{ __("Phase") }}</span></th>
                <th class="pr-4 font-normal">{{ __("UT") }}</th>
                @if ($location)
                    <th class="pr-4 font-normal">{{ __("Local time at :location", ["location" => $location->name]) }}</th>
                    <th class="font-normal">{{ __("Altitude of the Sun") }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($labels as $contact => $label)
                @php $moment = $data["contacts"][$contact] ?? null; @endphp
                @if ($moment)
                    <tr>
                        <td class="pr-4">{{ $label }}</td>
                        <td class="pr-4">{{ gmdate("H:i", $moment) }}</td>
                        @if ($location)
                            <td class="pr-4">{{ EventTexts::localTime($moment, $location) }}</td>
                            <td>
                                @php $altitude = $altitudes[$contact] ?? null; @endphp
                                @if ($altitude === null)
                                    &ndash;
                                @elseif ($altitude < 0)
                                    <span class="text-gray-400">{{ __("below the horizon") }}</span>
                                @else
                                    {{ EventTexts::number($altitude, 0) }}°
                                @endif
                            </td>
                        @endif
                    </tr>
                @endif
            @endforeach
        </tbody>
    </table>
</div>

<p class="mt-3 font-semibold text-yellow-400">{{ __("Never look at the Sun without a certified solar filter, not even when it is partly covered.") }}</p>

@php use App\Services\Observations\ObservedEvents; @endphp
<x-app-layout>
    <div class="mx-auto max-w-screen-lg bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">
        <h1 class="text-xl font-semibold text-white">{{ __("Eclipses and transits") }}</h1>
        <p class="mt-1 mb-4 text-sm text-gray-400">
            {{ __("The solar and lunar eclipses and the transits of Mercury and Venus, with everybody's descriptions and drawings.") }}
        </p>

        <section class="rounded-lg bg-gray-800 p-4">
            <h2 class="mb-2 text-lg font-semibold text-white">{{ __("Observed with DeepskyLog") }}</h2>
            @if ($observed === [])
                <p class="text-gray-300">{{ __("Nobody has recorded an observation of an eclipse or transit yet.") }}</p>
            @else
                <div class="relative overflow-x-auto">
                    <table class="w-full text-sm text-gray-300">
                        <thead class="text-left text-xs text-gray-400 uppercase">
                            <tr>
                                <th class="py-1 pr-2">{{ __("Event") }}</th>
                                <th class="py-1 pr-2 text-right">{{ __("Observations") }}</th>
                                <th class="py-1 text-right">{{ __("Drawings") }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-700">
                            @foreach ($observed as $row)
                                <tr>
                                    <td class="py-1 pr-2">
                                        <a href="{{ route("eclipses-and-transits.show", ObservedEvents::slug($row["occurrence"])) }}" class="text-blue-400 hover:underline">{{ ObservedEvents::title($row["occurrence"], $location) }}</a>
                                    </td>
                                    <td class="py-1 pr-2 text-right">{{ $row["observations"] }}</td>
                                    <td class="py-1 text-right">{{ $row["drawings"] ?: "" }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="mt-6 rounded-lg bg-gray-800 p-4">
            <h2 class="mb-2 text-lg font-semibold text-white">{{ __("Coming eclipses") }}</h2>
            <ul class="space-y-1 text-sm text-gray-300">
                @foreach ($coming as $occurrence)
                    <li><a href="{{ route("eclipses-and-transits.show", ObservedEvents::slug($occurrence)) }}" class="text-blue-400 hover:underline">{{ ObservedEvents::title($occurrence, $location) }}</a></li>
                @endforeach
            </ul>
        </section>

        <section id="past" class="mt-6 rounded-lg bg-gray-800 p-4">
            <h2 class="mb-2 text-lg font-semibold text-white">{{ __("Past eclipses and transits") }}</h2>
            <p class="mb-3 text-sm text-gray-400">{{ __("Choose a year, open the eclipse or transit you saw and add your observation there.") }}</p>
            {{-- A form and no link per year, so crawlers don't walk all years --}}
            <form method="GET" action="{{ route("eclipses-and-transits.index") }}#past" class="mb-3 flex items-center gap-2">
                <label for="past-year" class="text-sm text-gray-300">{{ __("Year") }}</label>
                <select id="past-year" name="year" onchange="this.form.submit()" class="rounded border border-gray-700 bg-gray-900 py-1 pr-8 pl-2 text-sm text-gray-100">
                    @foreach ($years as $option)
                        <option value="{{ $option }}" @selected($option === $year)>{{ $option }}</option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="rounded bg-gray-700 px-3 py-1 text-sm text-white">{{ __("Show") }}</button></noscript>
            </form>
            <ul class="space-y-1 text-sm text-gray-300">
                @foreach ($past as $occurrence)
                    <li><a href="{{ route("eclipses-and-transits.show", ObservedEvents::slug($occurrence)) }}" class="text-blue-400 hover:underline">{{ ObservedEvents::title($occurrence, $location) }}</a></li>
                @endforeach
            </ul>
        </section>

        <p class="mt-4 text-sm text-gray-400">
            {{ __("Transits, shadows, eclipses and occultations of the moons of Jupiter and Saturn:") }}
            <a href="{{ route("search.observations.advanced.results", ["observed_events" => ["moon_transit", "shadow_transit", "moon_eclipse", "moon_occultation"]]) }}" class="text-blue-400 hover:underline">{{ __("search their observations") }}</a>
        </p>
    </div>
</x-app-layout>

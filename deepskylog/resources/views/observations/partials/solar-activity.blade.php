{{-- The sunspots counted and the activity numbers of an observation of the Sun (App\Models\SolarActivity) --}}
@php
    use App\Models\SolarActivity;
@endphp
@if (SolarActivity::appliesTo($resolved['table'] ?? null, (string) ($resolved['record']->slug ?? '')))
    <fieldset id="solar_activity" class="mt-4 rounded border border-gray-700 px-3 pb-3 pt-1">
        <legend class="px-1 text-sm text-gray-300">{{ __('Solar activity') }}</legend>
        <p class="mb-3 text-xs text-gray-400">
            {{ __('All optional: fill in what you have. 0 is a Sun without spots. The Wolf number follows from the groups and spots.') }}
            {{ __('To classify groups or take part in the counts of the VVS working group, use') }}
            <a href="https://wgzon.vvs.be/zon/" target="_blank" rel="noopener" class="text-blue-300 underline">wgzon.vvs.be</a>.
        </p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach (SolarActivity::labels() as $field => $label)
                <div>
                    <label for="{{ $field }}" class="mb-1 block text-xs text-gray-400">{{ $label }}</label>
                    <input id="{{ $field }}" name="{{ $field }}" type="number" min="0"
                        max="{{ SolarActivity::COUNTS[$field] ?? SolarActivity::MAX_NUMBER }}"
                        step="{{ isset(SolarActivity::COUNTS[$field]) ? '1' : '0.1' }}"
                        value="{{ old($field, '') }}"
                        class="w-full rounded bg-gray-800 border border-gray-700 px-3 py-2 text-gray-100" />
                    @error($field)
                        <p class="text-red-400 text-xs mt-1">{{ $message }}</p>
                    @enderror
                </div>
            @endforeach
        </div>
    </fieldset>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var groups = document.getElementById('sunspot_groups');
            var spots = document.getElementById('sunspots');
            var wolf = document.getElementById('wolf_number');
            function update() {
                var counted = groups.value !== '' && spots.value !== '';
                if (counted) {
                    wolf.value = 10 * Number(groups.value) + Number(spots.value);
                } else if (wolf.readOnly) {
                    // It was calculated from a count that is gone
                    wolf.value = '';
                }
                wolf.readOnly = counted;
            }
            groups.addEventListener('input', update);
            spots.addEventListener('input', update);
            wolf.readOnly = groups.value !== '' && spots.value !== '';
        });
    </script>
@endif

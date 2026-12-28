<div class="mt-4">
    <h3 class="text-sm text-gray-300 mb-2">{{ __('Observation details') }}</h3>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
            <label class="block text-xs text-gray-400 mb-1">{{ __('Seeing') }}</label>
            <select name="seeing" class="w-full rounded bg-gray-800 border border-gray-700 px-3 py-2 text-gray-100">
                <option value="">{{ __('Select seeing') }}</option>
                @for($i=1;$i<=5;$i++)
                    <option value="{{ $i }}" @if(old('seeing') == $i) selected @endif>{{ __('observations.seeing.' . $i) }}</option>
                @endfor
            </select>
        </div>

        <div>
            <label class="block text-xs text-gray-400 mb-1">{{ __('Transparency') }}</label>
            <select name="transparency" class="w-full rounded bg-gray-800 border border-gray-700 px-3 py-2 text-gray-100">
                <option value="">{{ __('Select transparency') }}</option>
                @for($i=1;$i<=5;$i++)
                    <option value="{{ $i }}" @if(old('transparency') == $i) selected @endif>{{ __('observations.transparency.' . $i) }}</option>
                @endfor
            </select>
        </div>

        <div></div>
    </div>

    @php
        $slugOrName = '';
        if (isset($resolved['record'])) {
            $slugOrName = strtolower((string) (($resolved['record']->slug ?? $resolved['record']->name ?? '')));
        }
        $isSunObservation = $slugOrName === 'sun';
    @endphp

    @if (! $isSunObservation)
        <div class="mt-4">
            @livewire('observation-conditions', ['initialSqm' => old('sqm', ''), 'initialNelm' => old('limiting_magnitude', ''), 'initialBortle' => old('bortle', '')])
        </div>
    @endif

    @include('observations.partials._sketch_field')
</div>

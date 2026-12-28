{{-- The eclipse, transit or occultation the observation is of, for an object that can have one, with what was going on at the date, time and location (ObservedEvents::suggest()) --}}
@php
    use App\Services\Observations\ObservedEvents;

    $eventKey = (string) ($resolved['record']->slug ?? '');
    $eventTypes = ObservedEvents::typesFor($resolved['table'] ?? null, $eventKey);
    $chosenEvent = old('observed_event', $prefill['observed_event'] ?? '');
@endphp
@if ($eventTypes !== [])
    <div class="mt-4">
        <label for="observed_event" class="block text-xs text-gray-400 mb-1">{{ __('Eclipse, transit or occultation') }}</label>
        <select id="observed_event" name="observed_event" class="w-full max-w-md rounded bg-gray-800 border border-gray-700 px-3 py-2 text-gray-100">
            <option value="">{{ __('None: an ordinary observation') }}</option>
            @foreach (ObservedEvents::labels($eventTypes) as $eventType => $eventLabel)
                <option value="{{ $eventType }}" @selected($chosenEvent === $eventType)>{{ $eventLabel }}</option>
            @endforeach
        </select>
        <div id="observed_event_suggestions" class="mt-2 flex flex-wrap items-center gap-2 text-xs text-gray-300" aria-live="polite" hidden></div>
        @error('observed_event')
            <p class="text-red-400 text-xs mt-1">{{ $message }}</p>
        @enderror
    </div>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var select = document.getElementById('observed_event');
            var box = document.getElementById('observed_event_suggestions');
            var form = select.form;
            // Only a new observation gets its event chosen, and only until the observer chooses
            var mayChoose = @json(! old('target_table') && ! old('edit_unified_id') && $chosenEvent === '');
            var chosen = null;
            var last = null;
            var request = 0;

            select.addEventListener('change', function () { mayChoose = false; });

            function show(suggestions) {
                box.replaceChildren();
                box.hidden = suggestions.length === 0;
                if (suggestions.length) {
                    var intro = document.createElement('span');
                    intro.textContent = @json(__('Going on then:'));
                    box.append(intro);
                }
                suggestions.forEach(function (suggestion) {
                    var button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'rounded border border-violet-400 px-2 py-1 text-violet-300 hover:bg-gray-700';
                    button.textContent = suggestion.text;
                    button.addEventListener('click', function () {
                        select.value = suggestion.type;
                        mayChoose = false;
                    });
                    box.append(button);
                });
                if (mayChoose) {
                    var certain = suggestions.filter(function (suggestion) { return suggestion.certain; });
                    if (certain.length === 1) {
                        select.value = chosen = certain[0].type;
                    } else if (chosen !== null && select.value === chosen) {
                        select.value = '';
                        chosen = null;
                    }
                }
            }

            // The date, time and location pickers change their fields without an event
            function check() {
                var data = new FormData(form);
                var date = String(data.get('observed_on') || '').slice(0, 10);
                var time = (String(data.get('observed_time') || '').match(/^\d{1,2}:\d{2}/) || [''])[0].padStart(5, '0');
                var query = new URLSearchParams({ table: @json($resolved['table']), key: @json($eventKey), date: date, location: data.get('location_id') || '' });
                if (time !== '00000') {
                    query.set('time', time);
                }
                if (query.toString() === last || document.hidden) {
                    return;
                }
                last = query.toString();
                var current = ++request;
                if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
                    show([]);
                    return;
                }
                fetch(@json(route('observation.events')) + '?' + last, { headers: { Accept: 'application/json' } })
                    .then(function (response) { return response.ok ? response.json() : []; })
                    .then(function (suggestions) { if (current === request) { show(suggestions); } })
                    .catch(function () {});
            }
            check();
            window.setInterval(check, 1000);
        });
    </script>
@endif

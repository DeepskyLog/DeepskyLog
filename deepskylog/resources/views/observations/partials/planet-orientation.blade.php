{{-- How a planet is turned on the page of an observation: sets `view` of the x-data around it --}}
<select x-model="view" aria-label="{{ __('Orientation') }}" class="rounded-md border border-gray-600 px-2 py-1.5 bg-gray-900 text-sm text-gray-200 focus:border-blue-500 focus:ring-blue-500">
    <option value="north" @selected($orientation === 'north')>{{ __('North up (naked eye, binoculars)') }}</option>
    <option value="south" @selected($orientation === 'south')>{{ __('South up (telescope)') }}</option>
    <option value="mirror" @selected($orientation === 'mirror')>{{ __('North up, mirrored (star diagonal)') }}</option>
</select>

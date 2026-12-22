{{-- The quick search and the ephemerides: next to the page on a large screen, behind a button on a
     small one, where they would push the page itself off the screen. The button is outside the
     Livewire component, so that an update of the component does not close it. --}}
<div x-data="{ open: false }" class="w-full lg:w-auto">
    <button type="button" x-on:click="open = ! open" :aria-expanded="open.toString()" aria-expanded="false" aria-controls="dsl-aside"
        class="mt-3 flex w-full items-center justify-between rounded bg-gray-900 px-4 py-3 text-sm font-medium text-gray-200 hover:bg-gray-700 lg:hidden">
        <span class="flex items-center gap-2">
            <x-icon name="magnifying-glass" class="h-5 w-5" />
            {{ __('Quick search and ephemerides') }}
        </span>
        <svg class="h-4 w-4 transition-transform" :class="{ 'rotate-180': open }" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
        </svg>
    </button>
    <div id="dsl-aside" :class="{ 'hidden': ! open }" class="hidden lg:block">
        @livewire('ephemeris-aside')
    </div>
</div>

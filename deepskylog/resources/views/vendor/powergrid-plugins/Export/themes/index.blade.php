{{--
    PowerGrid's Tailwind export dropdown (vendor/power-components/livewire-powergrid/
    src/Plugins/Export/themes/index.blade.php, 7.0) with a row for each of
    DeepskyLog's own export types: a table that lists 'argo', 'pifinder', … in
    PowerGrid::exportable()->type() gets a row calling exportToArgo(),
    exportToPifinder(), … (NearbyObjectsTable). Without such a type the
    dropdown is PowerGrid's own.
--}}
@props([
    'element' => [],
    'tableName' => null,
    'types' => [],
    'total' => 0,
    'enabledFiltersCount' => 0,
    'checkbox' => false,
])

@php
    $customTypes = array_intersect_key([
        'argo' => ['label' => 'Argo Navis', 'method' => 'exportToArgo'],
        'skylist' => ['label' => 'SkySafari', 'method' => 'exportToSkylist'],
        'stxt' => ['label' => 'SkyTools', 'method' => 'exportToStxt'],
        'apd' => ['label' => 'AstroPlanner', 'method' => 'exportToApd'],
        'pifinder' => ['label' => 'PiFinder', 'method' => 'exportToPifinder'],
        'stellarium' => ['label' => 'Stellarium', 'method' => 'exportToStellarium'],
    ], array_flip(array_filter($types, 'is_string')));
    $labelWidth = $customTypes ? 'w-24' : 'w-12';
@endphp

<div
    class="mt-2 sm:mt-0"
    id="pg-header-export"
    x-data="pgExport"
    x-on:keydown.esc="close()"
    x-on:click.outside="close()"
>
    <button
        @click.prevent="openMenu()"
        title="{{ data_get($element, 'title') }}"
        aria-label="{{ data_get($element, 'title') }}"
        class="{{ theme('header.export.button', theme('header.layout.actions')) }}"
    >
        <div class="flex items-center">
            {!! data_get($element, 'iconHtml') !!}
            @if (data_get($element, 'showLabel'))
                <span class="{{ theme('header.export.label') }}">{{ data_get($element, 'title') }}</span>
            @endif
        </div>
    </button>

    <div
        x-cloak
        x-show="open"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="transform opacity-0 scale-95"
        x-transition:enter-end="transform opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="transform opacity-100 scale-100"
        x-transition:leave-end="transform opacity-0 scale-95"
        class="absolute z-10 mt-2 rounded-md dark:bg-zinc-700 bg-white shadow-lg ring-1 ring-black ring-opacity-5 focus:outline-none"
        tabindex="-1"
        @keydown.tab="close()"
        @keydown.enter.prevent="close()"
        @keyup.space.prevent="close()"
    >
        @if (in_array('xlsx', $types))
            <div class="flex items-center px-4 py-1 text-zinc-400 dark:text-zinc-300 border-b border-zinc-100 dark:border-zinc-600">
                <span class="{{ $labelWidth }}">@lang('XLSX')</span>
                <button
                    wire:click.prevent="exportToXLS"
                    x-on:click="close()"
                    href="#"
                    class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                >
                    <span class="export-count text-xs">({{ $total }})</span>
                    @if ($enabledFiltersCount === 0)
                        @lang('livewire-powergrid::datatable.labels.all')
                    @else
                        @lang('livewire-powergrid::datatable.labels.filtered')
                    @endif

                </button>
                @if ($checkbox)
                    <button wire:click.prevent="exportToXLS(true)"
                       x-on:click="close()"
                       x-bind:disabled="isEmpty()"
                       :class="disabledClass()"
                       class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                    >
                        <span class="export-count text-xs" x-text="countLabel()"></span> @lang('livewire-powergrid::datatable.labels.selected')
                    </button>
                @endif
            </div>
        @endif
        @if (in_array('csv', $types))
            <div @class(['flex items-center px-4 py-1 text-zinc-400 dark:text-zinc-300', 'border-b border-zinc-100 dark:border-zinc-600' => $customTypes])>
                <span class="{{ $labelWidth }}">@lang('Csv')</span>
                <button
                    wire:click.prevent="exportToCsv"
                    x-on:click="close()"
                    class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                >
                    <span class="export-count text-xs">({{ $total }})</span>
                    @if ($enabledFiltersCount === 0)
                        @lang('livewire-powergrid::datatable.labels.all')
                    @else
                        @lang('livewire-powergrid::datatable.labels.filtered')
                    @endif
                </button>
                @if ($checkbox)
                    <button
                        wire:click.prevent="exportToCsv(true)"
                        x-on:click="close()"
                        x-bind:disabled="isEmpty()"
                        :class="disabledClass()"
                        class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                    >
                        <span class="export-count text-xs" x-text="countLabel()"></span> @lang('livewire-powergrid::datatable.labels.selected')
                    </button>
                @endif
            </div>
        @endif
        @foreach ($customTypes as $type => $custom)
            <div @class(['flex items-center px-4 py-1 text-zinc-400 dark:text-zinc-300', 'border-b border-zinc-100 dark:border-zinc-600' => !$loop->last])>
                <span class="{{ $labelWidth }}">{{ $custom['label'] }}</span>
                <button
                    wire:click.prevent="{{ $custom['method'] }}"
                    x-on:click="close()"
                    class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                >
                    <span class="export-count text-xs">({{ $total }})</span>
                    @lang('livewire-powergrid::datatable.labels.all')
                </button>
                @if ($checkbox)
                    <button
                        wire:click.prevent="{{ $custom['method'] }}(true)"
                        x-on:click="close()"
                        x-bind:disabled="isEmpty()"
                        :class="disabledClass()"
                        class="px-2 py-1 block text-zinc-800 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800 rounded"
                    >
                        <span class="export-count text-xs" x-text="countLabel()"></span> @lang('livewire-powergrid::datatable.labels.selected')
                    </button>
                @endif
            </div>
        @endforeach
    </div>
</div>

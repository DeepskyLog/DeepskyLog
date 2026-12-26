{{-- The choices above the equipment and location tables: "Show" (App\Livewire\Concerns\FiltersActive) and "Group by" --}}
<div class="flex flex-wrap items-center gap-x-6">
    <div class="flex items-center gap-2 px-4 pt-3 text-sm">
        <label for="active-filter-{{ $__partial->tableName }}">{{ __('Show') }}</label>
        <select
            id="active-filter-{{ $__partial->tableName }}"
            autocomplete="off"
            wire:change="filterActive($event.target.value)"
            class="rounded-md border border-gray-600 bg-gray-800 py-1.5 pl-3 pr-8 text-sm text-gray-100"
        >
            <option value="">{{ __('All') }}</option>
            <option value="active" @selected($__partial->activeFilter === 'active')>{{ __('Active') }}</option>
            <option value="inactive" @selected($__partial->activeFilter === 'inactive')>{{ __('Inactive') }}</option>
        </select>
    </div>
    @include('partials.group-rows')
</div>

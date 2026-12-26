{{-- "Group by" above a table that uses App\Livewire\Concerns\GroupsRows --}}
@if ($__partial->offersGrouping())
    <div class="flex items-center gap-2 px-4 pt-3 text-sm">
        <label for="group-rows-{{ $__partial->tableName }}">{{ __('Group by') }}</label>
        <select
            id="group-rows-{{ $__partial->tableName }}"
            autocomplete="off"
            wire:change="groupRows($event.target.value)"
            class="rounded-md border border-gray-600 bg-gray-800 py-1.5 pl-3 pr-8 text-sm text-gray-100"
        >
            <option value="">{{ __('No groups') }}</option>
            @foreach ($__partial->groupColumns() as $field => $title)
                <option value="{{ $field }}" @selected($__partial->groupBy === $field)>{{ $title }}</option>
            @endforeach
        </select>
    </div>
@endif

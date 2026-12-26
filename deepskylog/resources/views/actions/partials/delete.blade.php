{{-- The Delete button of a row of the equipment and location tables: asks first, in PowerGrid's dialog.
     Only a row without observations can be deleted. --}}
@if ($row->observations > 0 || ($locked ?? false))
    <div class="bg-gray-500 cursor-not-allowed text-gray-300 px-3 py-2 m-1 rounded-sm text-sm">
        {{ __('Delete') }}
    </div>
@else
    <div class="bg-red-600 cursor-pointer text-white px-3 py-2 m-1 rounded-sm text-sm">
        <a
            href="#"
            wire:click.prevent="clickToDelete({{ $row->id }})"
            wire:confirm="{{ __('Are you sure you want to delete :name? This cannot be undone.', ['name' => html_entity_decode((string) $row->name)]) }}"
            data-pg-confirm-danger="true"
        >
            {{ __('Delete') }}
        </a>
    </div>
@endif

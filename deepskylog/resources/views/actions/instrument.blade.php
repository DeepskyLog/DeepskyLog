@if (auth()->user()->stdtelescope !== $row->id)
    <a href="#" wire:click.prevent="clickToMakeDefault({{ $row->id }})">
        <div class="bg-blue-500 cursor-pointer text-gray-300 px-3 py-2 m-1 rounded-sm text-sm">
            {{__('Make default')}}
        </div>
    </a>
@endif

@include('actions.partials.delete', ['row' => $row])

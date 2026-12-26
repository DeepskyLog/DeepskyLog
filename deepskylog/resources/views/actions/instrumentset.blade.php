@if (auth()->user()->stdinstrumentset !== $row->id)
    <a href="#" wire:click.prevent="clickToMakeDefault({{ $row->id }})">
        <div class="bg-blue-500 cursor-pointer text-gray-300 px-3 py-2 m-1 rounded-sm text-sm">
            {{__('Make default')}}
        </div>
    </a>
@else
    <div class="bg-gray-500 cursor-not-allowed text-gray-300 px-3 py-2 m-1 rounded-sm text-sm">
        {{ __('Default') }}
    </div>
@endif

@include('actions.partials.delete', ['row' => $row, 'locked' => auth()->user()->stdinstrumentset == $row->id])

<x-app-layout>
    <div>
        <div class="max-w-screen mx-auto bg-gray-900 px-2 py-10 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight">
                    {{ __('Drawings of the observations found') }}
                    <span class="ml-2 text-base font-normal text-gray-400">({{ number_format($drawings->total()) }})</span>
                </h2>
                <x-button gray icon="arrow-left" class="mb-2" href="{{ $backUrl }}">
                    {{ __('Back to the search results') }}
                </x-button>
            </div>
            <div class="mt-2">
                <x-card>
                    <div class="flex flex-wrap px-5">
                        @if ($drawings->isEmpty())
                            <div class="text-center text-gray-300">{{ __('None of the observations found has a drawing.') }}</div>
                        @endif

                        @foreach ($drawings as $observation)
                            @php
                                $observer_key = $observation->observer_username;
                                $observer_name = \App\Services\Observations\ObservationCardData::instance()->user($observer_key)?->name ?? $observer_key ?? __('Unknown');
                                $observation_date = $observation->observed_on ? \Illuminate\Support\Carbon::parse($observation->observed_on)->toDateString() : null;
                            @endphp
                            <div class="mt-3 max-w-xl pr-3">
                                @if ($observation->target_type === \App\Models\Observation::TYPE_COMET)
                                    <x-sketch-comet :unified_observation="$observation" :observer_name="$observer_name"
                                        :observer_username="$observer_key" :observation_date="$observation_date" />
                                @else
                                    <x-sketch-deepsky :observation_id="$observation->id" :observer_name="$observer_name"
                                        :observer_username="$observer_key" :observation="$observation"
                                        :unified_observation="$observation" :drawing_id="$observation->drawing_filename"
                                        :observation_date="$observation_date" />
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-4">{{ $drawings->links() }}</div>
                </x-card>
            </div>
        </div>
    </div>
</x-app-layout>

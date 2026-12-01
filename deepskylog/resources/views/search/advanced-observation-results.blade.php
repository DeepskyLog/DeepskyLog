@extends('layouts.app')

@section('body_class', 'advanced-observation-search-results')

@section('content')
    <div class="w-full mt-6 px-2">
        <div class="p-4 pb-2 w-full bg-gray-800 rounded-lg dsl-search-card">
            @php
                $exportParams = collect($filters ?? [])->reject(function ($value) {
                    if (is_array($value)) {
                        return collect($value)
                            ->flatten()
                            ->every(fn($item) => trim((string) $item) === '');
                    }

                    return $value === null || trim((string) $value) === '';
                })->all();

                $exportPdfUrl = route('observations.search.pdf', $exportParams);
                $exportSkylistUrl = route('observations.search.skylist', $exportParams);
                $exportObsUrl = route('observations.search.obs', $exportParams);
                $exportOalUrl = route('observations.search.oal', $exportParams);
                $exportIcqUrl = route('observations.search.icq', $exportParams);
                $exportAavsoUrl = route('observations.search.aavso', $exportParams);
                $exportZipUrl = route('observations.zip', $exportParams);
                $extractObjectsUrl = route('observations.search.objects', $exportParams);
                $drawingsUrl = route('observations.search.drawings', $exportParams);
            @endphp
            <div class="mb-3 flex items-center gap-3 flex-wrap">
                <h2 class="text-lg font-semibold text-gray-200">{{ __('Advanced observation search results') }}</h2>
                <a href="{{ route('search.observations.advanced', $filters ?? []) }}"
                   class="ml-2 inline-flex items-center gap-1 text-sm text-indigo-400 hover:text-indigo-300 transition">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <path d="M15 19l-7-7 7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    {{ __('Refine search') }}
                </a>
                <div class="ml-auto flex items-center gap-3">
                    <a href="{{ $drawingsUrl }}"
                       class="px-4 py-1.5 rounded text-sm font-medium bg-indigo-700 hover:bg-indigo-600 text-white transition-colors">
                        {{ __('Show all drawings') }}
                    </a>
                    <a href="{{ $extractObjectsUrl }}"
                       class="px-4 py-1.5 rounded text-sm font-medium bg-indigo-700 hover:bg-indigo-600 text-white transition-colors">
                        {{ __('Extract objects') }}
                    </a>
                    <x-menu.dropdown :width="72">
                        <x-slot name="trigger">
                            <button type="button"
                                    x-ref="trigger"
                                    @click="open = !open"
                                    aria-haspopup="true"
                                    :aria-expanded="open.toString()"
                                    class="inline-flex items-center gap-2 rounded-md border border-indigo-400/50 bg-indigo-600 px-4 py-1.5 text-sm font-medium text-white shadow-[0_0_0_1px_rgba(255,255,255,0.08)] transition hover:bg-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-300">
                                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                                    <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                                <span>{{ __('Export') }}</span>
                            </button>
                        </x-slot>

                        <x-menu.item href="{{ $exportPdfUrl }}" target="_blank" rel="nofollow noopener noreferrer" data-first>
                            {{ __('Export PDF') }}
                        </x-menu.item>
                        <x-menu.item href="{{ $exportSkylistUrl }}" target="_blank" rel="nofollow noopener noreferrer">
                            {{ __('Export SkySafari') }}
                        </x-menu.item>
                        <x-menu.item href="{{ $exportObsUrl }}" target="_blank" rel="nofollow noopener noreferrer">
                            {{ __('Export AstroPlanner (.obs)') }}
                        </x-menu.item>
                        <x-menu.item href="{{ $exportOalUrl }}" target="_blank" rel="nofollow noopener noreferrer">
                            {{ __('Export OAL') }}
                        </x-menu.item>
                        <x-menu.item href="{{ $exportIcqUrl }}" target="_blank" rel="nofollow noopener noreferrer">
                            {{ __('Export comets for COBS (ICQ)') }}
                        </x-menu.item>
                        @auth
                            <x-menu.item href="{{ $exportAavsoUrl }}" target="_blank" rel="nofollow noopener noreferrer">
                                {{ __('Export my variable star estimates for the AAVSO') }}
                            </x-menu.item>
                        @endauth
                        <x-menu.item href="{{ $exportZipUrl }}" rel="nofollow" data-last>
                            {{ auth()->user()?->isAdministrator() ? __('Zip file with drawings') : __('Zip file with my drawings') }}
                        </x-menu.item>
                    </x-menu.dropdown>
                    <x-expand-all-details table="observation-search-table" />
                </div>
            </div>

            <div class="w-full">
                @livewire('observation-search-table', ['filters' => $filters ?? []], key('advanced-observation-search-table'))
            </div>
        </div>
    </div>

    <x-observation-drawing-modal />
@endsection
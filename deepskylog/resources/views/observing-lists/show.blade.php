<x-app-layout>
    @if ($list->public)
        @push('head')
            @php
                $ogTitle = html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    . ' — ' . __('Observing list by') . ' ' . $list->owner->name;
                $ogDescription = $list->description
                    ? \Illuminate\Support\Str::limit(html_entity_decode(strip_tags($list->description), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 200)
                    : __(':count deep-sky objects curated by :owner on DeepskyLog.', [
                        'count' => $items->total(),
                        'owner' => $list->owner->name,
                    ]);
            @endphp
            <meta property="og:type" content="website" />
            <meta property="og:title" content="{{ $ogTitle }}" />
            <meta property="og:description" content="{{ $ogDescription }}" />
            <meta property="og:url" content="{{ url()->current() }}" />
            <meta property="og:image" content="{{ url('/images/logo2.png') }}" />
            <meta property="og:site_name" content="DeepskyLog" />
            <meta name="twitter:card" content="summary" />
            <meta name="twitter:title" content="{{ $ogTitle }}" />
            <meta name="twitter:description" content="{{ $ogDescription }}" />
        @endpush
    @endif

    <div>
        <div class="mx-auto max-w-screen-xl xl:max-w-full bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">

            {{-- Header --}}
            <header class="mb-6">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="min-w-0 grow basis-72">
                        <h1 class="text-2xl font-extrabold text-white">{{ html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8') }}</h1>
                        <p class="text-sm text-gray-400 mt-1">
                            {{ __('by') }}
                            <a href="{{ route('observer.show', $list->owner->slug) }}" class="text-gray-200 hover:underline font-medium">{{ $list->owner->name }}</a>
                            @if ($list->public)
                                &bull; <span class="text-green-400 text-xs">{{ __('Public') }}</span>
                            @else
                                &bull; <span class="text-gray-500 text-xs">{{ __('Private') }}</span>
                            @endif
                            &bull; {{ __('created') }} {{ $list->created_at->translatedFormat('j M Y') }}
                        </p>
                        {{-- The clubs of the viewer the list is shared with --}}
                        @foreach ($clubs as $club)
                            <p class="text-sm text-gray-400 mt-1">
                                @if ($club->pivot->members_edit)
                                    {{ __('Edited together by the members of') }}
                                @else
                                    {{ __('Shared with') }}
                                @endif
                                <a href="{{ route('clubs.show', $club) }}" class="text-gray-200 hover:underline font-medium">{{ html_entity_decode($club->name, ENT_QUOTES | ENT_HTML5, 'UTF-8') }}</a>
                                &bull;
                                <a href="{{ route('clubs.lists.progress', [$club, $list]) }}" class="text-blue-400 hover:underline">{{ __('Who has seen what') }}</a>
                            </p>
                        @endforeach
                        {{-- The viewer's own note on a list they are working on --}}
                        @if ($isPinned)
                            <div class="mt-2 max-w-xl">
                                <span class="text-xs font-semibold uppercase tracking-wide text-amber-400">{{ __('Working on') }}</span>
                                @include('observing-lists.partials.pin-note', ['list' => $list, 'note' => $pinNote])
                            </div>
                        @endif
                    </div>

                    {{-- Action buttons --}}
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        @auth
                            {{-- Active indicator / set active (only owners and subscribers may activate a list) --}}
                            @can('setAsActive', $list)
                            @if ($isActive)
                                <span class="inline-flex items-center gap-1 px-3 py-1.5 bg-blue-700 text-blue-100 rounded text-xs font-semibold">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                    </svg>
                                    {{ __('Active list') }}
                                </span>
                            @else
                                <form method="POST" action="{{ route('observing-list.set-active', $list) }}">
                                    @csrf
                                    <button type="submit"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 bg-blue-700 hover:bg-blue-700 text-white rounded text-xs font-semibold">
                                        {{ __('Set as active') }}
                                    </button>
                                </form>
                            @endif
                            @endcan

                            {{-- "Working on" (owner, or a subscriber of a public list) --}}
                            @can('pin', $list)
                                @include('observing-lists.partials.pin-toggle', ['list' => $list, 'pinned' => $isPinned, 'note' => $pinNote])
                            @elseif ($isPinned)
                                @include('observing-lists.partials.pin-toggle', ['list' => $list, 'pinned' => true, 'note' => $pinNote])
                            @endcan

                            {{-- At the eyepiece (AtTheEyepieceController), for a list with objects --}}
                            @if ($list->items()->exists())
                                <a href="{{ route('observing-list.eyepiece', $list) }}"
                                   class="inline-flex items-center gap-1 px-3 py-1.5 bg-red-800 hover:bg-red-700 text-white rounded text-xs font-semibold">
                                    {{ __('At the eyepiece') }}
                                </a>
                                @push('scripts')
                                    <script>
                                        // Keeps this page for use without a connection (public/sw.js)
                                        if ('serviceWorker' in navigator) {
                                            navigator.serviceWorker.register('/sw.js').catch(function () {});
                                        }
                                    </script>
                                @endpush
                            @endif

                            {{-- Subscribe / Unsubscribe (for non-owners) --}}
                            @if (!$isOwner && $list->public)
                                @if ($isSubscribed)
                                    <form method="POST" action="{{ route('observing-list.unsubscribe', $list) }}">
                                        @csrf
                                        <button type="submit"
                                            class="inline-flex items-center px-3 py-1.5 bg-gray-700 hover:bg-red-800 text-gray-200 hover:text-white rounded text-xs font-semibold">
                                            {{ __('Unsubscribe') }}
                                        </button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('observing-list.subscribe', $list) }}">
                                        @csrf
                                        <button type="submit"
                                            class="inline-flex items-center px-3 py-1.5 bg-green-700 hover:bg-green-600 text-white rounded text-xs font-semibold">
                                            {{ __('Subscribe') }}
                                        </button>
                                    </form>
                                @endif
                            @endif

                            {{-- Edit / Delete (owner; import and notes also the members of a club that edits the list together) --}}
                            @if ($isOwner)
                                <a href="{{ route('observing-list.edit', $list) }}"
                                   class="inline-flex items-center px-3 py-1.5 bg-gray-700 hover:bg-gray-600 text-gray-200 rounded text-xs font-semibold">
                                    {{ __('Edit') }}
                                </a>
                            @endif
                            @if ($canEdit)
                                @include('observing-lists.partials.import-modal')
                                <form method="POST" action="{{ route('observing-list.items.autofill-notes', $list) }}"
                                      onsubmit="return confirm('{{ __('Fill in the longest observation note for every object that has no note yet?') }}')">
                                    @csrf
                                    <button type="submit"
                                        class="inline-flex items-center px-3 py-1.5 bg-indigo-700 hover:bg-indigo-600 text-white rounded text-xs font-semibold">
                                        {{ __('Autofill notes') }}
                                    </button>
                                </form>
                            @endif
                            @if ($isOwner)
                                <form method="POST" action="{{ route('observing-list.empty', $list) }}"
                                      onsubmit="return confirm('{{ __('Remove all items from this list?') }}')">
                                    @csrf
                                    <button type="submit"
                                        class="inline-flex items-center px-3 py-1.5 bg-orange-700 hover:bg-orange-800 text-white rounded text-xs font-semibold">
                                        {{ __('Empty list') }}
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('observing-list.destroy', $list) }}"
                                      onsubmit="return confirm('{{ __('Delete this list and all its items?') }}')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit"
                                        class="inline-flex items-center px-3 py-1.5 bg-red-700 hover:bg-red-700 text-white rounded text-xs font-semibold">
                                        {{ __('Delete list') }}
                                    </button>
                                </form>
                            @endif
                        @endauth
                    </div>
                </div>

                @if ($list->description)
                    <div class="mt-4 text-gray-300 text-sm leading-relaxed">
                        {!! nl2br(e($list->description)) !!}
                    </div>
                @endif

                {{-- Stats row --}}
                <div class="mt-4 flex items-center gap-6 text-sm text-gray-400">
                    <span>{{ $items->total() }} {{ __('objects') }}</span>
                    <span class="inline-flex items-center gap-1">
                        <span>{{ $list->likes_count }} {{ __('likes') }}</span>
                        <x-likers-button kind="observing-list" :target="$list->id" :count="$list->likes_count" data-list-likers class="!py-0" />
                    </span>
                    <span>{{ $list->comments_count }} {{ __('comments') }}</span>
                    @if ($list->public)
                        <span>{{ $list->subscriptions()->count() }} {{ __('subscribers') }}</span>
                    @endif
                </div>

                {{-- Social sharing (public lists only) --}}
                @if ($list->public)
                    @php
                        $shareUrl = url()->current();
                        $shareListName = html_entity_decode($list->name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $shareOwner = $list->owner->name;
                        $shareCount = $items->total();
                        $shareText = __('Check out this observing list on DeepskyLog: ":list" by :owner – :count deep-sky objects!', [
                            'list'  => $shareListName,
                            'owner' => $shareOwner,
                            'count' => $shareCount,
                        ]) . ' #astronomy #deepsky #deepskylog';
                        $shareSubject = $shareListName . ' — ' . __('Observing list on DeepskyLog');
                        $shareBody    = $shareText . "\n\n" . $shareUrl;
                        $shareTwitter  = 'https://twitter.com/intent/tweet?text=' . rawurlencode($shareText . "\n" . $shareUrl);
                        $shareFacebook = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($shareUrl) . '&quote=' . rawurlencode($shareText);
                        $shareWhatsapp = 'https://wa.me/?text=' . rawurlencode($shareText . "\n" . $shareUrl);
                        $shareMailto   = 'mailto:?subject=' . rawurlencode($shareSubject) . '&body=' . rawurlencode($shareBody);
                    @endphp
                    <div class="mt-3 flex items-center gap-2">
                        <span class="text-xs text-gray-500 mr-1">{{ __('Share:') }}</span>
                        <a href="{{ $shareTwitter }}" target="_blank" rel="noopener noreferrer"
                           title="{{ __('Share on X') }}"
                           class="social-button hover text-gray-400 hover:text-white transition-colors">
                            <span class="fab fa-square-x-twitter text-lg"></span>
                        </a>
                        <a href="{{ $shareFacebook }}" target="_blank" rel="noopener noreferrer"
                           title="{{ __('Share on Facebook') }}"
                           class="social-button hover text-gray-400 hover:text-white transition-colors">
                            <span class="fab fa-facebook-square text-lg"></span>
                        </a>
                        <a href="{{ $shareWhatsapp }}" target="_blank" rel="noopener noreferrer"
                           title="{{ __('Share on WhatsApp') }}"
                           class="social-button hover text-gray-400 hover:text-white transition-colors">
                            <span class="fab fa-square-whatsapp text-lg"></span>
                        </a>
                        <a href="{{ $shareMailto }}"
                           title="{{ __('Share by email') }}"
                           class="social-button hover text-gray-400 hover:text-white transition-colors">
                            <span class="fas fa-envelope text-lg"></span>
                        </a>
                        <a href="{{ $shareUrl }}" id="obs-list-clip"
                           title="{{ __('Copy link') }}"
                           rel="nofollow noopener noreferrer"
                           class="social-button hover text-gray-400 hover:text-white transition-colors">
                            <span class="fas fa-share text-lg"></span>
                        </a>
                    </div>
                @endif

                {{-- Like button (for non-owners on public lists) --}}
                @auth
                @if (!$isOwner && $list->public)
                    <div class="mt-3">
                        <button id="like-btn"
                            data-liked="{{ $isLiked ? '1' : '0' }}"
                            data-url="{{ route('observing-list.toggle-like', $list) }}"
                            class="inline-flex items-center gap-2 px-3 py-1.5 rounded text-xs font-semibold transition-colors
                                {{ $isLiked ? 'bg-pink-700 text-white' : 'bg-gray-700 text-gray-300 hover:bg-pink-700 hover:text-white' }}">
                            <svg class="w-4 h-4" fill="{{ $isLiked ? 'currentColor' : 'none' }}" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"/>
                            </svg>
                            <span id="like-label">{{ $isLiked ? __('Liked') : __('Like') }}</span>
                            <span id="like-count">{{ $list->likes_count }}</span>
                        </button>
                    </div>
                @endif
                @endauth
            </header>

            <div class="grid grid-cols-1 gap-6">

                {{-- Items list --}}
                <section>
                    @php
                        $tableFilters = [
                            'observing_lists' => [(string) $list->id],
                            'observing_lists_mode' => 'in',
                            'well_placed_month' => $wellPlacedMonth,
                        ];
                        $showAddColumn = !($list->public && !$canEdit);
                        $exportNamesBase = route('observing-list.export.names.pdf', $list);
                        $exportTableBase = route('observing-list.export.table.pdf', $list);
                        $exportArgoBase = route('observing-list.export.argo', $list);
                        $exportSkylistBase = route('observing-list.export.skylist', $list);
                        $exportStxtBase = route('observing-list.export.stxt', $list);
                        $exportApdBase = route('observing-list.export.apd', $list);
                        $exportOalBase = route('observing-list.export.oal', $list);
                        $exportStellariumBase = route('observing-list.export.stellarium', $list);
                        $exportPifinderBase = route('observing-list.export.pifinder', $list);
                        $exportTimedOption = $list->hasPlannedTimes();
                    @endphp

                    <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
                        <h2 class="text-lg font-semibold text-white">{{ __('Objects') }}</h2>

                        {{-- Add one object by name (owner) --}}
                        @auth
                            @can('addItem', $list)
                                <form method="POST" action="{{ route('observing-list.items.store', $list) }}"
                                      class="flex flex-wrap items-start gap-2">
                                    @csrf
                                    <div>
                                        <label for="add-object-name" class="sr-only">{{ __('Object name') }}</label>
                                        <input type="text" id="add-object-name" name="object_name" maxlength="255" required
                                               value="{{ old('object_name') }}"
                                               placeholder="{{ __('e.g. M 31, NGC 224') }}"
                                               class="w-56 bg-gray-800 border border-gray-600 rounded-md text-gray-100 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 @error('object_name') border-red-500 @enderror">
                                        @error('object_name')
                                            <p class="text-red-400 text-xs mt-1">{{ $message }}</p>
                                        @enderror
                                    </div>
                                    <button type="submit"
                                        class="inline-flex items-center px-3 py-1.5 bg-blue-700 hover:bg-blue-700 text-white rounded text-sm font-semibold">
                                        {{ __('Add object') }}
                                    </button>
                                </form>
                            @endcan
                        @endauth
                    </div>

                    @if ($items->isEmpty())
                        @if ($canEdit)
                            {{-- How to fill a list (#378) --}}
                            <div class="rounded-lg border border-gray-700 bg-gray-800 p-5 text-sm text-gray-300">
                                <h3 class="text-base font-semibold text-white mb-1">{{ __('How to add objects to this list') }}</h3>
                                <p class="text-gray-400 mb-4">{{ __('An observing list holds the objects you want to observe. Your observations stay in your observation log.') }}</p>

                                <ol class="space-y-4 list-inside" style="list-style-type: decimal">
                                    <li>
                                        <span class="font-medium text-gray-100">{{ __('Type the name of an object') }}</span>
                                        {{ __('in the field above, for instance M 31, NGC 7000 or Jupiter.') }}
                                    </li>
                                    <li>
                                        <span class="font-medium text-gray-100">{{ __('Add objects while you browse.') }}</span>
                                        {{ __('Make this your active list: every object page then has a button to add the object to it, and the search results and the nearby objects of an object page can add all their objects at once.') }}
                                        <div class="mt-2 flex flex-wrap items-center gap-2">
                                            @if ($isActive)
                                                <span class="inline-flex items-center px-3 py-1.5 bg-blue-700 text-blue-100 rounded text-xs font-semibold">
                                                    {{ __('This is your active list.') }}
                                                </span>
                                            @else
                                                <form method="POST" action="{{ route('observing-list.set-active', $list) }}">
                                                    @csrf
                                                    <button type="submit"
                                                        class="inline-flex items-center px-3 py-1.5 bg-blue-700 hover:bg-blue-700 text-white rounded text-xs font-semibold">
                                                        {{ __('Make this my active list') }}
                                                    </button>
                                                </form>
                                            @endif
                                            <a href="{{ route('search.advanced') }}"
                                               class="inline-flex items-center px-3 py-1.5 bg-gray-700 hover:bg-gray-600 text-gray-200 rounded text-xs font-semibold">
                                                {{ __('Search objects') }}
                                            </a>
                                        </div>
                                    </li>
                                    <li>
                                        <span class="font-medium text-gray-100">{{ __('Import a file') }}</span>
                                        {{ __('from Argo Navis, SkySafari, SkyTools or AstroPlanner, a CSV file with the object names in the first column, or an OAL file.') }}
                                        <div class="mt-2">
                                            <button type="button" x-data @click="$dispatch('open-list-import')"
                                                class="inline-flex items-center px-3 py-1.5 bg-green-700 hover:bg-green-600 text-white rounded text-xs font-semibold">
                                                {{ __('Import objects') }}
                                            </button>
                                        </div>
                                    </li>
                                </ol>
                            </div>
                        @else
                            <p class="text-gray-400 text-sm">{{ __('This list has no objects yet.') }}</p>
                        @endif
                    @else
                        <div class="bg-gray-800 rounded-lg p-4 dsl-search-card">
                            <div class="mb-3 flex items-center gap-3 flex-wrap">
                                @if ($seasons)
                                    {{-- Seasonal planner: only the objects well placed in a month --}}
                                    <form method="GET" action="{{ route('observing-list.show', $list) }}" class="flex flex-wrap items-center gap-2 text-sm">
                                        <label for="well-placed-month" class="text-gray-300">{{ __('Well placed in') }}</label>
                                        <select id="well-placed-month" name="month" onchange="this.form.submit()"
                                            class="bg-gray-900 border border-gray-600 rounded-md text-gray-100 py-1 pl-2 pr-8 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500">
                                            <option value="">{{ __('Any month') }}</option>
                                            @for ($m = 1; $m <= 12; $m++)
                                                <option value="{{ $m }}" @selected($wellPlacedMonth === $m)>{{ \Carbon\Carbon::create(2000, $m, 1)->translatedFormat('F') }}</option>
                                            @endfor
                                        </select>
                                        <noscript><button type="submit" class="px-2 py-1 bg-gray-700 rounded text-gray-200">{{ __('Show') }}</button></noscript>
                                        @if ($wellPlacedMonth !== $seasons->currentMonth)
                                            <a href="{{ route('observing-list.show', ['list' => $list, 'month' => $seasons->currentMonth]) }}"
                                               class="inline-flex items-center px-3 py-1.5 bg-blue-700 hover:bg-blue-700 text-white rounded text-xs font-semibold">
                                                {{ __("What's up this month") }}
                                            </a>
                                        @endif
                                        @if ($wellPlacedMonth)
                                            <a href="{{ route('observing-list.show', $list) }}" class="text-xs text-gray-400 hover:text-gray-200 underline">{{ __('Show all objects') }}</a>
                                        @endif
                                    </form>
                                @endif
                                <div class="relative flex w-full flex-wrap items-center gap-2 sm:ml-auto sm:w-auto" x-data="{ open: false, timed: @js($exportTimedOption), exportUrl(base) { return this.timed ? base + '?timed=1' : base } }" x-cloak>
                                    @auth
                                        @include('object-sets.link', ['params' => ['source' => 'list', 'list' => $list->slug]])
                                        @include('object-report.link', ['params' => ['source' => 'list', 'list' => $list->slug]])
                                    @endauth
                                    <div class="inline-block sm:relative text-left">
                                        <button type="button" @click="open = !open" @keydown.escape="open = false"
                                            class="inline-flex items-center gap-2 text-sm font-medium px-3 py-1.5 rounded-md bg-indigo-600 text-white hover:bg-indigo-700 active:opacity-90 focus:outline-none focus:ring-2 focus:ring-indigo-400 transition"
                                            aria-haspopup="true" :aria-expanded="open.toString()">
                                            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                                                <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                            </svg>
                                            <span>{{ __('More exports') }}</span>
                                        </button>

                                        <div x-show="open" x-transition @click.outside="open = false"
                                            class="absolute left-0 top-full mt-2 sm:left-auto sm:right-0 w-56 rounded-md shadow-lg bg-gray-800 ring-1 ring-black ring-opacity-5 focus:outline-none z-50"
                                            style="display:none;">
                                            <div class="py-1 text-sm text-gray-100" role="menu" aria-orientation="vertical">
                                                @if ($exportTimedOption)
                                                    <label class="flex items-center gap-2 px-4 py-2 border-b border-gray-700 cursor-pointer">
                                                        <input type="checkbox" x-model="timed" class="rounded border-gray-600 bg-gray-900 text-indigo-600 focus:ring-indigo-500">
                                                        <span>{{ __('Only the objects with a time') }}</span>
                                                    </label>
                                                @endif
                                                <a href="{{ $exportNamesBase }}" :href="exportUrl(@js($exportNamesBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export names (PDF)') }}</a>
                                                <a href="{{ $exportTableBase }}" :href="exportUrl(@js($exportTableBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export table (PDF)') }}</a>
                                                <a href="{{ $exportArgoBase }}" :href="exportUrl(@js($exportArgoBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export Argo Navis') }}</a>
                                                <a href="{{ $exportSkylistBase }}" :href="exportUrl(@js($exportSkylistBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export SkySafari (.skylist)') }}</a>
                                                <a href="{{ $exportStxtBase }}" :href="exportUrl(@js($exportStxtBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export SkyTools (.txt)') }}</a>
                                                <a href="{{ $exportApdBase }}" :href="exportUrl(@js($exportApdBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export AstroPlanner (.apd)') }}</a>
                                                <a href="{{ $exportStellariumBase }}" :href="exportUrl(@js($exportStellariumBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export Stellarium (.sol)') }}</a>
                                                <a href="{{ $exportPifinderBase }}" :href="exportUrl(@js($exportPifinderBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export PiFinder (.pifinder)') }}</a>
                                                <a href="{{ $exportOalBase }}" :href="exportUrl(@js($exportOalBase))" target="_blank" rel="nofollow noopener noreferrer"
                                                    class="block px-4 py-2 hover:bg-gray-700" role="menuitem">{{ __('Export OAL') }}</a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            @if ($seasons)
                                <p class="mb-3 text-xs text-gray-400">
                                    {{ __('Months: at least :hours hour above :altitude° in the dark hours of the 15th, from :location.', [
                                        'hours' => (int) \App\Services\SeasonalVisibility::MIN_HOURS,
                                        'altitude' => (int) \App\Services\SeasonalVisibility::MIN_ALTITUDE,
                                        'location' => html_entity_decode((string) $seasons->location?->name),
                                    ]) }}
                                    {{ __('An object that never stays that long that high counts in the months it is at its highest in the dark hours.') }}
                                    @if ($wellPlacedMonth)
                                        {{ __('Planets and comets move, so this filter leaves them out.') }}
                                    @endif
                                    @guest
                                        {{ __('Log in to use your standard location.') }}
                                    @endguest
                                </p>
                            @endif

                            @auth
                                {{-- When to observe each object in a night --}}
                                @livewire('observing-list-times-panel', ['listId' => $list->id], key('observing-list-times-' . $list->id))
                            @endauth

                            <div class="w-full">
                                @livewire('advanced-object-search-table', ['filters' => $tableFilters, 'showAddColumn' => $showAddColumn], key('observing-list-table-' . $list->id . '-' . $wellPlacedMonth))
                            </div>
                        </div>

                        @auth
                            @livewire('observing-list-notes', ['listId' => $list->id], key('observing-list-notes-' . $list->id))
                        @endauth
                    @endif
                </section>

                {{-- Comments section --}}
                <section>
                    <h2 class="text-lg font-semibold text-white mb-3">{{ __('Comments') }}</h2>

                    @if ($comments->isEmpty())
                        <p class="text-gray-400 text-sm mb-4">{{ __('No comments yet.') }}</p>
                    @else
                        <div class="space-y-3 mb-4">
                            @foreach ($comments as $comment)
                                <div class="bg-gray-800 p-3 rounded-lg border border-gray-700">
                                    <div class="flex items-center justify-between mb-1">
                                        <span class="text-xs font-medium text-gray-300">{{ $comment->user->name }}</span>
                                        <div class="flex items-center gap-2">
                                            <span class="text-xs text-gray-500">{{ $comment->created_at->diffForHumans() }}</span>
                                            @if ($comment->canBeDeletedBy(auth()->user()))
                                                <form method="POST"
                                                      action="{{ route('observing-list.comments.destroy', [$list, $comment->id]) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="text-gray-400 hover:text-red-400" title="{{ __('Delete') }}">
                                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                                        </svg>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                    <p class="text-sm text-gray-300">{{ $comment->body }}</p>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Add comment form --}}
                    @auth
                        @if (auth()->user()->can('comment', $list))
                            <form method="POST" action="{{ route('observing-list.comments.store', $list) }}">
                                @csrf
                                <textarea
                                    name="body"
                                    rows="3"
                                    required
                                    maxlength="2000"
                                    placeholder="{{ __('Add a comment…') }}"
                                    class="w-full bg-gray-800 border border-gray-600 rounded-md text-gray-100 text-sm px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500 resize-none"
                                ></textarea>
                                @error('body')
                                    <p class="text-red-400 text-xs mt-1">{{ $message }}</p>
                                @enderror
                                <button type="submit"
                                    class="mt-2 text-xs px-3 py-1.5 bg-blue-700 hover:bg-blue-700 text-white rounded font-semibold">
                                    {{ __('Post comment') }}
                                </button>
                            </form>
                        @endif
                    @endauth
                </section>

            </div>

            <div class="mt-6">
                @auth
                    <a href="{{ route('observing-lists.index') }}" class="text-gray-400 hover:text-gray-200 text-sm">
                        &larr; {{ __('Back to my lists') }}
                    </a>
                @else
                    <a href="{{ route('observing-lists.discover') }}" class="text-gray-400 hover:text-gray-200 text-sm">
                        &larr; {{ __('Back to public lists') }}
                    </a>
                @endauth
            </div>

        </div>
    </div>

    {{-- Like button + copy link JavaScript --}}
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Like button
            const btn = document.getElementById('like-btn');
            if (btn) {
                btn.addEventListener('click', function () {
                    const url = btn.dataset.url;

                    fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                            'Accept': 'application/json',
                        },
                    })
                    .then(res => res.json())
                    .then(data => {
                        btn.dataset.liked = data.liked ? '1' : '0';
                        document.getElementById('like-label').textContent = data.liked ? '{{ __('Liked') }}' : '{{ __('Like') }}';
                        document.getElementById('like-count').textContent = data.likes_count;
                        const likers = document.querySelector('[data-list-likers]');
                        if (likers) likers.hidden = Number(data.likes_count) === 0;
                        const svg = btn.querySelector('svg');
                        if (svg) svg.setAttribute('fill', data.liked ? 'currentColor' : 'none');
                        btn.classList.toggle('bg-pink-700', data.liked);
                        btn.classList.toggle('text-white', data.liked);
                        btn.classList.toggle('bg-gray-700', !data.liked);
                        btn.classList.toggle('text-gray-300', !data.liked);
                    })
                    .catch(() => {});
                });
            }

            // Copy link button
            const clipBtn = document.getElementById('obs-list-clip');
            if (clipBtn) {
                clipBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    const url = clipBtn.getAttribute('href');
                    if (navigator.clipboard) {
                        navigator.clipboard.writeText(url).then(function () {
                            const icon = clipBtn.querySelector('span');
                            if (icon) {
                                icon.classList.remove('fa-share');
                                icon.classList.add('fa-check');
                                setTimeout(function () {
                                    icon.classList.remove('fa-check');
                                    icon.classList.add('fa-share');
                                }, 2000);
                            }
                        });
                    }
                });
            }
        });
    </script>
</x-app-layout>

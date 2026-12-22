<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">

<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <meta name="share-notice" content="{{ __('The text has been copied: paste it into your Facebook post.') }}" />
    <meta name="share-facebook-open" content="{{ __('Open Facebook') }}" />
    <meta name="share-cancel" content="{{ __('Cancel') }}" />
    <meta name="share-image-notice" content="{{ __('The sketch has been copied: paste it (Ctrl+V) into your post on X.') }}" />
    <meta name="share-image-mail-notice" content="{{ __('The sketch has been copied: paste it (Ctrl+V) into your mail.') }}" />
    <meta name="share-retry-notice" content="{{ __('The sketch is ready: tap the share button again.') }}" />

    {{-- The front page has only the name of the site --}}
    <title>{{ request()->is('/') ? config('app.name', 'DeepskyLog') : \App\Support\PageTitle::for((string) ($title ?? ''), (string) ($header ?? ''), (string) ($slot ?? $__env->yieldContent('content'))) }}</title>
    <meta name="theme-color" content="#111827" />
    <link rel="manifest" href="/manifest.webmanifest" />
    <link rel="apple-touch-icon" href="/images/icons/icon-192.png" />
    @include('partials.night-mode')
    <script>
        // Keep the browser's timezone in a cookie: "today" in the ephemeris
        // aside of guests is today in their timezone (EphemerisDate). On the
        // first visit, or after a change, the aside recalculates once.
        (function() {
            try {
                var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
                if (!tz) return;
                var m = document.cookie.match(/(?:^|;\s*)dsl_tz=([^;]*)/);
                if (m && decodeURIComponent(m[1]) === tz) return;
                document.cookie = 'dsl_tz=' + encodeURIComponent(tz) + ';path=/;max-age=31536000;SameSite=Lax'
                    + (location.protocol === 'https:' ? ';Secure' : '');
                document.addEventListener('livewire:initialized', function() {
                    window.Livewire.dispatch('dsl-timezone-detected');
                });
            } catch (e) {}
        })();
    </script>
    <script>
        (function() {
            try {
                if (!(location && location.search && String(location.search).indexOf('dsl_debug=1') !== -1)) return;

                var isSuspect = function(s) {
                    try {
                        if (!s && s !== 0) return false;
                        var raw = String(s || '');
                        if (!raw) return false;
                        if (raw.indexOf('/object/') !== -1) return true;
                        if (/m-\d+$/.test(raw)) return true;
                    } catch (e) {
                        return false;
                    }
                    return false;
                };

                var origScriptDesc = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
                if (origScriptDesc && origScriptDesc.set) {
                    Object.defineProperty(HTMLScriptElement.prototype, 'src', {
                        set: function(v) {
                            try {
                                if (isSuspect(v)) console.warn(
                                    '[dsl-debug][early] script.src assigned suspicious value', v,
                                    '\nStack:', new Error().stack);
                            } catch (e) {}
                            return origScriptDesc.set.call(this, v);
                        },
                        get: origScriptDesc.get,
                        configurable: true,
                        enumerable: true
                    });
                }

                var origSetAttr = Element.prototype.setAttribute;
                Element.prototype.setAttribute = function(name, value) {
                    try {
                        if (this && this.tagName && this.tagName.toLowerCase() === 'script' && String(name)
                            .toLowerCase() === 'src') {
                            if (isSuspect(value)) console.warn('[dsl-debug][early] setAttribute("src") on script',
                                value, '\nStack:', new Error().stack);
                        }
                    } catch (e) {}
                    return origSetAttr.call(this, name, value);
                };

                // Observe additions quickly (only while debugging)
                try {
                    var moEarly = new MutationObserver(function(muts) {
                        muts.forEach(function(m) {
                            try {
                                if (m.type === 'childList' && m.addedNodes && m.addedNodes.length) {
                                    m.addedNodes.forEach(function(n) {
                                        try {
                                            if (n && n.tagName && n.tagName.toLowerCase() ===
                                                'script') {
                                                var raw = n.getAttribute && n.getAttribute(
                                                    'src');
                                                if (raw && isSuspect(raw)) console.warn(
                                                    '[dsl-debug][early] added script node',
                                                    raw, '\nStack:', new Error().stack);
                                            }
                                        } catch (e) {}
                                    });
                                }
                            } catch (e) {}
                        });
                    });
                    moEarly.observe(document.documentElement || document, {
                        childList: true,
                        subtree: true
                    });
                } catch (e) {}

                try {
                    window.addEventListener('error', function(evt) {
                        try {
                            console.warn('[dsl-debug][early error]', evt && evt.message, 'filename=', evt && evt
                                .filename, 'lineno=', evt && evt.lineno, 'colno=', evt && evt.colno,
                                '\nerrorObjStack=', evt && evt.error && evt.error.stack);
                        } catch (inner) {}
                    });
                } catch (e) {}
            } catch (e) {}
        })();
    </script>
    <style>
        /* Scoped PowerGrid tweaks for search results — responsive layout */

        /* Use auto table layout so columns adapt responsively */
        .dsl-search-card table {
            table-layout: auto !important;
            width: 100% !important;
        }

        /* Denser cells but allow wrapping by default (do not change font-size globally) */
        .dsl-search-card table th,
        .dsl-search-card table td {
            padding-top: 0.35rem !important;
            padding-bottom: 0.35rem !important;
            padding-left: 0.5rem !important;
            padding-right: 0.5rem !important;
            vertical-align: middle !important;
            white-space: normal !important;
            overflow: visible !important;
            text-overflow: clip !important;
        }

        /* Preserve explicit nowrap classes generated by PowerGrid */
        .dsl-search-card table th.whitespace-nowrap,
        .dsl-search-card table td.whitespace-nowrap {
            white-space: nowrap !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
        }

        /* Allow wrapping for columns explicitly marked whitespace-normal */
        .dsl-search-card table td[class*="whitespace-normal"],
        .dsl-search-card table th[class*="whitespace-normal"] {
            white-space: normal !important;
            overflow: visible !important;
        }

        /* By default flex items have min-width:auto, which lets them grow wider
           than their allocated flex space when their content is large — causing
           the page to scroll instead of the table's own scroll container.
           Resetting to min-width:0 keeps the flex item within its bounds so
           PowerGrid's own overflow-x:auto inner container handles the scroll. */
        body.search-results [data-dsl-main-content] {
            min-width: 0;
        }

        /* Also clip overflow at the card level to guard against any other
           source of page-level horizontal overflow on the search page.
           `clip`, not `hidden`: `hidden` turns overflow-y into `auto`, which
           cut off the top of select popovers that open upwards (the search
           field of the observer select on the advanced observation search). */
        .dsl-search-card {
            overflow-x: clip;
        }

        /* Tighten footer/filter area inside the card */
        .dsl-search-card .pg-footer,
        .dsl-search-card .pg-filter-container,
        .dsl-search-card .pg-enabled-filters-base {
            padding-top: 0.25rem !important;
            padding-bottom: 0.25rem !important;
        }

        /* When on the search results page allow the outer layout container to
           use the full viewport width so the table can expand to the available
           space (the card itself still keeps horizontal overflow confined).
           This removes the large `lg` container padding only for search results. */
        body.search-results main > .mx-auto {
            padding-left: 0 !important;
            padding-right: 0 !important;
            max-width: 100% !important;
            width: 100% !important;
        }

        /* Slightly reduce header bottom margin */
        .dsl-search-card > .mb-3 { margin-bottom: 0.35rem !important; }

        /* When the search page is active, allow the main wrapper to size naturally
           so we don't force a large viewport-minimum height and leave empty space */
        body.search-results > div:first-child { min-height: auto !important; }
    </style>

    <!-- Fonts -->
    <link rel="stylesheet" href="https://fonts.bunny.net/css2?family=Nunito:wght@400;600;700&display=swap" />

    <!-- Scripts -->
    {{-- Inline WireUI hooks (defines window.Wireui) then load WireUI client script from same origin --}}
    <script>
        window.Wireui = {
            cache: {},
            hook: function(hookName, callback) {
                window.addEventListener('wireui:' + hookName, callback);
            },
            dispatchHook: function(hookName) {
                window.dispatchEvent(new Event('wireui:' + hookName));
            }
        };
    </script>
    <script src="/wireui/assets/scripts" defer></script>
    {{-- PowerGrid's tables put scripts of their own in the page that register
         with window.pgAlpine, which app.js (a deferred module) defines too late. --}}
    <script>{!! file_get_contents(base_path('vendor/power-components/livewire-powergrid/resources/js/pg-alpine.js')) !!}</script>
    {{-- The names resources/js/control-labels.js gives the controls of WireUI, PowerGrid and Aladin that have none --}}
    <script type="application/json" id="dsl-control-labels">{!! json_encode([
        'actions' => __('Actions'),
        'choose' => __('Choose'),
        'clear' => __('Clear'),
        'details' => __('Details'),
        'frame' => __('Coordinate frame'),
        'password' => __('Show or hide the password'),
        'remove' => __('Remove'),
        'select' => __('Select'),
        'selectAll' => __('Select all'),
        'table' => __('Table'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="{{ asset('js/tinymce/tinymce.min.js') }}"></script>
    <style>
        /* Ensure TinyMCE UI is above map and other controls (Leaflet uses high z-index for some controls) */
        .tox,
        .tox-tinymce,
        .tox-tinymce-aux,
        .tox-tinymce-aux .tox,
        .tox .tox-toolbar,
        .tox .tox-toolbar__primary {
            z-index: 99999 !important;
        }

        /* Raise common dropdown/listbox/popover elements (WireUI, headlessui, choices, etc.)
               above TinyMCE's blocker. TinyMCE may use a very large z-index (1e15) for some
               auxiliary elements, so we choose a slightly larger value to ensure popovers
               are visible above it. Use !important to override vendor styles. */
        [x-ref="popover"],
        [x-ref="optionsContainer"],
        [role="listbox"],
        .headlessui-listbox__options,
        .listbox__options,
        .select-dropdown,
        [data-listbox],
        .choices__list,
        .dropdown-menu {
            position: relative;
            z-index: 1000000000000001 !important;
        }

        main a[href*="/messages/create"]::after,
        a[href*="/messages/create"]::after {
            content: "DSL";
            display: inline-block;
            margin-left: 0.5rem;
            font-size: 0.65rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            padding: 0.12rem 0.4rem;
            border-radius: 9999px;
            background: #2563eb;
            /* blue-600 */
            color: #ffffff;
            vertical-align: middle;
        }

        /* Make sure small UI links (icons/buttons) don't get overly padded by the pill */
        a.inline-flex[href*="/messages/create"]::after,
        a.inline-flex[href^="mailto:"]::after {
            margin-left: 0.35rem;
            font-size: 0.6rem;
            padding: 0.08rem 0.32rem;
        }
    </style>

    <!-- Styles -->
    @livewireStyles
    {{-- layout-level deep-sky CSS removed; deep-sky page layout is handled in the object view to match moon-page markup --}}
    <script>
        // Global flag to enable DSL debug traces when `?dsl_debug=1` is present.
        window.__dsl_debug_enabled = !!(location && location.search && String(location.search).indexOf('dsl_debug=1') !== -
            1);
    </script>
    <!-- RSS feed autodiscovery -->
    <link rel="alternate" type="application/rss+xml" title="{{ config('app.name', 'DeepskyLog') }} – Latest Observations" href="{{ route('feed.observations') }}" />
    <link rel="alternate" type="application/rss+xml" title="{{ config('app.name', 'DeepskyLog') }} – Latest Sketches" href="{{ route('feed.drawings') }}" />
    <link rel="alternate" type="application/rss+xml" title="{{ config('app.name', 'DeepskyLog') }} – New Public Observing Lists" href="{{ route('feed.observing-lists') }}" />

    @stack('head')
    </head>

    <body class="font-sans antialiased dark @yield('body_class') min-h-screen flex flex-col">
    @php $bodyClass = trim($__env->yieldContent('body_class') ?? ''); @endphp
    <div class="flex-1 bg-gray-800 text-gray-300">
        @livewire('navigation-menu')

        <x-notifications />

        <!-- Page Content -->
        <main>
            <!-- Use full width on xl so large viewports can utilize more horizontal space -->
            <div class="mx-auto max-w-full px-4 sm:px-6 lg:px-8">
                {{-- If a page requests the deep-sky full container, wrap the
                     entire side-by-side layout (ephemeris aside + main)
                     inside the wider `max-w-screen-xl` container so both
                     asides remain visible and aligned. Only deep-sky pages
                     set this section. --}}
                @if(!empty($dsl_deepsky_full_container) || \View::hasSection('dsl_deepsky_full_container'))
                    <div class="mx-auto max-w-screen-xl xl:max-w-full bg-gray-900 px-6 py-6 sm:px-6 lg:px-8">
                        <div class="flex flex-col lg:flex-row gap-4 w-full items-start">
                            @include('partials.aside')
                            <div class="w-full min-w-0 flex-1" data-dsl-main-content>
                @else
                    <div class="flex flex-col lg:flex-row gap-4 w-full items-start">
                        {{-- The page of a missing page does without it: crawlers ask for many of those --}}
                        @unless (\View::hasSection('without_aside'))
                            @include('partials.aside')
                        @endunless
                        <div class="w-full min-w-0 flex-1" data-dsl-main-content>
                @endif
                        {{-- Optional page header slot (used by pages like messages.create) --}}
                        @isset($header)
                            <div class="px-4 sm:px-6 lg:px-8 py-4">
                                @if (preg_match('/<h[1-6]\b/i', (string) $header))
                                    {{-- The slot has a heading of its own, which a browser does not allow inside another one --}}
                                    {!! preg_replace('/<h[1-6]\b([^>]*)>(.*?)<\/h[1-6]>/is', '<h1$1>$2</h1>', (string) $header, 1) !!}
                                @else
                                    <h1 class="text-xl font-semibold text-gray-100">{{ $header }}</h1>
                                @endif
                            </div>
                        @endisset

                        {{-- Global flash messages --}}
                        @if (session('success'))
                            <div class="px-4 sm:px-6 lg:px-8 pt-4">
                                <div class="p-4 bg-green-800 border border-green-600 rounded-md text-green-100 text-sm">
                                    {{ session('success') }}
                                </div>
                            </div>
                        @endif
                        @if (session('error'))
                            <div class="px-4 sm:px-6 lg:px-8 pt-4">
                                <div class="p-4 bg-red-800 border border-red-600 rounded-md text-red-100 text-sm">
                                    {{ session('error') }}
                                </div>
                            </div>
                        @endif
                        {{-- Jetstream/Socialstream banner (e.g. linking a connected account) --}}
                        @if (session('flash.banner'))
                            <div class="px-4 sm:px-6 lg:px-8 pt-4">
                                <div @class([
                                    'p-4 border rounded-md text-sm',
                                    'bg-green-800 border-green-600 text-green-100' => session('flash.bannerStyle', 'success') === 'success',
                                    'bg-red-800 border-red-600 text-red-100' => session('flash.bannerStyle') !== 'success',
                                ])>
                                    {{ session('flash.banner') }}
                                </div>
                            </div>
                        @endif

                        @if (isset($slot))
                            {{ $slot }}
                        @else
                            @yield('content')
                        @endif
                    </div>
                </div>
                @if(!empty($dsl_deepsky_full_container) || \View::hasSection('dsl_deepsky_full_container'))
                    </div>
                @endif
            </div>
        </main>
    </div>

    <footer class="bg-gray-800 shadow-sm">
        <div class="mx-auto flex max-w-(--breakpoint-xl) p-4">
            <div class="w-full md:flex md:items-center md:justify-between">
                <span class="text-sm text-gray-500 dark:text-gray-400 sm:text-center">
                    © 2004 - {{ now()->year }} - DeepskyLog - NGC / IC
                    database by
                    <a href="http://www.klima-luft.de/steinicke/index_e.htm" class="hover:underline">
                        Steinicke
                    </a>
                    , stars Tycho2+ & USNO-UCAC3 -
                    <a href="{{ route('privacy') }}" class="me-4 hover:underline md:me-6">
                        {{ __('Privacy Policy') }}
                    </a>
                </span>
            </div>
            <div class="flex flex-row-reverse">
                <a href="https://www.facebook.com/deepskylog" class="px-2 pt-0.5" title="Facebook" aria-label="Facebook">
                    <x-socialstream-icons.facebook class="h-5 w-5" />
                </a>

                <a href="https://www.instagram.com/deepskylog.be" class="px-2" title="Instagram" aria-label="Instagram">
                    <x-socialstream-icons.instagram class="h-5 w-5" />
                </a>

                <a href="https://x.com/DeepskyLog" class="px-2 pt-0.5" title="X" aria-label="X">
                    <x-socialstream-icons.x class="h-5 w-5" />
                </a>

                <a href="https://www.youtube.com/channel/UC66H7w2Fl9q3krRy_tHRK5g" class="px-2" title="YouTube" aria-label="YouTube">
                    <x-socialstream-icons.youtube class="h-5 w-5" />
                </a>
            </div>
        </div>
    </footer>
    <script>
        // Legacy comet chart debug logs removed — Livewire handles comet UI now.
    </script>

    @stack('scripts')
    @stack('modals')

    @livewireScripts
    <script>
        // Ensure search results page does not force a full-viewport min-height.
        document.addEventListener('DOMContentLoaded', function() {
            try {
                if (!document.body.classList.contains('search-results')) return;
                var outer = document.body.firstElementChild;
                if (outer) {
                    try { outer.classList.remove('min-h-[calc(100vh-56px)]'); } catch (e) {}
                    try { outer.style.minHeight = 'auto'; } catch (e) {}
                }
                // Also clear any ephemeris-aside minHeight that might force layout stretching
                var ep = document.querySelector('[data-dsl-ephemeris-aside]');
                if (ep) ep.style.minHeight = '';
            } catch (e) {
                // noop
            }
        }, { passive: true });
    </script>
    <script>
        // Ensure the ephemeris aside matches the main content height by copying min-height.
        (function() {
            function syncEphemHeight() {
                try {
                    // Do not force ephemeris aside sizing on the search results page
                    if (document.body && document.body.classList && document.body.classList.contains('search-results')) {
                        var epClear = document.querySelector('[data-dsl-ephemeris-aside]');
                        if (epClear) epClear.style.minHeight = '';
                        return;
                    }

                    var main = document.querySelector('[data-dsl-main-content]') || document.querySelector('main');
                    var ep = document.querySelector('[data-dsl-ephemeris-aside]');
                    if (!main || !ep) return;
                    // Only force a min-height when the layout is side-by-side (desktop)
                    // Tailwind 'lg' breakpoint is 1024px — avoid setting a large min-height on small screens
                    var isLarge = (window.innerWidth || document.documentElement.clientWidth) >= 1024;
                    if (!isLarge) {
                        // clear any previously set minHeight so the aside flows naturally on stacked layout
                        ep.style.minHeight = '';
                        return;
                    }
                    // Reset aside minHeight before measuring to get the main content's natural
                    // height rather than the previously-stretched/forced height. Without this,
                    // repeated calls compound the minHeight and create excessive empty space.
                    ep.style.minHeight = '';
                    // Prefer the article/container inside the main content if present
                    var source = main.querySelector('article') || main;
                    var h = Math.max(0, source.scrollHeight || source.offsetHeight || main.offsetHeight);
                    // Only set a minHeight when the aside is shorter than the main content
                    var epNaturalH = ep.getBoundingClientRect().height || ep.offsetHeight || 0;
                    if (h > epNaturalH) {
                        ep.style.minHeight = h + 'px';
                    }
                } catch (e) {
                    if (window.__dsl_debug_enabled) console.debug('[dsl-debug] syncEphemHeight failed', e);
                }
            }

            // Attempt a few syncs to catch delayed Livewire rendering, but keep retries modest
            function scheduleSync(retries) {
                retries = typeof retries === 'number' ? retries : 3;
                var i = 0;

                function run() {
                    syncEphemHeight();
                    i++;
                    if (i < retries) setTimeout(run, 180);
                }
                run();
            }

            window.addEventListener('load', function() {
                scheduleSync(4);
            }, {
                passive: true
            });
            window.addEventListener('resize', function() {
                scheduleSync(2);
            }, {
                passive: true
            });

            // Observe mutations that might change main height — limit observation to the main content
            try {
                var mo = new MutationObserver(function() {
                    scheduleSync(2);
                });
                var observedRoot = document.querySelector('[data-dsl-main-content]') || document.body;
                mo.observe(observedRoot, {
                    childList: true,
                    subtree: true,
                    attributes: true
                });
            } catch (e) {}

            // If Livewire is present, hook into its `message.processed` events to re-sync after updates
            try {
                if (window.Livewire && window.Livewire.hook) {
                    window.Livewire.hook('message.processed', function() {
                        scheduleSync(2);
                    });
                } else if (window.livewire && window.livewire.on) {
                    // older Livewire global
                    window.livewire.on('message.processed', function() {
                        scheduleSync(2);
                    });
                }
            } catch (e) {}
        })();
    </script>
    <script>
        // Ensure popovers (WireUI) opened near viewport edges are nudged back into view.
        // This helps the datepicker inside the narrow left ephemeris aside which would
        // otherwise be shown partly off-screen to the left.
        (function() {
            function adjustPopovers() {
                try {
                    var pads = 8; // px padding from viewport edges
                    var popovers = document.querySelectorAll('[x-ref="popover"]');
                    popovers.forEach(function(pop) {
                        // visible check
                        if (!pop || pop.offsetParent === null) return;

                        // find the panel inside the popover (the actual popover panel)
                        var panel = pop.querySelector('div[tabindex="-1"]');
                        if (!panel) return;

                        // store original transform so we can rebase adjustments
                        if (!panel.dataset.dslOrigTransform) panel.dataset.dslOrigTransform = panel.style
                            .transform || '';

                        // reset any previous adjustment
                        panel.style.transform = panel.dataset.dslOrigTransform;

                        var rect = panel.getBoundingClientRect();
                        var shift = 0;
                        if (rect.left < pads) {
                            shift = pads - rect.left;
                        } else if (rect.right > (window.innerWidth - pads)) {
                            shift = (window.innerWidth - pads) - rect.right;
                        }

                        if (shift !== 0) {
                            // apply translateX to move it into view; round to avoid subpixel blurriness
                            var tx = Math.round(shift);
                            panel.style.transform = (panel.dataset.dslOrigTransform ? panel.dataset
                                .dslOrigTransform + ' ' : '') + 'translateX(' + tx + 'px)';
                            panel.dataset.dslAdjusted = tx;
                        } else {
                            delete panel.dataset.dslAdjusted;
                        }
                    });
                } catch (e) {
                    if (window.__dsl_debug_enabled) console.debug('[dsl-debug] adjustPopovers failed', e);
                }
            }

            // Run after clicks (opening popovers is usually a click) and on resize
            document.addEventListener('click', function() {
                setTimeout(adjustPopovers, 60);
            }, {
                capture: false,
                passive: true
            });
            window.addEventListener('resize', function() {
                setTimeout(adjustPopovers, 60);
            }, {
                passive: true
            });

            // Also adjust when Livewire messages are processed (popover may open after update)
            try {
                if (window.Livewire && window.Livewire.hook) {
                    window.Livewire.hook('message.processed', function() {
                        setTimeout(adjustPopovers, 40);
                    });
                } else if (window.livewire && window.livewire.on) {
                    window.livewire.on('message.processed', function() {
                        setTimeout(adjustPopovers, 40);
                    });
                }
            } catch (e) {}

            // Initial run in case a popover is already visible
            document.addEventListener('DOMContentLoaded', function() {
                setTimeout(adjustPopovers, 120);
            });
            // Expose for manual debugging
            window.DSL_adjustPopovers = adjustPopovers;
        })();
    </script>
    <!-- DSL debug: detect if any script.src is set to the current page path or a route-like value (e.g. '/object/m-31') -->
    <script>
        (function() {
            try {
                if (!window.__dsl_debug_enabled) return;
                var path = (location && location.pathname) ? location.pathname : '';
                var slug = null;
                try {
                    slug = document.getElementById('aladin-lite-container')?.getAttribute('data-slug') || null;
                } catch (e) {}

                function isSuspectSrc(s) {
                    try {
                        if (!s && s !== 0) return false;
                        var raw = String(s || '');
                        if (raw === path || raw === path.replace(/^\//, '')) return true;
                        if (raw.indexOf('/object/') !== -1) return true;
                        if (/m-\d+$/.test(raw)) return true;
                        if (slug && (raw === slug || raw.indexOf(slug) !== -1)) return true;
                    } catch (e) {
                        return false;
                    }
                    return false;
                }

                function report(tag, value, el) {
                    try {
                        console.warn('[dsl-debug]', tag, value, 'location.pathname=', path, 'slug=', slug, '\nStack:',
                            new Error().stack);
                        if (el && el.setAttribute) try {
                            el.setAttribute('data-dsl-flagged', '1');
                        } catch (e) {}
                    } catch (e) {}
                }

                // 1) scan existing script tags for suspicious src attributes (raw attribute helps find relative values like "m-31")
                try {
                    var scripts = document.getElementsByTagName('script');
                    for (var i = 0; i < scripts.length; i++) {
                        try {
                            var s = scripts[i];
                            var raw = s.getAttribute && s.getAttribute('src');
                            if (raw && isSuspectSrc(raw)) report('existing script with suspicious src', raw, s);
                        } catch (e) {}
                    }
                } catch (e) {}

                // 2) override the script.src setter so dynamic assignments are detected
                try {
                    var origDesc = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
                    if (origDesc && origDesc.set) {
                        Object.defineProperty(HTMLScriptElement.prototype, 'src', {
                            set: function(v) {
                                try {
                                    if (isSuspectSrc(v)) report(
                                        'script.src setter assigned suspicious value', v, this);
                                } catch (e) {}
                                return origDesc.set.call(this, v);
                            },
                            get: origDesc.get,
                            configurable: true,
                            enumerable: true
                        });
                    }
                } catch (e) {
                    console.debug('[dsl-debug] failed to wrap script.src', e);
                }

                // 3) intercept setAttribute for scripts (some code uses setAttribute rather than property)
                try {
                    var origSetAttr = Element.prototype.setAttribute;
                    Element.prototype.setAttribute = function(name, value) {
                        try {
                            if (this && this.tagName && this.tagName.toLowerCase() === 'script' && String(name)
                                .toLowerCase() === 'src') {
                                if (isSuspectSrc(value)) report('setAttribute("src") on script', value, this);
                            }
                        } catch (e) {}
                        return origSetAttr.call(this, name, value);
                    };
                } catch (e) {
                    console.debug('[dsl-debug] failed to wrap setAttribute', e);
                }

                // 4) observe DOM mutations for newly added script nodes or attribute changes
                try {
                    var mo = new MutationObserver(function(mutations) {
                        mutations.forEach(function(m) {
                            try {
                                if (m.type === 'childList' && m.addedNodes && m.addedNodes.length) {
                                    m.addedNodes.forEach(function(n) {
                                        try {
                                            if (n && n.tagName && n.tagName.toLowerCase() ===
                                                'script') {
                                                var raw = n.getAttribute && n.getAttribute(
                                                    'src');
                                                if (raw && isSuspectSrc(raw)) report(
                                                    'added script node', raw, n);
                                            } else if (n && n.querySelectorAll) {
                                                var nested = n.querySelectorAll('script');
                                                for (var j = 0; j < nested.length; j++) {
                                                    try {
                                                        var raw2 = nested[j].getAttribute &&
                                                            nested[j].getAttribute('src');
                                                        if (raw2 && isSuspectSrc(raw2)) report(
                                                            'added nested script', raw2,
                                                            nested[j]);
                                                    } catch (e) {}
                                                }
                                            }
                                        } catch (e) {}
                                    });
                                } else if (m.type === 'attributes' && m.attributeName === 'src') {
                                    try {
                                        var t = m.target;
                                        var raw = t.getAttribute && t.getAttribute('src');
                                        if (raw && isSuspectSrc(raw)) report('mutation attribute src',
                                            raw, t);
                                    } catch (e) {}
                                }
                            } catch (e) {}
                        });
                    });
                    mo.observe(document.documentElement || document, {
                        childList: true,
                        subtree: true,
                        attributes: true,
                        attributeFilter: ['src']
                    });
                } catch (e) {
                    console.debug('[dsl-debug] failed to install MutationObserver', e);
                }

                // 5) on window.load, inspect performance resource entries for any fetched resources that look like page slugs
                try {
                    window.addEventListener('load', function() {
                        try {
                            if (window.performance && typeof window.performance.getEntriesByType ===
                                'function') {
                                var entries = window.performance.getEntriesByType('resource') || [];
                                for (var k = 0; k < entries.length; k++) {
                                    try {
                                        var url = entries[k].name || '';
                                        try {
                                            var p = (new URL(url, location.href)).pathname || '';
                                            if (/\/m-\d+$/.test(p) || /(^|\/)m-\d+$/.test(p.replace(/^\//,
                                                    ''))) {
                                                report('resource fetch matches suspicious pattern', url, null);
                                            }
                                        } catch (e) {}
                                    } catch (e) {}
                                }
                            }
                        } catch (e) {}
                    });
                } catch (e) {}

            } catch (e) {
                console.debug('[dsl-debug] enhanced reporter failed', e);
            }
        })();
    </script>
    <script>
        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.like-button');
            if (!btn) return;
            e.preventDefault();
            const type = btn.getAttribute('data-observation-type');
            const id = btn.getAttribute('data-observation-id');

            fetch(<?php echo json_encode(route('observation.like')); ?>, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute(
                        'content'),
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    observation_type: type,
                    observation_id: id
                })
            }).then(r => r.json()).then(data => {
                if (data.count !== undefined) {
                    const countEl = btn.querySelector('.like-count');
                    const iconEl = btn.querySelector('.like-icon');
                    if (countEl) countEl.textContent = data.count;
                    if (iconEl) iconEl.innerHTML = data.status === 'liked' ? '❤️' : '👍';
                    const likers = btn.parentElement && btn.parentElement.querySelector('.likers-button');
                    if (likers) likers.hidden = Number(data.count) === 0;
                }
            }).catch(() => {
                // noop
            });
        });
    </script>
    @auth
        <script>
            // "Who liked this?": the names behind a like count (x-likers-button).
            (function() {
                const texts = {
                    title: @json(__('Liked by')),
                    none: @json(__('Nobody has liked this yet.')),
                    more: @json(__('and :count more')),
                    error: @json(__('The names could not be loaded.')),
                    close: @json(__('Close')),
                };
                let pop = null;
                let openFor = null;

                function close() {
                    if (pop) pop.remove();
                    pop = null;
                    openFor = null;
                }

                function place(btn) {
                    const r = btn.getBoundingClientRect();
                    const width = pop.offsetWidth;
                    let left = r.left + window.scrollX;
                    const maxLeft = window.scrollX + document.documentElement.clientWidth - width - 8;
                    left = Math.max(window.scrollX + 8, Math.min(left, maxLeft));
                    pop.style.left = left + 'px';
                    pop.style.top = (r.bottom + window.scrollY + 4) + 'px';
                }

                function render(data) {
                    pop.replaceChildren();
                    const head = document.createElement('div');
                    head.className = 'mb-1 flex items-center justify-between gap-4 text-xs font-semibold uppercase text-gray-400';
                    head.textContent = texts.title;
                    const x = document.createElement('button');
                    x.type = 'button';
                    x.textContent = '×';
                    x.className = 'text-base leading-none text-gray-400 hover:text-white';
                    x.setAttribute('aria-label', texts.close);
                    x.addEventListener('click', close);
                    head.appendChild(x);
                    pop.appendChild(head);
                    if (!data || !data.likers || data.likers.length === 0) {
                        const p = document.createElement('p');
                        p.className = 'text-gray-400';
                        p.textContent = data ? texts.none : texts.error;
                        pop.appendChild(p);
                        return;
                    }
                    const ul = document.createElement('ul');
                    ul.className = 'max-h-64 overflow-y-auto';
                    data.likers.forEach(function(l) {
                        const li = document.createElement('li');
                        const a = document.createElement('a');
                        a.href = l.url;
                        a.textContent = l.name;
                        a.className = 'block py-0.5 text-blue-400 hover:underline';
                        li.appendChild(a);
                        ul.appendChild(li);
                    });
                    pop.appendChild(ul);
                    if (data.more > 0) {
                        const p = document.createElement('p');
                        p.className = 'mt-1 text-gray-400';
                        p.textContent = texts.more.replace(':count', data.more);
                        pop.appendChild(p);
                    }
                }

                document.addEventListener('click', function(e) {
                    const btn = e.target.closest('.likers-button');
                    if (!btn) {
                        if (pop && !pop.contains(e.target)) close();
                        return;
                    }
                    e.preventDefault();
                    e.stopPropagation();
                    if (openFor === btn) {
                        close();
                        return;
                    }
                    close();
                    openFor = btn;
                    pop = document.createElement('div');
                    pop.setAttribute('role', 'dialog');
                    pop.setAttribute('aria-label', texts.title);
                    pop.className = 'absolute z-50 min-w-[12rem] max-w-xs rounded border border-gray-600 bg-gray-800 p-3 text-sm text-gray-200 shadow-lg';
                    pop.textContent = '…';
                    document.body.appendChild(pop);
                    place(btn);
                    const current = pop;
                    fetch(btn.dataset.likersUrl, {
                            headers: {
                                'Accept': 'application/json'
                            }
                        })
                        .then(r => r.ok ? r.json() : null)
                        .catch(() => null)
                        .then(function(data) {
                            if (pop !== current) return;
                            render(data);
                            place(btn);
                        });
                });

                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape' && pop) {
                        const btn = openFor;
                        close();
                        if (btn) btn.focus();
                    }
                });
            })();
        </script>
    @endauth
</body>

</html>

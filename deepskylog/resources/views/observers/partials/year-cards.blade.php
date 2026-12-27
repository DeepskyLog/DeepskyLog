{{--
    "Share your year": the cards and the reel of the year in review, drawn in the
    browser by resources/js/year-cards. Only for the observer.
    $cards: ObserverYearCards::data(); $shareText: the text that goes with them.
--}}
@php
    $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
    $button = "rounded bg-gray-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-600 disabled:opacity-50";
    $primary = "rounded bg-blue-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50";
@endphp

<style>
    #year-cards [hidden] { display: none; }
    #year-cards .year-card { flex: none; width: 9.5rem; border-radius: 0.5rem; overflow: hidden; outline: 2px solid transparent; outline-offset: 2px; scroll-snap-align: start; }
    #year-cards .year-card canvas { display: block; width: 100%; height: auto; }
    #year-cards .year-card[aria-pressed="true"] { outline-color: #60a5fa; }
    #year-cards .year-card:focus-visible { outline-color: #ffffff; }
</style>

<section id="year-cards" class="mb-6 rounded-lg bg-gray-800 p-4">
    <script type="application/json" data-cards>{!! json_encode($cards, $json) !!}</script>
    <script type="application/json" data-texts>{!! json_encode([
        "title" => $title,
        "text" => $shareText,
        "copied" => __("The card has been copied: paste it (Ctrl+V) into your post."),
        "downloaded" => __("The card has been downloaded: add it to your post."),
        "shareFailed" => __("Sharing did not work. Download the file and add it to your post."),
        "making" => __("Making the reel… Keep this page open."),
        "ready" => __("Your reel is ready. It has no sound: add music in the app you share it with."),
        "noVideo" => __("This browser can't make the video. Try a recent Chrome, Edge or Safari."),
        "reelFailed" => __("The reel could not be made. Try again, or in another browser."),
    ], $json) !!}</script>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-lg font-semibold text-white">{{ __("Share your year") }}</h2>
            <p class="text-sm text-gray-400">
                {{ __("Choose a card to share, or make a reel of all of them. Only you see this. The cards leave out your locations, unless one is written on a drawing.") }}
            </p>
        </div>
        <fieldset class="flex gap-4 text-sm text-gray-300">
            <legend class="sr-only">{{ __("Format of the cards") }}</legend>
            <label class="flex items-center gap-2">
                <input type="radio" name="year-cards-format" value="story" data-format checked />
                {{ __("Story (9:16)") }}
            </label>
            <label class="flex items-center gap-2">
                <input type="radio" name="year-cards-format" value="post" data-format />
                {{ __("Post (4:5)") }}
            </label>
        </fieldset>
    </div>

    <div data-strip class="flex snap-x gap-3 overflow-x-auto p-1 pb-3"></div>

    <p data-selected class="mt-2 text-sm font-semibold text-white"></p>
    <div class="mt-2 flex flex-wrap gap-2">
        <button type="button" data-share data-native data-needs-cards disabled hidden class="{{ $primary }}">{{ __("Share this card") }}</button>
        <button type="button" data-facebook data-needs-cards disabled class="{{ $button }}">
            <span class="fab fa-facebook" style="color: inherit" aria-hidden="true"></span> {{ __("Post on Facebook") }}
        </button>
        <button type="button" data-x data-needs-cards disabled class="{{ $button }}">
            <span class="fab fa-x-twitter" style="color: inherit" aria-hidden="true"></span> {{ __("Post on X") }}
        </button>
        <button type="button" data-download data-needs-cards disabled class="{{ $button }}">{{ __("Download this card") }}</button>
    </div>

    <div class="mt-3 flex flex-wrap gap-2 border-t border-gray-700 pt-3">
        <button type="button" data-make-reel data-needs-cards disabled class="{{ $primary }}">{{ __("Make a reel") }}</button>
        <button type="button" data-share-all data-native data-needs-cards disabled hidden class="{{ $button }}">{{ __("Share all cards") }}</button>
        <button type="button" data-download-all data-needs-cards disabled class="{{ $button }}">{{ __("Download all cards") }}</button>
    </div>

    <progress data-progress max="1" value="0" hidden class="mt-3 w-full" aria-label="{{ __("Making the reel… Keep this page open.") }}"></progress>
    <p class="mt-3 text-sm text-gray-300">
        <span data-status role="status"></span>
        <a data-open hidden target="_blank" rel="noopener noreferrer" class="text-blue-400 underline">{{ __("Open the site to post it") }}</a>
    </p>

    <div data-reel hidden class="mt-3">
        <video data-video controls playsinline loop muted class="max-h-[32rem] rounded-lg"></video>
        <div class="mt-2 flex flex-wrap gap-2">
            <button type="button" data-share-reel data-native hidden class="{{ $primary }}">{{ __("Share the reel") }}</button>
            <button type="button" data-download-reel class="{{ $button }}">{{ __("Download the reel") }}</button>
        </div>
    </div>
</section>

<div class="border-t border-gray-400 px-4 pb-3 pt-4 sm:hidden">
    <div class="flex gap-3">
        <a href="{{ route('login') }}" class="rounded bg-gray-700 px-4 py-2 text-sm font-medium text-gray-100 hover:bg-gray-600">{{ __('Log in') }}</a>
        @if (Route::has('register'))
            <a href="{{ route('register') }}" class="rounded bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">{!! __('Register') !!}</a>
        @endif
    </div>

    <div class="mt-4 text-base font-medium text-gray-200">{{ __('Language') }}</div>
    <div class="mt-2 flex flex-wrap gap-2">
        @foreach (config('app.available_locales') as $key)
            <a href="/language/{{ $key }}" lang="{{ $key }}" @if (app()->getLocale() === $key) aria-current="true" @endif
                @class([
                    'rounded px-3 py-1.5 text-sm',
                    'bg-gray-600 text-white' => app()->getLocale() === $key,
                    'bg-gray-800 text-gray-300 hover:bg-gray-700' => app()->getLocale() !== $key,
                ])>{{ Languages::lookup([$key], $key)[$key] }}</a>
        @endforeach
    </div>
</div>

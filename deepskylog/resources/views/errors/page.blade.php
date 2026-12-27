{{-- An error page in the app layout; it needs a session (see simple.blade.php).
     $code, $title, $text; $search shows the search box, $login the log in link for guests, $reload a
     button that opens the page again. --}}
@extends('layouts.app')

@section('without_aside', '1')

@section('content')
    <div class="mx-auto my-6 max-w-screen-md rounded-lg bg-gray-900 px-6 py-10 text-center lg:px-8">
        <div class="mx-auto h-44 w-44">@include('errors.field')</div>

        <h1 class="mt-6 text-2xl font-semibold text-white">{{ $title }}</h1>
        <p class="mx-auto mt-3 max-w-lg text-gray-300">{{ $text }}</p>

        @if ($search ?? false)
            <form action="{{ url('/search') }}" method="GET" role="search" class="mx-auto mt-6 flex max-w-md flex-col gap-2 sm:flex-row">
                <label for="error-search" class="sr-only">{{ __('Search objects') }}</label>
                <input id="error-search" name="q" type="search" required placeholder="{{ __('Enter object name') }}"
                    class="min-w-0 flex-1 rounded border border-gray-600 bg-gray-800 px-3 py-2 text-gray-100 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                <button type="submit" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">{{ __('Search objects') }}</button>
            </form>
        @endif

        @if (($login ?? false) && auth()->guest())
            <a href="{{ route('login') }}" class="mt-6 inline-block rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">{{ __('Log in') }}</a>
        @endif

        @if ($reload ?? false)
            {{-- The page with the form, which gets a new token; never an address elsewhere --}}
            <a href="{{ str_starts_with(url()->previous(), url('/').'/') ? url()->previous() : url('/') }}" class="mt-6 inline-block rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">{{ __('Back to the form') }}</a>
        @endif

        <ul class="mt-8 flex flex-wrap justify-center gap-x-6 gap-y-2 text-sm">
            <li><a href="{{ url('/') }}" class="text-blue-400 hover:underline">{{ __('To the home page') }}</a></li>
            <li><a href="{{ url('/observations') }}" class="text-blue-400 hover:underline">{{ __('Observations') }}</a></li>
            <li><a href="{{ url('/popular-objects') }}" class="text-blue-400 hover:underline">{{ __('Popular objects') }}</a></li>
            <li><a href="{{ url('/observing-lists/discover') }}" class="text-blue-400 hover:underline">{{ __('Observing lists') }}</a></li>
        </ul>
    </div>
@endsection

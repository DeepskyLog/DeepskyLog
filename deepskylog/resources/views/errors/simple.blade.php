{{-- An error page that needs nothing: no session, database, Livewire or build assets. For the errors
     of the server itself, for too many requests, and for requests without a session. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1" />
        <meta name="theme-color" content="#111827" />
        <title>{{ $title }} · {{ config('app.name', 'DeepskyLog') }}</title>
        <style>
            body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #1f2937; color: #d1d5db; font: 1rem/1.5 system-ui, sans-serif; }
            main { box-sizing: border-box; max-width: 36rem; margin: 1rem; padding: 2.5rem 1.5rem; border-radius: 0.5rem; background: #111827; text-align: center; }
            svg { display: block; width: 11rem; height: 11rem; margin: 0 auto; }
            h1 { margin: 1.5rem 0 0.75rem; color: #fff; font-size: 1.5rem; }
            p { margin: 0 0 1.5rem; }
            a { color: #60a5fa; }
        </style>
    </head>
    <body>
        <main>
            @include('errors.field')
            <h1>{{ $title }}</h1>
            <p>{{ $text }}</p>
            <a href="{{ url('/') }}">{{ __('To the home page') }}</a>
        </main>
    </body>
</html>

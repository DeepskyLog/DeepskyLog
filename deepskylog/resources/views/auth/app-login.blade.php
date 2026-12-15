{{-- Logging in to the DeepskyLog GoTo app in the browser (AppLoginController):
     first the observer confirms with a POST (start()), then the
     dslgoto://login link hands the one-time code to the app (confirm()). --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex" />
    <title>{{ isset($link) ? __('Back to the app') : __('Log in to the DeepskyLog GoTo app') }} · {{ config('app.name', 'DeepskyLog') }}</title>
    <style>
        body { margin: 0; padding: 2rem 1rem; background: #000; color: #d1d5db; font: 16px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; text-align: center; }
        a.button, button.button { display: inline-block; margin-top: 1rem; padding: 1rem 1.5rem; border: 0; border-radius: .75rem; background: #b91c1c; color: #fff; font: inherit; font-size: 1.25rem; font-weight: 700; text-decoration: none; cursor: pointer; }
        a.cancel { display: block; margin-top: 1.5rem; color: #9ca3af; }
        p.hint { color: #9ca3af; font-size: .9rem; max-width: 30rem; margin: 1.5rem auto 0; }
    </style>
</head>
<body>
@isset($link)
    <p>{{ __('You are logged in. Return to the DeepskyLog GoTo app to continue.') }}</p>
    <a class="button" href="{{ $link }}">{{ __('Back to the app') }}</a>
    <script>window.location.href = @json($link);</script>
@else
    <p>{{ __('Log in to the DeepskyLog GoTo app as :name (:username)?', ['name' => $user->name, 'username' => $user->username]) }}</p>
    <form method="POST" action="{{ route('app-login.confirm') }}">
        @csrf
        <input type="hidden" name="challenge" value="{{ $challenge }}" />
        <button type="submit" class="button">{{ __('Log in to the app') }}</button>
    </form>
    <p class="hint">{{ __('Only continue if you opened this page from the DeepskyLog GoTo app yourself.') }}</p>
    <a class="cancel" href="{{ url('/') }}">{{ __('Cancel') }}</a>
@endisset
</body>
</html>

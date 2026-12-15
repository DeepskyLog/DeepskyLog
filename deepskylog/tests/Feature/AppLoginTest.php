<?php

use App\Http\Controllers\AppLoginController;
use App\Models\User;

// Logging in to the DeepskyLog GoTo app with Google or GitHub
// (AppLoginController): the browser hands a one-time code to the app, which
// redeems it with the secret whose SHA-256 it sent at the start.

function appLoginLink(string $html): string
{
    preg_match('/href="(dslgoto:\/\/login\?code=[A-Za-z0-9]+)"/', $html, $match);

    return $match[1] ?? '';
}

const APP_LOGIN_UA = 'Mozilla/5.0 (Linux; Android 14; wv) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 DeepskyLogGoTo/1.4';

/** The page after the observer confirmed the login (the POST of the button). */
function appLoginConfirm($test, User $user, string $challenge): string
{
    return $test->actingAs($user)->post(route('app-login.confirm'), ['challenge' => $challenge])->assertOk()->getContent();
}

function appLoginCode(string $link): string
{
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    return $query['code'];
}

it('sends a guest to the provider and returns to the app login afterwards', function () {
    $challenge = AppLoginController::challengeOf('secret-of-the-app');

    $this->get(route('app-login.start', ['provider' => 'google', 'challenge' => $challenge]))
        ->assertRedirect(route('oauth.redirect', 'google'))
        ->assertSessionHas('url.intended', route('app-login.start', ['challenge' => $challenge, 'provider' => 'google']));
});

it('refuses an unknown provider or a malformed challenge', function () {
    $this->get(route('app-login.start', ['provider' => 'facebook', 'challenge' => AppLoginController::challengeOf('x')]))->assertSessionHasErrors('provider');
    $this->get(route('app-login.start', ['provider' => 'google', 'challenge' => 'short']))->assertSessionHasErrors('challenge');
});

it('logs the observer in to the app with the code and the secret', function () {
    $user = User::factory()->create();
    $verifier = 'secret-of-the-app-'.str_repeat('x', 30);

    $html = appLoginConfirm($this, $user, AppLoginController::challengeOf($verifier));
    expect($html)->toContain('Back to the app');
    $code = appLoginCode(appLoginLink($html));

    auth()->logout();
    $this->flushSession();

    $this->withHeader('User-Agent', APP_LOGIN_UA)->get(route('app-login.redeem', ['code' => $code, 'verifier' => $verifier]))
        ->assertRedirect(route('observing-lists.eyepiece'));
    $this->assertAuthenticatedAs($user);
});

it('refuses a code with the wrong secret, and a code used before', function () {
    $user = User::factory()->create();
    $verifier = 'secret-of-the-app';
    $start = fn () => appLoginCode(appLoginLink(appLoginConfirm($this, $user, AppLoginController::challengeOf($verifier))));

    $code = $start();
    auth()->logout();
    $this->withHeader('User-Agent', APP_LOGIN_UA);
    $this->get(route('app-login.redeem', ['code' => $code, 'verifier' => 'stolen']))
        ->assertRedirect(route('login'))->assertSessionHasErrors('app');
    $this->assertGuest();
    // The wrong secret used the code up
    $this->get(route('app-login.redeem', ['code' => $code, 'verifier' => $verifier]))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('asks a logged-in observer before it hands out a code', function () {
    $user = User::factory()->create(['name' => 'Jan Peeters', 'username' => 'janp']);
    $challenge = AppLoginController::challengeOf('secret-of-the-app');

    $html = $this->actingAs($user)
        ->get(route('app-login.start', ['provider' => 'google', 'challenge' => $challenge]))
        ->assertOk()
        ->assertSee('Log in to the DeepskyLog GoTo app as Jan Peeters (janp)?')
        ->assertSee('method="POST"', false)
        ->getContent();

    expect($html)->not->toContain('dslgoto://');
});

it('hands out a code only with a POST of a logged-in observer', function () {
    $challenge = AppLoginController::challengeOf('secret-of-the-app');

    $this->post(route('app-login.confirm'), ['challenge' => $challenge])->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())
        ->post(route('app-login.confirm'), ['challenge' => 'short'])->assertSessionHasErrors('challenge');
});

it('redeems a code only in the app, not in another browser', function () {
    $user = User::factory()->create();
    $verifier = 'secret-of-the-app';
    $code = appLoginCode(appLoginLink(appLoginConfirm($this, $user, AppLoginController::challengeOf($verifier))));
    auth()->logout();
    $this->flushSession();

    // A page elsewhere sends a browser to the link: no login, and the code is kept.
    $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0')
        ->get(route('app-login.redeem', ['code' => $code, 'verifier' => $verifier]))
        ->assertRedirect(route('login'));
    $this->assertGuest();

    $this->withHeader('User-Agent', APP_LOGIN_UA)
        ->get(route('app-login.redeem', ['code' => $code, 'verifier' => $verifier]))
        ->assertRedirect(route('observing-lists.eyepiece'));
    $this->assertAuthenticatedAs($user);
});

it('gives the challenge of RFC 7636', function () {
    // RFC 7636, appendix B
    expect(AppLoginController::challengeOf('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'))->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});

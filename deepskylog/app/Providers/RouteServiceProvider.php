<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Every web request, including the Livewire round trips on
        // /livewire/update. Page loads and Livewire requests are counted
        // separately, because one page can fire several Livewire requests
        // (lazy components, polling). Guests, among them the crawlers, get
        // the lower limits and are counted per IP address.
        RateLimiter::for('web', function (Request $request) {
            $livewire = $request->hasHeader('X-Livewire');
            $user     = $request->user();

            if ($user) {
                return Limit::perMinute($livewire ? 600 : 300)
                    ->by(($livewire ? 'livewire:' : 'page:') . 'user:' . $user->id);
            }

            return Limit::perMinute($livewire ? 120 : 60)
                ->by(($livewire ? 'livewire:' : 'page:') . 'ip:' . $request->ip());
        });

        // Downloads that build a PDF or a file from a query in the request,
        // on top of the 'web' limiter.
        RateLimiter::for('exports', function (Request $request) {
            $user = $request->user();
            $key  = $user ? 'user:' . $user->id : 'ip:' . $request->ip();

            return $user
                ? [Limit::perMinute(10)->by('minute:' . $key), Limit::perHour(100)->by('hour:' . $key)]
                : [Limit::perMinute(3)->by('minute:' . $key), Limit::perHour(20)->by('hour:' . $key)];
        });

        // Messages are also mailed to the recipient.
        RateLimiter::for('messages', function (Request $request) {
            $key = 'user:' . ($request->user()?->id ?: $request->ip());

            return [Limit::perMinute(5)->by('minute:' . $key), Limit::perDay(50)->by('day:' . $key)];
        });

        // Comments on observations and observing lists.
        RateLimiter::for('comments', function (Request $request) {
            $key = 'user:' . ($request->user()?->id ?: $request->ip());

            return [Limit::perMinute(10)->by('minute:' . $key), Limit::perHour(100)->by('hour:' . $key)];
        });

        // The MCP server (/mcp, routes/ai.php): an AI assistant can call tools
        // in a loop, and some (Tonight's best, the object page's contrast
        // reserve) calculate in the request.
        RateLimiter::for('mcp', function (Request $request) {
            $key = 'mcp:user:' . ($request->user()?->id ?: $request->ip());

            // the assistant reads this text, so it says what to do instead
            $refuse = fn (Request $request, array $headers) => response()->json([
                'message' => 'Too many calls to DeepskyLog. Wait ' . ($headers['Retry-After'] ?? 60) . ' seconds before the next one. For many objects use one call: create-observing-list and edit-observing-list-objects take all names at once, search-objects takes a list as names, create-observations logs up to 50 observations, find-objects searches by criteria.',
            ], 429, $headers);

            return [Limit::perMinute(60)->by('minute:' . $key)->response($refuse), Limit::perHour(600)->by('hour:' . $key)->response($refuse)];
        });

        // New accounts, per address (Fortify's POST /register).
        RateLimiter::for('registration', function (Request $request) {
            return [Limit::perMinute(3)->by('minute:' . $request->ip()), Limit::perDay(10)->by('day:' . $request->ip())];
        });
    }
}

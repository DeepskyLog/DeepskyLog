<?php

use App\Models\ObservationSession;
use App\Models\SketchOfTheMonth;
use App\Models\SketchOfTheWeek;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    // Use the SessionController homepage action so the welcome view receives the expected `$sessions` variable.
    Route::get('/dashboard', [App\Http\Controllers\SessionController::class, 'homepage'])->name('dashboard');
});

// Override Jetstream's current-team.update route to redirect back after switching teams
Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::put('/current-team', function (\Illuminate\Http\Request $request) {
        $team = Laravel\Jetstream\Jetstream::newTeamModel()->findOrFail($request->team_id);

        if (!$request->user()->switchTeam($team)) {
            abort(403);
        }

        // Redirect back to the referring page so the header renders the updated team immediately.
        // The flash lets App\Exceptions\Handler send the user to the home page instead
        // when the new team may no longer see that page.
        return redirect()->back(303)->with('team_switched', true);
    })->name('current-team.update');

    // Switches the current team from the navigation/dropdowns and redirects back.
    // A POST (with CSRF token) so another site cannot switch the team with a
    // link or an <img>; switchTeam() refuses teams the user is not a member of.
    Route::post('/switch-team/{team}', function (\Illuminate\Http\Request $request, $team) {
        $teamModel = Laravel\Jetstream\Jetstream::newTeamModel()->findOrFail($team);

        if (!$request->user()->switchTeam($teamModel)) {
            abort(403);
        }

        return redirect()->back()->with('team_switched', true);
    })->name('current-team.switch');
});

// Switch language
Route::get('language/{locale}', function ($locale) {
    if (!in_array($locale, config('app.available_locales'), true)) {
        abort(404);
    }

    app()->setLocale($locale);
    session()->put('locale', $locale);

    return redirect()->back();
});

// The documentation of the token API /api/v1/me (the OpenAPI description of App\Support\Api\MeApiSpec)
Route::view('/api-documentation', 'api.documentation')->name('api.documentation');

// Teams
Route::get('/teams/{team}', 'App\Http\Controllers\DeepskyLogTeamController@show')->name('teams.show');

// Observers
Route::get('/observers', [App\Http\Controllers\ObserverController::class, 'index'])->name('observers.index');
Route::get('/observers/admin', 'App\Http\Controllers\ObserverController@admin')->name('observers.admin')->can('delete', User::class);
Route::get('/admin/check-objects', [App\Http\Controllers\AdminObjectCheckController::class, 'index'])
    ->middleware('auth')
    ->name('admin.objects.check');
Route::post('/admin/check-objects/orphan-objectnames', [App\Http\Controllers\AdminObjectCheckController::class, 'destroyOrphanObjectNames'])
    ->middleware('auth')
    ->name('admin.objects.check.cleanup');
Route::post('/admin/check-objects/check-constellations', [App\Http\Controllers\AdminObjectCheckController::class, 'checkConstellations'])
    ->middleware('auth')
    ->name('admin.objects.check.constellations');
Route::post('/admin/check-objects/repair-constellations', [App\Http\Controllers\AdminObjectCheckController::class, 'repairConstellations'])
    ->middleware('auth')
    ->name('admin.objects.check.repair');
Route::get('/admin/check-objects/export/constellation-mismatches', [App\Http\Controllers\AdminObjectCheckController::class, 'exportConstellationMismatches'])
    ->middleware('auth')
    ->name('admin.objects.check.export-constellations');
Route::get('/admin/check-objects/export/orphan-objectnames', [App\Http\Controllers\AdminObjectCheckController::class, 'exportOrphanObjectNames'])
    ->middleware('auth')
    ->name('admin.objects.check.export-orphans');
Route::get('/admin/check-objects/export/observation-alias-mappings', [App\Http\Controllers\AdminObjectCheckController::class, 'exportAliasFixableObservationMappings'])
    ->middleware('auth')
    ->name('admin.objects.check.export-observation-alias-mappings');
Route::post('/admin/check-objects/repair-observation-objectnames', [App\Http\Controllers\AdminObjectCheckController::class, 'repairObservationObjectNames'])
    ->middleware('auth')
    ->name('admin.objects.check.repair-observation-objectnames');
Route::view('/admin/complete-catalogs', 'admin.complete-catalogs')
    ->middleware(['auth', 'doNotCacheResponse'])
    ->can('manage_catalogs', User::class)
    ->name('admin.complete-catalogs');
// The news of the home page (#960)
Route::get('/admin/news', [App\Http\Controllers\NewsController::class, 'admin'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news');
Route::get('/admin/news/create', [App\Http\Controllers\NewsController::class, 'create'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.create');
Route::post('/admin/news', [App\Http\Controllers\NewsController::class, 'store'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.store');
Route::get('/admin/news/{newsItem}/edit', [App\Http\Controllers\NewsController::class, 'edit'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.edit');
Route::put('/admin/news/{newsItem}', [App\Http\Controllers\NewsController::class, 'update'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.update');
Route::delete('/admin/news/{newsItem}', [App\Http\Controllers\NewsController::class, 'destroy'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.destroy');
Route::post('/admin/news/{newsItem}/hidden', [App\Http\Controllers\NewsController::class, 'toggleHidden'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.news.hidden');
Route::get('/news', [App\Http\Controllers\NewsController::class, 'index'])->name('news.index')->middleware('doNotCacheResponse');
Route::get('/news/{newsItem}', [App\Http\Controllers\NewsController::class, 'show'])->name('news.show')->middleware('doNotCacheResponse');
// The Moon in a night with the lunar features at the terminator
Route::get('/moon', [App\Http\Controllers\MoonController::class, 'show'])
    ->name('moon.show')->middleware('doNotCacheResponse');
Route::post('/moon/observing-list', [App\Http\Controllers\MoonController::class, 'storeList'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('moon.observing-list');
// The moons of Jupiter and Saturn in a night: transits, shadows, eclipses, the Great Red Spot, Titan's elongations
Route::get('/jupiter-saturn', [App\Http\Controllers\PlanetMoonsController::class, 'show'])
    ->name('planet-moons.show')->middleware('doNotCacheResponse');
// Mars and Venus in a night: the disks, the central meridian of Mars and its features, the phases of Venus
Route::get('/mars-venus', [App\Http\Controllers\MarsVenusController::class, 'show'])
    ->name('mars-venus.show')->middleware('doNotCacheResponse');

// The eclipses and the transits of Mercury and Venus with everybody's observations
Route::get('/eclipses-and-transits', [App\Http\Controllers\EclipsesAndTransitsController::class, 'index'])
    ->name('eclipses-and-transits.index')->middleware('doNotCacheResponse');
Route::get('/eclipses-and-transits/{event}', [App\Http\Controllers\EclipsesAndTransitsController::class, 'show'])
    ->name('eclipses-and-transits.show')->middleware('doNotCacheResponse');

// The halos, rainbows, aurora, ... that can be observed, per kind; the page of one is /object/{slug}
Route::get('/atmospheric-phenomena', [App\Http\Controllers\AtmosphericPhenomenaController::class, 'index'])
    ->name('atmospheric-phenomena.index')->middleware('doNotCacheResponse');

// The objects of the month of Astroforum (astroforum:objects-of-the-month)
Route::get('/admin/objects-of-the-month', [App\Http\Controllers\ObjectOfTheMonthController::class, 'admin'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.objects-of-the-month');
Route::get('/admin/objects-of-the-month/{objectOfTheMonth}/edit', [App\Http\Controllers\ObjectOfTheMonthController::class, 'edit'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.objects-of-the-month.edit');
Route::put('/admin/objects-of-the-month/{objectOfTheMonth}', [App\Http\Controllers\ObjectOfTheMonthController::class, 'update'])
    ->middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->name('admin.objects-of-the-month.update');
Route::get('/objects-of-the-month', [App\Http\Controllers\ObjectOfTheMonthController::class, 'index'])
    ->name('objects-of-the-month.index')->middleware('doNotCacheResponse');
Route::get('/objects-of-the-month/{objectOfTheMonth}', [App\Http\Controllers\ObjectOfTheMonthController::class, 'show'])
    ->name('objects-of-the-month.show')->middleware('doNotCacheResponse');
Route::post('/objects-of-the-month/{objectOfTheMonth}/observing-list', [App\Http\Controllers\ObjectOfTheMonthController::class, 'storeList'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('objects-of-the-month.observing-list');
// The System II longitude of Jupiter's Great Red Spot, kept up to date by administrators and database experts
Route::middleware(['auth', 'doNotCacheResponse'])->can('manage_news', User::class)->group(function () {
    Route::get('/admin/great-red-spot', [App\Http\Controllers\GreatRedSpotController::class, 'index'])->name('admin.great-red-spot');
    Route::post('/admin/great-red-spot', [App\Http\Controllers\GreatRedSpotController::class, 'store'])->name('admin.great-red-spot.store');
    Route::delete('/admin/great-red-spot/{position}', [App\Http\Controllers\GreatRedSpotController::class, 'destroy'])->name('admin.great-red-spot.destroy');
});
// The observing challenges: set by administrators and database experts, joined by observers
Route::middleware(['auth', 'doNotCacheResponse'])->can('manage_challenges', User::class)->group(function () {
    Route::get('/admin/challenges', [App\Http\Controllers\ObservingChallengeController::class, 'admin'])->name('admin.challenges');
    Route::get('/admin/challenges/create', [App\Http\Controllers\ObservingChallengeController::class, 'create'])->name('admin.challenges.create');
    Route::post('/admin/challenges', [App\Http\Controllers\ObservingChallengeController::class, 'store'])->name('admin.challenges.store');
    Route::get('/admin/challenges/{challenge}/edit', [App\Http\Controllers\ObservingChallengeController::class, 'edit'])->name('admin.challenges.edit');
    Route::put('/admin/challenges/{challenge}', [App\Http\Controllers\ObservingChallengeController::class, 'update'])->name('admin.challenges.update');
    Route::delete('/admin/challenges/{challenge}', [App\Http\Controllers\ObservingChallengeController::class, 'destroy'])->name('admin.challenges.destroy');
});
Route::get('/challenges', [App\Http\Controllers\ObservingChallengeController::class, 'index'])
    ->name('challenges.index')->middleware('doNotCacheResponse');
Route::get('/challenges/{challenge}', [App\Http\Controllers\ObservingChallengeController::class, 'show'])
    ->name('challenges.show')->middleware('doNotCacheResponse');
Route::post('/challenges/{challenge}/join', [App\Http\Controllers\ObservingChallengeController::class, 'join'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('challenges.join');
Route::delete('/challenges/{challenge}/join', [App\Http\Controllers\ObservingChallengeController::class, 'leave'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('challenges.leave');
Route::post('/challenges/{challenge}/observing-list', [App\Http\Controllers\ObservingChallengeController::class, 'storeList'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('challenges.observing-list');
Route::view('/admin/object-reviews', 'admin.object-reviews')
    ->middleware(['auth', 'doNotCacheResponse'])
    ->can('review_objects', User::class)
    ->name('admin.object-reviews');
Route::view('/admin/objects/import', 'admin.object-import')
    ->middleware(['auth', 'doNotCacheResponse'])
    ->can('import_objects', User::class)
    ->name('admin.objects.import');
Route::post('/admin/objects/import', [App\Http\Controllers\ObjectImportController::class, 'check'])
    ->middleware(['auth', 'doNotCacheResponse'])
    ->can('import_objects', User::class)
    ->name('admin.objects.import.check');
Route::get('/admin/objects/import/{token}/report', [App\Http\Controllers\ObjectImportController::class, 'report'])
    ->middleware(['auth', 'doNotCacheResponse'])
    ->can('import_objects', User::class)
    ->name('admin.objects.import.report');
Route::get('/observers/{observer}/catalog', [App\Http\Controllers\ObserverController::class, 'catalog'])->name('observer.catalog');
Route::post('/observers/{observer}/catalog/observing-list', [App\Http\Controllers\ObserverController::class, 'createCatalogList'])
    ->name('observer.catalog.list')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::get('/observers/{observer}', 'App\Http\Controllers\ObserverController@show')->name('observer.show');
// The blog of an observer (#964): sessions, observations and public lists in one timeline
Route::get('/observers/{observer}/blog', [App\Http\Controllers\ObserverBlogController::class, 'show'])->name('observer.blog');
// The year in review of an observer: what they observed in a finished year
Route::get('/observers/{observer}/year/{year}', [App\Http\Controllers\ObserverYearController::class, 'show'])
    ->whereNumber('year')->name('observer.year');
// The picture social media show for a link to it
Route::get('/observers/{observer}/year/{year}/share-image.jpg', [App\Http\Controllers\ObserverYearController::class, 'shareImage'])
    ->whereNumber('year')->name('observer.year.share-image')->middleware('doNotCacheResponse');
Route::post('/observers/{observer}/follow', [App\Http\Controllers\FollowController::class, 'follow'])
    ->name('observer.follow')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::post('/observers/{observer}/unfollow', [App\Http\Controllers\FollowController::class, 'unfollow'])
    ->name('observer.unfollow')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::post('/object-follows', [App\Http\Controllers\ObjectFollowController::class, 'follow'])
    ->name('object.follow')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::post('/object-follows/unfollow', [App\Http\Controllers\ObjectFollowController::class, 'unfollow'])
    ->name('object.unfollow')->middleware(['auth', 'verified', 'doNotCacheResponse']);

// Push notifications of the alerts in this browser (profile page, public/sw.js)
Route::middleware('doNotCacheResponse')->group(function () {
    Route::middleware(['auth', 'verified', 'throttle:30,1'])->group(function () {
        Route::post('/push-subscriptions', [App\Http\Controllers\PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
        Route::delete('/push-subscriptions', [App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');
        Route::post('/push-subscriptions/test', [App\Http\Controllers\PushSubscriptionController::class, 'test'])->name('push-subscriptions.test');
    });
    // From the service worker, without login or CSRF token (VerifyCsrfToken::$except)
    Route::post('/push-subscriptions/renew', [App\Http\Controllers\PushSubscriptionController::class, 'renew'])
        ->name('push-subscriptions.renew')->middleware('throttle:30,1');
});

// Starparties (#315): organised by observers, public or for the invited observers only
Route::middleware('doNotCacheResponse')->group(function () {
    Route::get('/star-parties', [App\Http\Controllers\StarPartyController::class, 'index'])->name('star-parties.index');
    Route::get('/star-parties/invitation/{token}', [App\Http\Controllers\StarPartyController::class, 'invitation'])
        ->name('star-parties.invitation')->middleware('throttle:30,1');
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/star-parties/create', [App\Http\Controllers\StarPartyController::class, 'create'])->name('star-parties.create');
        Route::post('/star-parties', [App\Http\Controllers\StarPartyController::class, 'store'])->name('star-parties.store');
        Route::get('/star-parties/{starParty}/edit', [App\Http\Controllers\StarPartyController::class, 'edit'])->name('star-parties.edit');
        Route::put('/star-parties/{starParty}', [App\Http\Controllers\StarPartyController::class, 'update'])->name('star-parties.update');
        Route::delete('/star-parties/{starParty}', [App\Http\Controllers\StarPartyController::class, 'destroy'])->name('star-parties.destroy');
        Route::post('/star-parties/{starParty}/cancel', [App\Http\Controllers\StarPartyController::class, 'cancel'])->name('star-parties.cancel');
        Route::post('/star-parties/{starParty}/answer', [App\Http\Controllers\StarPartyController::class, 'answer'])->name('star-parties.answer');
        Route::post('/star-parties/{starParty}/invite', [App\Http\Controllers\StarPartyController::class, 'invite'])
            ->name('star-parties.invite')->middleware('throttle:messages');
        Route::delete('/star-parties/{starParty}/participants/{participant}', [App\Http\Controllers\StarPartyController::class, 'removeParticipant'])
            ->name('star-parties.participants.destroy');
        Route::delete('/star-parties/{starParty}/invitations/{invitation}', [App\Http\Controllers\StarPartyController::class, 'revokeInvitation'])
            ->name('star-parties.invitations.destroy');
        Route::post('/star-parties/{starParty}/observing-list', [App\Http\Controllers\StarPartyController::class, 'storeList'])
            ->name('star-parties.observing-list');
    });
    Route::get('/star-parties/{starParty}/calendar.ics', [App\Http\Controllers\StarPartyController::class, 'calendar'])->name('star-parties.calendar');
    Route::get('/star-parties/{starParty}', [App\Http\Controllers\StarPartyController::class, 'show'])->name('star-parties.show');
});

// Clubs and groups of observers: an observer can be a member of several
Route::middleware('doNotCacheResponse')->group(function () {
    Route::get('/clubs', [App\Http\Controllers\ClubController::class, 'index'])->name('clubs.index');
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/clubs/create', [App\Http\Controllers\ClubController::class, 'create'])->name('clubs.create');
        Route::post('/clubs', [App\Http\Controllers\ClubController::class, 'store'])->name('clubs.store');
        Route::get('/clubs/{club}/edit', [App\Http\Controllers\ClubController::class, 'edit'])->name('clubs.edit');
        Route::put('/clubs/{club}', [App\Http\Controllers\ClubController::class, 'update'])->name('clubs.update');
        Route::delete('/clubs/{club}', [App\Http\Controllers\ClubController::class, 'destroy'])->name('clubs.destroy');
        Route::post('/clubs/{club}/join', [App\Http\Controllers\ClubController::class, 'join'])->name('clubs.join');
        Route::delete('/clubs/{club}/join', [App\Http\Controllers\ClubController::class, 'leave'])->name('clubs.leave');
        Route::post('/clubs/{club}/invite', [App\Http\Controllers\ClubController::class, 'invite'])
            ->name('clubs.invite')->middleware('throttle:messages');
        Route::post('/clubs/{club}/members/{member}/approve', [App\Http\Controllers\ClubController::class, 'approve'])->name('clubs.members.approve');
        Route::put('/clubs/{club}/members/{member}/role', [App\Http\Controllers\ClubController::class, 'role'])->name('clubs.members.role');
        Route::delete('/clubs/{club}/members/{member}', [App\Http\Controllers\ClubController::class, 'removeMember'])->name('clubs.members.destroy');
        Route::post('/clubs/{club}/lists', [App\Http\Controllers\ClubController::class, 'shareList'])->name('clubs.lists.store');
        Route::delete('/clubs/{club}/lists', [App\Http\Controllers\ClubController::class, 'unshareList'])->name('clubs.lists.destroy');
        Route::put('/clubs/{club}/lists/{list}/editing', [App\Http\Controllers\ClubController::class, 'listEditing'])->name('clubs.lists.editing');
        Route::get('/clubs/{club}/lists/{list}', [App\Http\Controllers\ClubController::class, 'listProgress'])->name('clubs.lists.progress');
        // The challenges of a club, set by its administrators
        Route::get('/clubs/{club}/challenges/create', [App\Http\Controllers\ObservingChallengeController::class, 'clubCreate'])->name('clubs.challenges.create');
        Route::post('/clubs/{club}/challenges', [App\Http\Controllers\ObservingChallengeController::class, 'clubStore'])->name('clubs.challenges.store');
        Route::get('/clubs/{club}/challenges/{challenge}/edit', [App\Http\Controllers\ObservingChallengeController::class, 'clubEdit'])->name('clubs.challenges.edit');
        Route::put('/clubs/{club}/challenges/{challenge}', [App\Http\Controllers\ObservingChallengeController::class, 'clubUpdate'])->name('clubs.challenges.update');
        Route::delete('/clubs/{club}/challenges/{challenge}', [App\Http\Controllers\ObservingChallengeController::class, 'clubDestroy'])->name('clubs.challenges.destroy');
    });
    Route::get('/clubs/{club}', [App\Http\Controllers\ClubController::class, 'show'])->name('clubs.show');
});

// RSS feeds
Route::get('/feed/star-parties', [App\Http\Controllers\RssFeedController::class, 'starParties'])->name('feed.star-parties');
Route::get('/feed/observations', [App\Http\Controllers\RssFeedController::class, 'observations'])->name('feed.observations');
Route::get('/feed/drawings', [App\Http\Controllers\RssFeedController::class, 'drawings'])->name('feed.drawings');
Route::get('/feed/observing-lists', [App\Http\Controllers\RssFeedController::class, 'observingLists'])->name('feed.observing-lists');
Route::get('/feed/news', [App\Http\Controllers\RssFeedController::class, 'news'])->name('feed.news');
Route::get('/feed/observer/{observer}', [App\Http\Controllers\RssFeedController::class, 'observer'])->name('feed.observer');
// The personal feed of the observers someone follows, by its secret token
Route::post('/feed/following/regenerate', [App\Http\Controllers\FollowController::class, 'regenerateFeedToken'])
    ->name('feed.following.regenerate')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::get('/feed/following/{token}', [App\Http\Controllers\RssFeedController::class, 'following'])
    ->name('feed.following')->middleware('doNotCacheResponse');

// The personal sky calendar (iCalendar) of an observer, by its secret token
Route::post('/calendar/regenerate', [App\Http\Controllers\SkyCalendarController::class, 'regenerate'])
    ->name('sky-calendar.regenerate')->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::get('/calendar/{token}.ics', [App\Http\Controllers\SkyCalendarController::class, 'show'])
    ->name('sky-calendar.show')->middleware('doNotCacheResponse');

// Drawings
Route::get('/drawings', 'App\Http\Controllers\DrawingController@index')->name('drawings.index');
Route::get('/cometdrawings', 'App\Http\Controllers\CometDrawingController@index')->name('cometdrawings.index');
Route::get('/drawings/{observer}', 'App\Http\Controllers\DrawingController@show')->name('drawings.show');
// Support object-scoped comet drawings and observer+object comet drawings
Route::get('/cometdrawings/{observer}/{object}', 'App\Http\Controllers\CometDrawingController@showObserverObject')->name('cometdrawings.user.object');
// Per-observer comet drawings (keep after the observer+object route to avoid capture)
Route::get('/cometdrawings/{observer}', 'App\Http\Controllers\CometDrawingController@show')->name('cometdrawings.show');
// Add observation selection and create pages
Route::get('/observation/add/select', [App\Http\Controllers\ObservationsController::class, 'select'])->name('observation.add.select')->middleware('auth');
Route::get('/observation/add', [App\Http\Controllers\ObservationsController::class, 'create'])->name('observation.create')->middleware('auth');
Route::post('/observation', [App\Http\Controllers\ObservationsController::class, 'store'])->name('observation.store')->middleware('auth');
Route::get('/observation/events', [App\Http\Controllers\ObservationsController::class, 'suggestEvents'])->name('observation.events')->middleware(['auth', 'doNotCacheResponse']);
// Import observations (CSV / OAL XML)
Route::get('/observation/import', [App\Http\Controllers\ObservationImportController::class, 'showForm'])->name('observation.import')->middleware('auth');
Route::post('/observation/import', [App\Http\Controllers\ObservationImportController::class, 'import'])->name('observation.import.process')->middleware('auth');
Route::get('/observation/import/{token}/objects', [App\Http\Controllers\ObservationImportController::class, 'objects'])->name('observation.import.objects')->middleware('auth')->where('token', '[A-Za-z0-9]{40}');
Route::post('/observation/import/{token}/objects', [App\Http\Controllers\ObservationImportController::class, 'importWithObjects'])->name('observation.import.objects.store')->middleware('auth')->where('token', '[A-Za-z0-9]{40}');
Route::delete('/observation/import/{token}', [App\Http\Controllers\ObservationImportController::class, 'cancel'])->name('observation.import.cancel')->middleware('auth')->where('token', '[A-Za-z0-9]{40}');
// Observations (deepsky + comet)
Route::get('/observations', 'App\Http\Controllers\ObservationsController@index')->name('observations.index');
Route::post('/observations/mark-read', [App\Http\Controllers\ObservationsController::class, 'markRead'])->name('observations.mark-read')->middleware('auth');
Route::get('/observations/search', [App\Http\Controllers\ObservationsController::class, 'search'])->name('observations.search');
Route::get('/observations/search/objects', [App\Http\Controllers\ObservationsController::class, 'searchObjects'])
    ->name('observations.search.objects')
    ->middleware('doNotCacheResponse');
Route::get('/observations/search/drawings', [App\Http\Controllers\ObservationsController::class, 'searchDrawings'])
    ->name('observations.search.drawings')
    ->middleware('doNotCacheResponse');
Route::get('/observations/search/export.pdf', [App\Http\Controllers\ObservationSearchExportController::class, 'pdf'])
    ->name('observations.search.pdf')
    ->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.skylist', [App\Http\Controllers\ObservationSearchExportController::class, 'skylist'])
    ->name('observations.search.skylist')
    ->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.obs', [App\Http\Controllers\ObservationSearchExportController::class, 'obs'])
    ->name('observations.search.obs')
    ->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.apd', [App\Http\Controllers\ObservationSearchExportController::class, 'apd'])
    ->name('observations.search.apd')
    ->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.oal.xml', [App\Http\Controllers\ObservationSearchExportController::class, 'oal'])
    ->name('observations.search.oal')
    ->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.icq', [App\Http\Controllers\ObservationSearchExportController::class, 'icq'])
    ->name('observations.search.icq')
    ->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/observations/search/export.aavso.txt', [App\Http\Controllers\ObservationSearchExportController::class, 'aavso'])
    ->name('observations.search.aavso')
    ->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);
// The observations that look wrong (App\Services\Observations\SuspectObservations):
// the observer's own, everybody's for administrators and database experts.
Route::get('/observations/suspect', [App\Http\Controllers\SuspectObservationController::class, 'index'])
    ->name('observations.suspect')
    ->middleware(['auth', 'doNotCacheResponse']);
Route::get('/admin/suspect-observations', [App\Http\Controllers\SuspectObservationController::class, 'admin'])
    ->name('admin.suspect-observations')
    ->middleware(['auth', 'doNotCacheResponse']);
Route::post('/suspect-observations/{suspect}/dismiss', [App\Http\Controllers\SuspectObservationController::class, 'dismiss'])
    ->name('suspect-observations.dismiss')
    ->middleware('auth');
Route::post('/suspect-observations/{suspect}/restore', [App\Http\Controllers\SuspectObservationController::class, 'restore'])
    ->name('suspect-observations.restore')
    ->middleware('auth');
// Zip files of observations with their drawings, made by a queue worker
// (App\Jobs\GenerateObservationsZip).
Route::get('/observations/zip', [App\Http\Controllers\ObservationZipController::class, 'index'])
    ->name('observations.zip')
    ->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::get('/observations/zip/download/{token}', [App\Http\Controllers\ObservationZipController::class, 'download'])
    ->name('observations.zip.download')
    ->middleware(['auth', 'doNotCacheResponse']);
// "Download all my data" of the profile page (App\Jobs\GenerateAccountExport).
Route::get('/user/my-data/download/{token}', [App\Http\Controllers\AccountExportController::class, 'download'])
    ->name('account-export.download')
    ->middleware(['auth', 'doNotCacheResponse']);
Route::get('/observation/{observer}/{date}/{object}/{index?}', [App\Http\Controllers\ObservationsController::class, 'detail'])
    ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
    ->where('index', '[0-9]+')
    ->name('observations.detail');
// Edit and delete a single observation (owner or admin only)
Route::get('/observation/{observer}/{date}/{object}/{index?}/edit', [App\Http\Controllers\ObservationsController::class, 'edit'])
    ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
    ->where('index', '[0-9]+')
    ->name('observations.edit')
    ->middleware(['auth', 'verified']);

Route::delete('/observation/{observer}/{date}/{object}/{index?}', [App\Http\Controllers\ObservationsController::class, 'destroy'])
    ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
    ->where('index', '[0-9]+')
    ->name('observations.destroy')
    ->middleware(['auth', 'verified']);
Route::get('/observation/{observer}/{date}/{object}/{index?}/compare-my-last', [App\Http\Controllers\ObservationsController::class, 'compareWithMyLast'])
    ->middleware('auth')
    ->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')
    ->where('index', '[0-9]+')
    ->name('observations.compare.my-last');
// Object-scoped drawings listing (e.g. /observations/drawings/m-31)
Route::get('/observations/drawings/{slug}', [App\Http\Controllers\ObservationsController::class, 'showObjectDrawings'])->name('observations.drawings.show');
// Object-scoped observations listing (e.g. /observations/object/m-31)
Route::get('/observations/object/{slug}', [App\Http\Controllers\ObservationsController::class, 'showObject'])->name('observations.object');
// Observations for a specific observer filtered by object (e.g. /observations/wim-de-meester/m-31)
Route::get('/observations/{observer}/{object}', [App\Http\Controllers\ObservationsController::class, 'showObserverObject'])->name('observations.user.object');
// Drawings for a specific observer filtered by object (e.g. /observations/drawings/wim-de-meester/m-31)
Route::get('/observations/drawings/{observer}/{object}', [App\Http\Controllers\ObservationsController::class, 'showObserverObjectDrawings'])->name('observations.drawings.user.object');
Route::get('/observations/{observer}', 'App\Http\Controllers\ObservationsController@show')->name('observations.show');
// Separate comet observations pages
// Comet observations: support object-scoped pages and observer pages
Route::get('/cometobservations/{observer}/{object}', 'App\\Http\\Controllers\\ObservationsController@cometShowObserverObject')->name('observations.comet.user.object');
// Serves both /cometobservations/{object} and /cometobservations/{observer}: cometIndexByObject()
// shows the observer page when the slug is no comet but a user
Route::get('/cometobservations/{object}', 'App\\Http\\Controllers\\ObservationsController@cometIndexByObject')->name('observations.comet.object');
Route::get('/cometobservations', 'App\\Http\\Controllers\\ObservationsController@cometIndex')->name('observations.comet.index');

// Sketch of the week / month
Route::get('/sketch-of-the-week', function () {
    return view(
        'sketch-of-the-week-month',
        [
            'sketches' => SketchOfTheWeek::published()->orderBy('date', 'desc')->paginate(20),
            // Administrators and database experts also see the sketches chosen for a later date.
            'upcoming' => auth()->user()?->hasModeratorRole()
                ? SketchOfTheWeek::whereDate('date', '>', now()->toDateString())->orderBy('date')->get()
                : collect(),
            'week_month' => 'Week'
        ]
    );
})->name('sketch-of-the-week');
Route::get('/sketch-of-the-month', function () {
    return view(
        'sketch-of-the-week-month',
        [
            'sketches' => SketchOfTheMonth::published()->orderBy('date', 'desc')->paginate(20),
            // Administrators and database experts also see the sketches chosen for a later date.
            'upcoming' => auth()->user()?->hasModeratorRole()
                ? SketchOfTheMonth::whereDate('date', '>', now()->toDateString())->orderBy('date')->get()
                : collect(),
            'week_month' => 'Month'
        ]
    );
})->name('sketch-of-the-month');
// The resized og:image of a shared sketch or session picture (App\Services\SharePreviewImage).
Route::get('/share-preview/{path}', 'App\Http\Controllers\SharePreviewController@show')->where('path', '.*')->name('share-preview')->middleware('doNotCacheResponse');
Route::get('/sketch-of-the-week/create', 'App\Http\Controllers\SketchOfTheWeekController@create')->name('sketch-of-the-week.create')->can('add_sketch', User::class);
Route::post('/sketch-of-the-week', 'App\Http\Controllers\SketchOfTheWeekController@store')->name('sketch-of-the-week.store')->can('add_sketch', User::class);
Route::delete('/sketch-of-the-week/{id}', 'App\Http\Controllers\SketchOfTheWeekController@destroy')->name('sketch-of-the-week.destroy')->middleware('auth');
Route::get('/sketch-of-the-month/create', 'App\Http\Controllers\SketchOfTheMonthController@create')->name('sketch-of-the-month.create')->can('add_sketch', User::class);
Route::post('/sketch-of-the-month', 'App\Http\Controllers\SketchOfTheMonthController@store')->name('sketch-of-the-month.store')->can('add_sketch', User::class);
Route::delete('/sketch-of-the-month/{id}', 'App\Http\Controllers\SketchOfTheMonthController@destroy')->name('sketch-of-the-month.destroy')->middleware('auth');

Route::get('/', [App\Http\Controllers\SessionController::class, 'homepage']);
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/sponsors', 'layouts.sponsors');
Route::view('/downloads/magazines', 'layouts.downloads.magazines');
Route::view('/downloads/dsl-image-catalogs', 'layouts.downloads.dsl_image_catalogs');
Route::view('/downloads/image-catalogs', 'layouts.downloads.image_catalogs');
Route::view('/downloads/atlases', 'layouts.downloads.atlases');
// The observer's PDFs and zip files of all kinds, made by the queue workers
// (App\Jobs\QueuedPdfJob).
Route::view('/downloads/mine', 'downloads.mine')->middleware(['auth', 'doNotCacheResponse'])->name('downloads.mine');
Route::get('/downloads/dsl-atlas', [App\Http\Controllers\AtlasController::class, 'index']);
Route::post('/downloads/dsl-atlas/generate', [App\Http\Controllers\AtlasController::class, 'generate'])->middleware(['auth', 'throttle:exports'])->name('downloads.dsl-atlas.generate');
Route::post('/downloads/dsl-atlas/queue', [App\Http\Controllers\AtlasController::class, 'queue'])->middleware(['auth', 'throttle:exports'])->name('downloads.dsl-atlas.queue');
Route::get('/downloads/dsl-atlas/status/{token}', [App\Http\Controllers\AtlasController::class, 'status'])->middleware('auth')->name('downloads.dsl-atlas.status');
Route::get('/downloads/dsl-atlas/download/{token}', [App\Http\Controllers\AtlasController::class, 'download'])->middleware(['auth', 'doNotCacheResponse'])->name('downloads.dsl-atlas.download');
Route::view('/downloads/forms', 'layouts.downloads.forms');

// Object sets: data page, DSS photos and atlas charts for every object of a
// list, generated by a queue worker (App\Jobs\GenerateObjectSetsPdf).
Route::get('/object-sets', [App\Http\Controllers\ObjectSetController::class, 'index'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('object-sets.index');
Route::get('/object-sets/download/{token}', [App\Http\Controllers\ObjectSetController::class, 'download'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('object-sets.download');

// Object reports: the objects of a list in a PDF laid out by the observer's
// report layout, generated by a queue worker (App\Jobs\GenerateObjectReportPdf).
Route::get('/object-report', [App\Http\Controllers\ObjectReportController::class, 'index'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('object-report.index');
Route::get('/object-report/download/{token}', [App\Http\Controllers\ObjectReportController::class, 'download'])
    ->middleware(['auth', 'doNotCacheResponse'])->name('object-report.download');

// Instruments
Route::resource('instrument', 'App\Http\Controllers\InstrumentController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

Route::get('/instrument/{user}/{instrument}', 'App\Http\Controllers\InstrumentController@show')
    ->name('instrument.show');

Route::get('/instrument/{user}/{instrument}/edit', 'App\Http\Controllers\InstrumentController@edit')
    ->name('instrument.edit')->middleware('auth');

Route::get('/admin/instrument', 'App\Http\Controllers\InstrumentController@indexAdmin')
    ->name('instrument.indexAdmin')->can('add_sketch', User::class);

Route::get('admin/instrument_make/{make}/edit', 'App\Http\Controllers\InstrumentController@editMake')
    ->name('instrument.editMake')->can('add_sketch', User::class);

Route::post('admin/instrument_make/store', 'App\Http\Controllers\InstrumentController@storeMake')
    ->name('instrumentmake.store')->can('add_sketch', User::class);

Route::post('admin/instrument_make/destroy', 'App\Http\Controllers\InstrumentController@destroyMake')
    ->name('instrumentmake.destroy')->can('add_sketch', User::class);

// Eyepieces
Route::resource('eyepiece', 'App\Http\Controllers\EyepieceController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

Route::get('/eyepiece/{user}/{eyepiece}', 'App\Http\Controllers\EyepieceController@show')
    ->name('eyepiece.show');

Route::get('/eyepiece/{user}/{eyepiece}/edit', 'App\Http\Controllers\EyepieceController@edit')
    ->name('eyepiece.edit')->middleware('auth');

Route::get('/admin/eyepiece', 'App\Http\Controllers\EyepieceController@indexAdmin')
    ->name('eyepiece.indexAdmin')->can('add_sketch', User::class);

Route::get('admin/eyepiece_make/{make}/edit', 'App\Http\Controllers\EyepieceController@editMake')
    ->name('eyepiecemake.edit')->can('add_sketch', User::class);

Route::post('admin/eyepiece_make/store', 'App\Http\Controllers\EyepieceController@storeMake')
    ->name('eyepiecemake.store')->can('add_sketch', User::class);

Route::post('admin/eyepiece_make/destroy', 'App\Http\Controllers\EyepieceController@destroyMake')
    ->name('eyepiecemake.destroy')->can('add_sketch', User::class);

Route::get('/admin/eyepiece-types', 'App\Http\Controllers\EyepieceController@indexTypeAdmin')
    ->name('eyepiece.index-typeAdmin')->can('add_sketch', User::class);

Route::get('admin/eyepiece_type/{type}/edit', 'App\Http\Controllers\EyepieceController@editType')
    ->name('eyepiecetype.edit')->can('add_sketch', User::class);

Route::post('admin/eyepiece_type/store', 'App\Http\Controllers\EyepieceController@storeType')
    ->name('eyepiecetype.store')->can('add_sketch', User::class);

Route::post('admin/eyepiece_type/destroy', 'App\Http\Controllers\EyepieceController@destroyType')
    ->name('eyepiecetype.destroy')->can('add_sketch', User::class);

// Lenses
Route::resource('lens', 'App\Http\Controllers\LensController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

Route::get('/lens/{user}/{lens}', 'App\Http\Controllers\LensController@show')
    ->name('lens.show');

Route::get('/lens/{user}/{lens}/edit', 'App\Http\Controllers\LensController@edit')
    ->name('lens.edit')->middleware('auth');

Route::get('/admin/lens', 'App\Http\Controllers\LensController@indexAdmin')
    ->name('lens.indexAdmin')->can('add_sketch', User::class);

Route::get('admin/lens_make/{make}/edit', 'App\Http\Controllers\LensController@editMake')
    ->name('lens.editMake')->can('add_sketch', User::class);

Route::post('admin/lens_make/store', 'App\Http\Controllers\LensController@storeMake')
    ->name('lensmake.store')->can('add_sketch', User::class);

Route::post('admin/lens_make/destroy', 'App\Http\Controllers\LensController@destroyMake')
    ->name('lensmake.destroy')->can('add_sketch', User::class);

// Filters
Route::resource('filter', 'App\Http\Controllers\FilterController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

Route::get('/filter/{user}/{filter}', 'App\Http\Controllers\FilterController@show')
    ->name('filter.show');

Route::get('/filter/{user}/{filter}/edit', 'App\Http\Controllers\FilterController@edit')
    ->name('filter.edit')->middleware('auth');

Route::get('/admin/filter', 'App\Http\Controllers\FilterController@indexAdmin')
    ->name('filter.indexAdmin')->can('add_sketch', User::class);

Route::get('admin/filter_make/{make}/edit', 'App\Http\Controllers\FilterController@editMake')
    ->name('filter.editMake')->can('add_sketch', User::class);

Route::post('admin/filter_make/store', 'App\Http\Controllers\FilterController@storeMake')
    ->name('filtermake.store')->can('add_sketch', User::class);

Route::post('admin/filter_make/destroy', 'App\Http\Controllers\FilterController@destroyMake')
    ->name('filtermake.destroy')->can('add_sketch', User::class);

// Locations
Route::resource('location', 'App\Http\Controllers\LocationController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

// Which of my sites tonight? The observer's locations compared for the coming nights
Route::get('/location/best-site', [App\Http\Controllers\BestSiteController::class, 'index'])
    ->name('location.best-site')->middleware(['auth', 'verified', 'doNotCacheResponse']);

Route::get('/location/{user}/{location}', 'App\Http\Controllers\LocationController@show')
    ->name('location.show');

Route::get('/location/{user}/{location}/edit', 'App\Http\Controllers\LocationController@edit')
    ->name('location.edit')->middleware('auth');

// Instrument sets
Route::resource('instrumentset', 'App\Http\Controllers\InstrumentSetController')
    ->middleware(['auth', 'verified'])->only(['index', 'create']);

Route::get('/instrumentset/{user}/{instrumentset}', 'App\Http\Controllers\InstrumentSetController@show')
    ->name('instrumentset.show');

// Observation sessions
Route::get('/session/{user}/{session}', 'App\Http\Controllers\SessionController@show')
    ->name('session.show')->middleware('doNotCacheResponse');
Route::get('/session/{user}/{session}/export.oal.xml', [App\Http\Controllers\ObservationSearchExportController::class, 'sessionOal'])
    ->name('session.export.oal')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Object detail pages: /object/{type}/{slugOrId}
// Specific Moon path: serve a Livewire-first Moon page at /object/moon
Route::get('/object/moon', function () {
    // Compute initial ephemerides using the same logic as the aside so
    // Livewire can hydrate immediately with correct values.
    try {
        $aside = new App\Http\Livewire\EphemerisAside();
        // Ensure mount() runs the calculations and populates properties
        if (method_exists($aside, 'mount'))
            $aside->mount();
        $payload = [
            'date' => $aside->date ?? \Carbon\Carbon::now()->toDateString(),
            'rising' => $aside->moon_rise ?? null,
            'setting' => $aside->moon_set ?? null,
            'illuminated_fraction' => $aside->moon_illuminated ?? null,
            'next_new_moon' => $aside->next_new_moon ?? null,
            '_ts' => \Carbon\Carbon::now()->toIso8601String(),
        ];
    } catch (\Throwable $_) {
        $payload = [
            'date' => \Carbon\Carbon::now()->toDateString(),
            'rising' => null,
            'setting' => null,
            'illuminated_fraction' => null,
            'next_new_moon' => null,
            '_ts' => \Carbon\Carbon::now()->toIso8601String(),
        ];
    }

    $session = (object) [
        'source_type_raw' => 'moon',
        'source_type' => 'Moon',
        'name' => 'Moon',
        'id' => 'moon',
        'slug' => 'moon',
    ];

    return view('object.moon-page', ['session' => $session, 'ephemerides' => $payload]);
})->name('object.show.moon')->middleware('doNotCacheResponse');

// Specific Sun path: serve a Livewire-first Sun page at /object/sun
Route::get('/object/sun', function () {
    try {
        $aside = new App\Http\Livewire\EphemerisAside();
        if (method_exists($aside, 'mount'))
            $aside->mount();
        $payload = [
            'date' => $aside->date ?? \Carbon\Carbon::now()->toDateString(),
            'sun_times' => $aside->sun_times ?? null,
            'nautical' => $aside->nautical ?? null,
            'astronomical' => $aside->astronomical ?? null,
            '_ts' => \Carbon\Carbon::now()->toIso8601String(),
        ];
    } catch (\Throwable $_) {
        $payload = [
            'date' => \Carbon\Carbon::now()->toDateString(),
            'sun_times' => null,
            'nautical' => null,
            'astronomical' => null,
            '_ts' => \Carbon\Carbon::now()->toIso8601String(),
        ];
    }

    $session = (object) [
        'source_type_raw' => 'sun',
        'source_type' => 'Sun',
        'name' => 'Sun',
        'id' => 'sun',
        'slug' => 'sun',
    ];

    // Observations of the Sun (stored as target_table planets, key sun; some
    // older ones as objects), with the viewer's own counts and last dates
    $totalObservations = null;
    $drawings = null;
    $yourObservations = null;
    $yourDrawings = null;
    $lastObservationDate = null;
    $lastDrawingDate = null;
    try {
        $sunObservations = fn() => \App\Models\Observation::whereIn('target_table', ['planets', 'objects'])
            ->whereIn('target_key', ['sun', 'Sun']);
        $totalObservations = $sunObservations()->count();
        $drawings = $sunObservations()->where('has_drawing', 1)->count();

        if ($authUser = \Illuminate\Support\Facades\Auth::user()) {
            $yours = fn() => $sunObservations()->where('observer_user_id', $authUser->id);
            $yourObservations = $yours()->count();
            $yourDrawings = $yours()->where('has_drawing', 1)->count();
            $lastObsRaw = $yours()->max('observed_on');
            $lastObservationDate = $lastObsRaw ? \Carbon\Carbon::parse($lastObsRaw) : null;
            $lastDrawingRaw = $yours()->where('has_drawing', 1)->max('observed_on');
            $lastDrawingDate = $lastDrawingRaw ? \Carbon\Carbon::parse($lastDrawingRaw) : null;
        }
    } catch (\Throwable $_) {
        // ignore
    }

    return view('object.sun-page', compact('session', 'totalObservations', 'drawings', 'yourObservations', 'yourDrawings', 'lastObservationDate', 'lastDrawingDate') + ['ephemerides' => $payload]);
})->name('object.show.sun')->middleware('doNotCacheResponse');

// Create object multi-step wizard (must be before /object/{slug} so 'create' isn't captured as a slug)
Route::get('/object/create', [App\Http\Controllers\ObjectController::class, 'create'])
    ->name('object.create')->middleware(['auth', 'doNotCacheResponse']);

// Add comet via create wizard: select from comets_orbital_elements and persist to cometobjects
Route::get('/object/create/comet', [App\Http\Controllers\ObjectController::class, 'createComet'])
    ->name('object.create.comet')->middleware(['auth', 'doNotCacheResponse']);

Route::post('/object/create/comet', [App\Http\Controllers\ObjectController::class, 'storeComet'])
    ->name('object.store.comet')->middleware(['auth', 'doNotCacheResponse']);

// Add asteroid via create wizard: select from asteroids_orbital_elements and persist to asteroids
Route::get('/object/create/asteroid', [App\Http\Controllers\ObjectController::class, 'createAsteroid'])
    ->name('object.create.asteroid')->middleware(['auth', 'doNotCacheResponse']);

Route::post('/object/create/asteroid', [App\Http\Controllers\ObjectController::class, 'storeAsteroid'])
    ->name('object.store.asteroid')->middleware(['auth', 'doNotCacheResponse']);

Route::post('/object/check-name', [App\Http\Controllers\ObjectController::class, 'checkName'])
    ->name('object.checkName')->middleware(['auth', 'doNotCacheResponse']);

Route::get('/object/name-search', [App\Http\Controllers\ObjectController::class, 'nameSearch'])
    ->name('object.nameSearch')->middleware(['auth', 'doNotCacheResponse']);

Route::get('/object/coords', [App\Http\Controllers\ObjectController::class, 'coordsForm'])
    ->name('object.coordsForm')->middleware(['auth', 'doNotCacheResponse']);

Route::post('/object/check-coords', [App\Http\Controllers\ObjectController::class, 'checkCoords'])
    ->name('object.checkCoords')->middleware(['auth', 'doNotCacheResponse']);

Route::get('/object/coords-search', [App\Http\Controllers\ObjectController::class, 'coordsSearch'])
    ->name('object.coordsSearch')->middleware(['auth', 'doNotCacheResponse']);

Route::get('/object/details', [App\Http\Controllers\ObjectController::class, 'detailsForm'])
    ->name('object.details')->middleware(['auth', 'doNotCacheResponse']);

Route::post('/object', [App\Http\Controllers\ObjectController::class, 'store'])
    ->name('object.store')->middleware(['auth', 'doNotCacheResponse']);

// The altitude graphs of the object pages; the browser keeps them, which NoCacheForAuth would forbid
Route::get('/object-graphs/{graph}.png', [App\Http\Controllers\ObjectGraphController::class, 'show'])
    ->where('graph', 'night|year')
    ->name('object.graph')
    ->middleware(['doNotCacheResponse', 'throttle:120,1'])
    ->withoutMiddleware(App\Http\Middleware\NoCacheForAuth::class);
Route::get('/object/{slug}', [App\Http\Controllers\ObjectController::class, 'show'])
    ->name('object.show')->middleware('doNotCacheResponse');

// Search results page (Livewire-powered)
Route::get('/search', [App\Http\Controllers\SearchController::class, 'results'])
    ->name('search.results')->middleware('doNotCacheResponse');

// Advanced object search (filter builder form + results)
Route::get('/search/advanced', [App\Http\Controllers\SearchController::class, 'advanced'])
    ->name('search.advanced')->middleware('doNotCacheResponse');
Route::get('/search/advanced/results', [App\Http\Controllers\SearchController::class, 'advancedResults'])
    ->name('search.advanced.results')->middleware('doNotCacheResponse');
Route::get('/search/observations/advanced', [App\Http\Controllers\SearchController::class, 'advancedObservations'])
    ->name('search.observations.advanced')->middleware('doNotCacheResponse');
Route::get('/search/observations/advanced/results', [App\Http\Controllers\SearchController::class, 'advancedObservationResults'])
    ->name('search.observations.advanced.results')->middleware('doNotCacheResponse');

// Search exports (PDF / plain text / APD)
Route::get('/search/names.pdf', [App\Http\Controllers\SearchExportController::class, 'namesPdf'])
    ->name('search.names.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/search/table.pdf', [App\Http\Controllers\SearchExportController::class, 'tablePdf'])
    ->name('search.table.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/search/argo.txt', [App\Http\Controllers\SearchExportController::class, 'argoNavis'])
    ->name('search.argo')->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/search/skylist.skylist', [App\Http\Controllers\SearchExportController::class, 'skylist'])
    ->name('search.skylist')->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/search/pifinder.pifinder', [App\Http\Controllers\SearchExportController::class, 'pifinder'])
    ->name('search.pifinder')->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/search/stxt.txt', [App\Http\Controllers\SearchExportController::class, 'stxt'])
    ->name('search.stxt')->middleware(['doNotCacheResponse', 'throttle:exports']);
Route::get('/search/apd.apd', [App\Http\Controllers\SearchExportController::class, 'apd'])
    ->name('search.apd')->middleware(['doNotCacheResponse', 'throttle:exports']);

Route::get('/observing-list/{list}/export/names.pdf', [App\Http\Controllers\ObservingListExportController::class, 'namesPdf'])
    ->name('observing-list.export.names.pdf')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/table.pdf', [App\Http\Controllers\ObservingListExportController::class, 'tablePdf'])
    ->name('observing-list.export.table.pdf')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/argo.txt', [App\Http\Controllers\ObservingListExportController::class, 'argoNavis'])
    ->name('observing-list.export.argo')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/skylist.skylist', [App\Http\Controllers\ObservingListExportController::class, 'skylist'])
    ->name('observing-list.export.skylist')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/stxt.txt', [App\Http\Controllers\ObservingListExportController::class, 'stxt'])
    ->name('observing-list.export.stxt')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/apd.apd', [App\Http\Controllers\ObservingListExportController::class, 'apd'])
    ->name('observing-list.export.apd')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/stellarium.sol', [App\Http\Controllers\ObservingListExportController::class, 'stellarium'])
    ->name('observing-list.export.stellarium')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/pifinder.pifinder', [App\Http\Controllers\ObservingListExportController::class, 'pifinder'])
    ->name('observing-list.export.pifinder')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);
Route::get('/observing-list/{list}/export/oal.xml', [App\Http\Controllers\ObservingListExportController::class, 'oal'])
    ->name('observing-list.export.oal')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:exports']);

// Catalogs overview page
Route::get('/catalogs', [App\Http\Controllers\CatalogController::class, 'index'])
    ->name('catalogs.index');

// Edit object (only for admins and database experts)
Route::get('/object/{slug}/edit', [App\Http\Controllers\ObjectController::class, 'edit'])
    ->name('object.edit')->middleware(['auth', 'doNotCacheResponse']);

// Star chart of the object as the edit form has it (only for admins and database experts)
Route::get('/object/{slug}/edit/preview-chart', [App\Http\Controllers\ObjectController::class, 'editPreviewChart'])
    ->name('object.edit.preview-chart')->middleware(['auth', 'doNotCacheResponse']);

// Update object (only for admins and database experts)
Route::put('/object/{slug}', [App\Http\Controllers\ObjectController::class, 'update'])
    ->name('object.update')->middleware(['auth', 'doNotCacheResponse']);

// Update object from SIMBAD (only for admins and database experts)
Route::post('/object/{slug}/update-from-simbad', [App\Http\Controllers\ObjectController::class, 'updateFromSimbad'])
    ->name('object.updateFromSimbad')->middleware(['auth', 'doNotCacheResponse']);

// Delete object (only for admins and database experts)
Route::delete('/object/{slug}', [App\Http\Controllers\ObjectController::class, 'destroy'])
    ->name('object.destroy')->middleware(['auth', 'doNotCacheResponse']);

// Report an error in an object (any logged-in observer)
Route::post('/object/{slug}/report-error', [App\Http\Controllers\ObjectController::class, 'reportError'])
    ->name('object.report-error')->middleware(['auth', 'verified', 'doNotCacheResponse', 'throttle:10,60']);

// Nearby names PDF export (uses query params ra, dec, radius)
Route::get('/object/{slug}/nearby-names.pdf', [App\Http\Controllers\NearbyExportController::class, 'namesPdf'])
    ->name('object.nearby.names.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);

// Nearby table PDF export (landscape full table)
Route::get('/object/{slug}/nearby-table.pdf', [App\Http\Controllers\NearbyExportController::class, 'tablePdf'])
    ->name('object.nearby.table.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);

// The object with the naked eye, in the finder and in the telescope
// (App\Livewire\ObjectFieldViews), and the same views as a PDF.
// The drawings of an object side by side per aperture class, and those of one observer over time.
Route::get('/object/{slug}/drawings/compare', [App\Http\Controllers\ObjectDrawingComparisonController::class, 'show'])
    ->name('object.drawings.compare');
Route::get('/object/{slug}/drawings/observer/{observer}', [App\Http\Controllers\ObjectDrawingComparisonController::class, 'observer'])
    ->name('object.drawings.observer');
Route::get('/object/{slug}/field-views', [App\Http\Controllers\ObjectFieldViewController::class, 'show'])
    ->name('object.field-views')->middleware(['auth', 'doNotCacheResponse']);
Route::get('/object/{slug}/field-views.pdf', [App\Http\Controllers\ObjectFieldViewController::class, 'pdf'])
    ->name('object.field-views.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);

// Nearby star chart PDF export
Route::get('/object/{slug}/nearby-chart.pdf', [App\Http\Controllers\NearbyExportController::class, 'chartPdf'])
    ->name('object.nearby.chart.pdf')->middleware(['auth', 'doNotCacheResponse', 'throttle:exports']);

// Nearby Argo Navis export (plain text)
Route::get('/object/{slug}/nearby-argo.txt', [App\Http\Controllers\NearbyExportController::class, 'argoNavis'])
    ->name('object.nearby.argo')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Nearby SkySafari .skylist export (plain text)
Route::get('/object/{slug}/nearby-skylist.skylist', [App\Http\Controllers\NearbyExportController::class, 'skylist'])
    ->name('object.nearby.skylist')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Nearby PiFinder export (.pifinder, JSON)
Route::get('/object/{slug}/nearby-pifinder.pifinder', [App\Http\Controllers\NearbyExportController::class, 'pifinder'])
    ->name('object.nearby.pifinder')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Nearby Stellarium observing list export (.sol, JSON)
Route::get('/object/{slug}/nearby-stellarium.sol', [App\Http\Controllers\NearbyExportController::class, 'stellarium'])
    ->name('object.nearby.stellarium')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Nearby SkyTools plain TXT export (one object name per line)
Route::get('/object/{slug}/nearby-stxt.txt', [App\Http\Controllers\NearbyExportController::class, 'stxt'])
    ->name('object.nearby.stxt')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Nearby AstroPlanner .apd export (SQLite database file)
Route::get('/object/{slug}/nearby-apd.apd', [App\Http\Controllers\NearbyExportController::class, 'apd'])
    ->name('object.nearby.apd')->middleware(['doNotCacheResponse', 'throttle:exports']);

// Create session (authenticated)
Route::get('/sessions/create', [App\Http\Controllers\SessionController::class, 'create'])
    ->name('session.create')->middleware(['auth', 'doNotCacheResponse']);

// My sessions (authenticated)
// Note: /my-sessions removed in favor of /sessions/{user} - use route('session.user', [Auth::user()->slug]) when needed

// All sessions (public)
Route::get('/sessions', [App\Http\Controllers\SessionController::class, 'all'])->name('session.all');

// Sessions by user (public): show sessions for a given observer username or slug
Route::get('/sessions/{user}', [App\Http\Controllers\SessionController::class, 'user'])
    ->name('session.user')->middleware('doNotCacheResponse');

// Delete session (authenticated, owner only - controller enforces)
Route::post('/sessions/{session}/delete', [App\Http\Controllers\SessionController::class, 'destroy'])
    ->name('session.destroy')->middleware('auth');

// Adapt session: create a new session prefilled from an existing one (owner only)
Route::get('/sessions/{session}/adapt', [App\Http\Controllers\SessionController::class, 'adapt'])
    ->name('session.adapt')->middleware(['auth', 'doNotCacheResponse']);

Route::get('/instrumentset/{user}/{instrumentset}/edit', 'App\Http\Controllers\InstrumentSetController@edit')
    ->name('instrumentset.edit')->middleware('auth');

// Likes for observations (deepsky / comet)
Route::post('/observation/like', [App\Http\Controllers\ObservationLikeController::class, 'toggle'])->name('observation.like')->middleware('auth');

// Who liked an observation, session, observing list or finding note (logged-in observers only)
Route::get('/likes/{kind}/{id}', [App\Http\Controllers\LikersController::class, 'show'])
    ->whereIn('kind', App\Http\Controllers\LikersController::KINDS)->whereNumber('id')
    ->name('likes.likers')->middleware(['auth', 'doNotCacheResponse', 'throttle:120,1']);

// Comments for observations (deepsky / comet)
Route::post('/observation/comments', [App\Http\Controllers\ObservationCommentController::class, 'store'])
    ->name('observation.comments.store')
    ->middleware(['auth', 'verified', 'throttle:comments']);
Route::delete('/observation/comments/{comment}', [App\Http\Controllers\ObservationCommentController::class, 'destroy'])
    ->name('observation.comments.destroy')
    ->middleware(['auth', 'verified']);

// Popular observations
Route::get('/popular-observations', [App\Http\Controllers\PopularObservationController::class, 'index'])->name('observations.popular');

Route::get('/popular-objects', [App\Http\Controllers\PopularObjectController::class, 'index'])->name('objects.popular');

// The faintest objects seen with at most an aperture
Route::get('/records/aperture', [App\Http\Controllers\ApertureRecordsController::class, 'index'])->name('records.aperture');

// The SQM and NELM of the observations per cell of 0.25°, only cells with several observers
Route::get('/sky-brightness-map', [App\Http\Controllers\SkyBrightnessMapController::class, 'index'])->name('sky-brightness-map');

// Popular sessions
Route::get('/popular-sessions', function () {
    return view('observations.popular-sessions');
})->name('observations.popular.sessions');

Route::get('/statistics', [App\Http\Controllers\StatisticsController::class, 'index'])->name('statistics.index');

// Messages
Route::get('/messages', [App\Http\Controllers\MessagesController::class, 'index'])
    ->name('messages.index')
    ->middleware(['auth', 'doNotCacheResponse']);
// Verified, as sending is: otherwise the text is lost when Send redirects to the verification notice.
Route::get('/messages/create', [App\Http\Controllers\MessagesController::class, 'create'])
    ->name('messages.create')
    ->middleware(['auth', 'verified', 'doNotCacheResponse']);
Route::post('/messages', [App\Http\Controllers\MessagesController::class, 'store'])
    ->name('messages.store')
    ->middleware(['auth', 'verified', 'throttle:messages']);
Route::get('/messages/{id}', [App\Http\Controllers\MessagesController::class, 'show'])
    ->name('messages.show')
    ->middleware(['auth', 'doNotCacheResponse']);

// Admin broadcast
Route::post('/messages/broadcast', [App\Http\Controllers\MessagesController::class, 'broadcast'])->name('messages.broadcast')->middleware('can:broadcast,App\\Models\\User');

// Mark all messages as read
Route::post('/messages/mark-all-read', [App\Http\Controllers\MessagesController::class, 'markAllRead'])
    ->name('messages.markAllRead')
    ->middleware(['auth', 'doNotCacheResponse']);

// Delete all messages for current user (mark as deleted)
Route::post('/messages/delete-all', [App\Http\Controllers\MessagesController::class, 'deleteAll'])
    ->name('messages.deleteAll')
    ->middleware(['auth', 'doNotCacheResponse']);

// Reply data (plain-text message) for prefill via AJAX
Route::get('/messages/{id}/reply-data', [App\Http\Controllers\MessagesController::class, 'replyData'])
    ->name('messages.replyData')
    ->middleware(['auth', 'doNotCacheResponse']);

// Delete a message (mark deleted in legacy messagesDeleted table)
Route::post('/messages/{id}/delete', [App\Http\Controllers\MessagesController::class, 'destroy'])
    ->name('messages.destroy')
    ->middleware(['auth', 'doNotCacheResponse']);
// Delete, mark read or mark unread the messages selected in the inbox
Route::post('/messages/bulk', [App\Http\Controllers\MessagesController::class, 'bulk'])
    ->name('messages.bulk')
    ->middleware(['auth', 'doNotCacheResponse']);
Route::post('/messages/{id}/unread', [App\Http\Controllers\MessagesController::class, 'markUnread'])
    ->name('messages.markUnread')
    ->middleware(['auth', 'doNotCacheResponse']);
// Block and unblock an observer: they can't send the user messages
Route::post('/messages/blocks', [App\Http\Controllers\MessagesController::class, 'block'])
    ->name('messages.block')
    ->middleware(['auth', 'doNotCacheResponse']);
Route::post('/messages/blocks/{userId}/delete', [App\Http\Controllers\MessagesController::class, 'unblock'])
    ->name('messages.unblock')
    ->middleware(['auth', 'doNotCacheResponse']);
// Bulk-delete grouped sent message (delete all per-recipient rows matching content of the representative id)
Route::post('/messages/{id}/delete-group', [App\Http\Controllers\MessagesController::class, 'bulkDestroy'])
    ->name('messages.destroyGroup')
    ->middleware(['auth', 'doNotCacheResponse']);

// Sitemap (cached): generates a simple sitemap.xml with main pages and recent public sessions
// Observing Lists
// Public discover page (no auth required)
Route::get('/observing-lists/discover', [App\Http\Controllers\ObservingListController::class, 'discover'])
    ->name('observing-lists.discover');

// Public list detail page (private lists still guarded in controller)
// Logging in to the DeepskyLog GoTo app with Google or GitHub (AppLoginController)
Route::get('/app/login', [App\Http\Controllers\AppLoginController::class, 'start'])
    ->name('app-login.start')->middleware(['doNotCacheResponse', 'throttle:20,1']);
Route::post('/app/login', [App\Http\Controllers\AppLoginController::class, 'confirm'])
    ->name('app-login.confirm')->middleware(['auth', 'doNotCacheResponse', 'throttle:20,1']);
Route::get('/app/login/redeem', [App\Http\Controllers\AppLoginController::class, 'redeem'])
    ->name('app-login.redeem')->middleware(['doNotCacheResponse', 'throttle:20,1']);

Route::get('/observing-list/{list}', [App\Http\Controllers\ObservingListController::class, 'show'])
    ->name('observing-list.show');

Route::middleware(['auth', 'verified'])->group(function () {
    // My observing lists (owned + subscribed)
    Route::get('/observing-lists', [App\Http\Controllers\ObservingListController::class, 'index'])
        ->name('observing-lists.index');

    // Set as active observing list
    Route::post('/observing-list/{list}/set-active', [App\Http\Controllers\ObservingListController::class, 'setActive'])
        ->name('observing-list.set-active');

    // "Working on": the user's own lists and subscribed lists they work on
    Route::post('/observing-list/{list}/pin', [App\Http\Controllers\ObservingListController::class, 'pin'])
        ->name('observing-list.pin');
    Route::post('/observing-list/{list}/unpin', [App\Http\Controllers\ObservingListController::class, 'unpin'])
        ->name('observing-list.unpin');
    Route::post('/observing-list/{list}/pin/note', [App\Http\Controllers\ObservingListController::class, 'pinNote'])
        ->name('observing-list.pin-note');
    Route::post('/observing-lists/working-on/note', [App\Http\Controllers\ObservingListController::class, 'workingOnNote'])
        ->name('observing-lists.working-on-note');

    // Subscribe to public list
    Route::post('/observing-list/{list}/subscribe', [App\Http\Controllers\ObservingListController::class, 'subscribe'])
        ->name('observing-list.subscribe');

    // Unsubscribe from list
    Route::post('/observing-list/{list}/unsubscribe', [App\Http\Controllers\ObservingListController::class, 'unsubscribe'])
        ->name('observing-list.unsubscribe');

    // Toggle like on observing list (AJAX)
    Route::post('/observing-list/{list}/toggle-like', [App\Http\Controllers\ObservingListController::class, 'toggleLike'])
        ->name('observing-list.toggle-like');

    // Create new observing list
    Route::get('/observing-lists/create', [App\Http\Controllers\ObservingListController::class, 'create'])
        ->name('observing-list.create');
    Route::post('/observing-lists', [App\Http\Controllers\ObservingListController::class, 'store'])
        ->name('observing-list.store');
    Route::post('/observing-lists/tonight', [App\Http\Controllers\ObservingListController::class, 'storeTonight'])
        ->name('observing-list.store-tonight');
    Route::view('/observing-lists/night', 'observing-lists.night')
        ->name('observing-list.night')->middleware('doNotCacheResponse');
    Route::view('/observing-lists/messier-marathon', 'observing-lists.messier-marathon')
        ->name('observing-list.messier-marathon')->middleware('doNotCacheResponse');
    // Revisit with your telescope: seen objects the telescope shows much better
    Route::view('/observing-lists/revisit', 'observing-lists.revisit')
        ->name('observing-list.revisit')->middleware('doNotCacheResponse');
    // The trip planner: what is new for the observer at a place picked on a map
    Route::view('/observing-lists/trip', 'observing-lists.trip')
        ->name('observing-list.trip')->middleware('doNotCacheResponse');
    // Next for you: unseen objects the observers who saw the same objects saw too
    Route::view('/observing-lists/next-for-you', 'observing-lists.next-for-you')
        ->name('observing-list.next-for-you')->middleware('doNotCacheResponse');
    // The beginner path: about 30 showpieces for a new observer's telescope and location
    Route::view('/beginner-path', 'beginner-path')
        ->name('beginner-path')->middleware('doNotCacheResponse');
    // Observing partners nearby: observers who opted in, found by the cell of their standard location
    Route::view('/observing-partners', 'observing-partners')
        ->name('observing-partners')->middleware('doNotCacheResponse');
    // Observing requests: objects observers ask the others to observe
    Route::view('/observing-requests', 'observing-requests')
        ->name('observing-requests')->middleware('doNotCacheResponse');
    // Measure your sky: the naked-eye limiting magnitude from a count of stars
    Route::view('/sky-quality/star-count', 'sky-star-count')
        ->name('sky-quality.star-count')->middleware('doNotCacheResponse');
    // What's new for me: the objects a telescope or eyepiece adds
    Route::get('/instrument/{user}/{instrument}/whats-new', [App\Http\Controllers\WhatsNewEquipmentController::class, 'instrument'])
        ->name('instrument.whats-new')->middleware('doNotCacheResponse');
    Route::get('/eyepiece/{user}/{eyepiece}/whats-new', [App\Http\Controllers\WhatsNewEquipmentController::class, 'eyepiece'])
        ->name('eyepiece.whats-new')->middleware('doNotCacheResponse');
    // What if I bought…: the objects a telescope the observer does not have adds
    Route::view('/instrument/what-if', 'equipment.what-if')
        ->name('instrument.what-if')->middleware('doNotCacheResponse');
    // What if I bought this eyepiece: the objects an eyepiece the observer does not have adds to a telescope
    Route::get('/instrument/{user}/{instrument}/what-if-eyepiece', [App\Http\Controllers\WhatsNewEquipmentController::class, 'plannedEyepiece'])
        ->name('instrument.what-if-eyepiece')->middleware('doNotCacheResponse');

    // Edit / update / delete an observing list
    Route::get('/observing-list/{list}/edit', [App\Http\Controllers\ObservingListController::class, 'edit'])
        ->name('observing-list.edit');
    Route::put('/observing-list/{list}', [App\Http\Controllers\ObservingListController::class, 'update'])
        ->name('observing-list.update');
    Route::delete('/observing-list/{list}', [App\Http\Controllers\ObservingListController::class, 'destroy'])
        ->name('observing-list.destroy');

    // Items: add (from object page, quick-add via Livewire component) and remove
    Route::post('/observing-list/{list}/items', [App\Http\Controllers\ObservingListController::class, 'addItem'])
        ->name('observing-list.items.store');
    Route::get('/observing-list/{list}/items/{item}/edit', [App\Http\Controllers\ObservingListController::class, 'editItem'])
        ->name('observing-list.items.edit');
    Route::patch('/observing-list/{list}/items/{item}', [App\Http\Controllers\ObservingListController::class, 'updateItem'])
        ->name('observing-list.items.update');
    Route::delete('/observing-list/{list}/items/{item}', [App\Http\Controllers\ObservingListController::class, 'removeItem'])
        ->name('observing-list.items.destroy');

    // Autofill notes for all un-noted items in a list from legacy observations
    Route::post('/observing-list/{list}/items/autofill-notes', [App\Http\Controllers\ObservingListController::class, 'batchAutofillNotes'])
        ->name('observing-list.items.autofill-notes');

    // At the eyepiece: the current and next object of a list with times,
    // "Log it", and the observations the page kept while offline
    Route::get('/observing-lists/eyepiece', [App\Http\Controllers\AtTheEyepieceController::class, 'index'])
        ->name('observing-lists.eyepiece')->middleware('doNotCacheResponse');
    Route::get('/observing-list/{list}/eyepiece', [App\Http\Controllers\AtTheEyepieceController::class, 'show'])
        ->name('observing-list.eyepiece')->middleware('doNotCacheResponse');
    Route::get('/observing-list/{list}/eyepiece/{item}/log', [App\Http\Controllers\AtTheEyepieceController::class, 'log'])
        ->whereNumber('item')->name('observing-list.eyepiece.log')->middleware('doNotCacheResponse');
    Route::post('/observing-list/{list}/eyepiece/observations', [App\Http\Controllers\AtTheEyepieceController::class, 'store'])
        ->name('observing-list.eyepiece.store')->middleware('throttle:60,1');

    // Finding notes of an object, from the page at the eyepiece (the object
    // page uses the Livewire ObjectFindingNotes)
    Route::post('/finding-notes', [App\Http\Controllers\ObjectFindingNoteController::class, 'store'])
        ->name('finding-notes.store')->middleware('throttle:20,1');
    Route::post('/finding-notes/{note}/like', [App\Http\Controllers\ObjectFindingNoteController::class, 'toggleLike'])
        ->whereNumber('note')->name('finding-notes.like')->middleware('throttle:60,1');

    // Empty all items from a list (but keep the list itself)
    Route::post('/observing-list/{list}/empty', [App\Http\Controllers\ObservingListController::class, 'emptyList'])
        ->name('observing-list.empty');

    // Import objects from a file
    Route::post('/observing-list/{list}/import', [App\Http\Controllers\ObservingListController::class, 'importFromFile'])
        ->name('observing-list.import');

    // Batch-add objects to the user's active observing list
    Route::post('/observing-lists/active/batch-add', [App\Http\Controllers\ObservingListController::class, 'batchAddToActiveList'])
        ->name('observing-list.active.batch-add');

    // Toggle one object in the user's active observing list
    Route::post('/observing-lists/active/toggle-item', [App\Http\Controllers\ObservingListController::class, 'toggleActiveListItem'])
        ->name('observing-list.active.toggle-item');

    // Batch-add nearby objects (by coordinates) to the user's active observing list
    Route::post('/observing-lists/active/batch-add-nearby', [App\Http\Controllers\ObservingListController::class, 'batchAddNearbyToActiveList'])
        ->name('observing-list.active.batch-add-nearby');

    // Comments: add and delete
    Route::post('/observing-list/{list}/comments', [App\Http\Controllers\ObservingListController::class, 'storeComment'])
        ->name('observing-list.comments.store')->middleware('throttle:comments');
    Route::delete('/observing-list/{list}/comments/{comment}', [App\Http\Controllers\ObservingListController::class, 'destroyComment'])
        ->name('observing-list.comments.destroy');
});

Route::get('/sitemap.xml', function () {
    $xml = Cache::remember('sitemap_xml_v1', 60 * 60 * 12, function () {
        $base = rtrim(config('app.url') ?: url('/'), '/');
        $now = now()->toAtomString();

        $urls = [];
        // Static / important pages
        $urls[] = ['loc' => $base . '/', 'lastmod' => $now, 'changefreq' => 'daily', 'priority' => '1.0'];
        $urls[] = ['loc' => $base . '/sessions', 'lastmod' => $now, 'changefreq' => 'daily', 'priority' => '0.8'];
        $urls[] = ['loc' => $base . '/popular-sessions', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.7'];
        $urls[] = ['loc' => $base . '/popular-objects', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.7'];
        $urls[] = ['loc' => $base . '/records/aperture', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.5'];
        $urls[] = ['loc' => $base . '/sky-brightness-map', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.5'];
        $urls[] = ['loc' => $base . '/popular-observations', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.7'];
        $urls[] = ['loc' => $base . '/statistics', 'lastmod' => $now, 'changefreq' => 'weekly', 'priority' => '0.7'];
        $urls[] = ['loc' => $base . '/drawings', 'lastmod' => $now, 'changefreq' => 'monthly', 'priority' => '0.5'];
        $urls[] = ['loc' => $base . '/cometdrawings', 'lastmod' => $now, 'changefreq' => 'monthly', 'priority' => '0.5'];

        // Recent public sessions (limit to avoid heavy queries)
        try {
            $sessions = ObservationSession::where('active', 1)
                ->orderByDesc('enddate')
                ->limit(1000)
                ->with('observer:id,username,slug')
                ->get(['id', 'slug', 'observerid', 'enddate']);

            // observation_sessions has no timestamps: the end of the session is
            // the closest thing to a modification date.
            foreach ($sessions as $s) {
                $slug = $s->observer?->slug ?? $s->observerid;
                $loc = $base . '/session/' . $slug . '/' . ($s->slug ?? $s->id);
                $urls[] = ['loc' => $loc, 'lastmod' => optional($s->enddate)->toAtomString() ?? $now, 'changefreq' => 'monthly', 'priority' => '0.5'];
            }
        } catch (\Throwable $e) {
            // If the DB is unavailable, return only the static urls
        }

        // Build XML (use PHP_EOL so we don't include literal "\n" sequences
        // and ensure proper XML escaping for values)
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;
        foreach ($urls as $u) {
            $xml .= "  <url>" . PHP_EOL;
            // Use XML-safe escaping
            $loc = htmlspecialchars($u['loc'], ENT_XML1 | ENT_COMPAT, 'UTF-8');
            $xml .= '    <loc>' . $loc . "</loc>" . PHP_EOL;
            if (!empty($u['lastmod'])) {
                $xml .= '    <lastmod>' . $u['lastmod'] . "</lastmod>" . PHP_EOL;
            }
            $xml .= '    <changefreq>' . $u['changefreq'] . "</changefreq>" . PHP_EOL;
            $xml .= '    <priority>' . $u['priority'] . "</priority>" . PHP_EOL;
            $xml .= "  </url>" . PHP_EOL;
        }
        $xml .= '</urlset>' . PHP_EOL;

        return $xml;
    });

    return Response::make($xml, 200, ['Content-Type' => 'application/xml']);
})->name('sitemap');

// A page that does not exist: through the web middleware, so that the 404 page knows the observer
// and their language. Not for files (/wp-login.php, a missing image): scanners would each get a session.
Route::fallback(fn () => abort(404))->where('fallbackPlaceholder', '(?!\.)(?!.*/\.)(?!.*\.[A-Za-z0-9]{2,5}$).*');

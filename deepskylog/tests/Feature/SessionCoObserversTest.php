<?php

use App\Jobs\BuildSessionCopies;
use App\Jobs\SendSessionInvitations;
use App\Livewire\CreateSession;
use App\Models\Location;
use App\Models\MessageBlock;
use App\Models\ObservationSession;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

// The co-observers of a session get a copy of it and their observations of
// those nights are linked to it: only observers with an account, never one
// who blocked the observer, and only the observer's own locations.

function scoLocation(User $owner, string $slug = 'site'): Location
{
    return Location::query()->create([
        'user_id' => $owner->id, 'name' => 'Site '.$slug, 'longitude' => 4.5, 'latitude' => 50.5,
        'timezone' => 'Europe/Brussels', 'limitingMagnitude' => -999, 'skyBackground' => -999, 'elevation' => 0,
        'country' => 'Belgium', 'active' => true, 'observer' => $owner->username, 'observations' => 0, 'slug' => $slug,
    ]);
}

function scoForm(Location $location, array $observers)
{
    return Livewire::test(CreateSession::class)
        ->set('name', 'Night out')
        ->set('locationid', $location->id)
        ->set('begindate', '2026-01-01')
        ->set('enddate', '2026-01-02')
        ->set('otherObservers', $observers);
}

beforeEach(fn () => Bus::fake([BuildSessionCopies::class, SendSessionInvitations::class]));

it('refuses a co-observer without an account', function () {
    $creator = User::factory()->create();
    $this->actingAs($creator);

    scoForm(scoLocation($creator), ['NobodyHere'])->call('save')->assertHasErrors('otherObservers.0');

    expect(ObservationSession::where('observerid', $creator->username)->exists())->toBeFalse();
    Bus::assertNotDispatched(BuildSessionCopies::class);
});

it('leaves out a co-observer who blocked the observer', function () {
    $creator = User::factory()->create();
    $friend = User::factory()->create();
    $blocker = User::factory()->create();
    MessageBlock::create(['user_id' => $blocker->id, 'blocked_user_id' => $creator->id]);
    $this->actingAs($creator);

    scoForm(scoLocation($creator), [$friend->username, $blocker->username])->call('save')->assertHasNoErrors();

    $session = ObservationSession::where('observerid', $creator->username)->firstOrFail();
    expect(DB::table('sessionObservers')->where('sessionid', $session->id)->pluck('observer')->all())->toBe([$friend->username]);
    Bus::assertDispatched(BuildSessionCopies::class, fn ($job) => ! in_array($blocker->username, $job->participants, true));
    Bus::assertDispatched(SendSessionInvitations::class, fn ($job) => $job->recipients === [$friend->username]);
});

it('refuses the location of another observer', function () {
    $creator = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($creator);

    scoForm(scoLocation($other, 'theirs'), [])->call('save')->assertHasErrors('locationid');
    scoForm(scoLocation($creator, 'mine'), [])->call('save')->assertHasNoErrors();
});

it('keeps the co-observers and location an old session already has', function () {
    $creator = User::factory()->create();
    $other = User::factory()->create();
    $theirs = scoLocation($other, 'theirs');
    $session = ObservationSession::create([
        'name' => 'Old night', 'observerid' => $creator->username, 'locationid' => $theirs->id,
        'begindate' => '2012-11-16 00:00:00', 'enddate' => '2012-11-17 23:59:59', 'weather' => '', 'equipment' => '',
        'comments' => '', 'language' => 'nl', 'active' => 1,
    ]);
    DB::table('sessionObservers')->insert(['sessionid' => $session->id, 'observer' => 'J']);
    $this->actingAs($creator);

    Livewire::test(CreateSession::class, ['session' => $session])
        ->set('name', 'Old night, edited')
        ->call('save')
        ->assertHasNoErrors();

    expect($session->fresh()->name)->toBe('Old night, edited')
        ->and(DB::table('sessionObservers')->where('sessionid', $session->id)->pluck('observer')->all())->toBe(['J']);
});

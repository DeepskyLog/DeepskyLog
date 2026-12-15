<?php

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Livewire\CreateInstrument;
use App\Livewire\InstrumentTable;
use App\Livewire\LocationTable;
use App\Livewire\ObservationConditions;
use App\Livewire\RemoveUserTable;
use App\Models\Instrument;
use App\Models\InstrumentSet;
use App\Models\Location;
use App\Models\User;
use Database\Factories\InstrumentFactory;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Livewire\Livewire;
use Tests\Support\CreateLocationCountingLookups;

it('detaches an instrument from its sets and clears the default when it is deleted', function () {
    $user = User::factory()->create();
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);
    $set = InstrumentSet::factory()->create(['user_id' => $user->id]);
    $set->instruments()->attach($instrument->id);
    $user->forceFill(['stdtelescope' => $instrument->id])->save();

    $this->actingAs($user);
    (new InstrumentTable)->clickToDelete($instrument->id);

    expect(Instrument::find($instrument->id))->toBeNull()
        ->and(DB::table('instrument_set_instrument')->count())->toBe(0)
        ->and($user->fresh()->stdtelescope)->toBeNull();
});

it('does not delete the equipment of another user', function () {
    $owner = User::factory()->create();
    $instrument = InstrumentFactory::new()->create(['user_id' => $owner->id, 'observer' => $owner->username]);

    $this->actingAs(User::factory()->create());
    (new InstrumentTable)->clickToDelete($instrument->id);

    expect(Instrument::find($instrument->id))->not->toBeNull();
});

it('clears the default location and set when they are deleted', function () {
    $user = User::factory()->create();
    $location = LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);
    $set = InstrumentSet::factory()->create(['user_id' => $user->id]);
    $set->locations()->attach($location->id);
    $user->forceFill(['stdlocation' => $location->id, 'stdinstrumentset' => $set->id])->save();

    $location->delete();
    $set->delete();

    expect($user->fresh()->stdlocation)->toBeNull()
        ->and($user->fresh()->stdinstrumentset)->toBeNull()
        ->and(DB::table('instrument_set_location')->count())->toBe(0);
});

it('returns the selected instrument from the instrument api, also without a default', function () {
    $user = User::factory()->create();
    $instrument = InstrumentFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username]);

    $this->actingAs($user)
        ->getJson('/api/instrument.api?selected='.$instrument->id)
        ->assertOk()
        ->assertJsonPath('0.id', $instrument->id);

    $this->actingAs($user)->getJson('/api/instrument.api?selected=')->assertOk();
});

it('shows unknown countries in the location table', function () {
    $user = User::factory()->create();
    LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'country' => 'Unknown']);
    LocationFactory::new()->create(['user_id' => $user->id, 'observer' => $user->username, 'country' => '']);

    $this->actingAs($user);
    Livewire::test(LocationTable::class)->assertOk();
});

it('only looks the location data up when the coordinates change', function () {
    $user = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'latitude' => 50.5, 'longitude' => 4.5,
        'elevation' => 100, 'country' => 'Belgium', 'timezone' => 'Europe/Brussels',
    ]);
    $this->actingAs($user);

    CreateLocationCountingLookups::$lookups = 0;
    Livewire::test(CreateLocationCountingLookups::class, ['location' => $location])->call('save');

    expect(CreateLocationCountingLookups::$lookups)->toBe(0)
        ->and($location->fresh()->country)->toBe('Belgium')
        ->and($location->fresh()->timezone)->toBe('Europe/Brussels');

    Livewire::test(CreateLocationCountingLookups::class, ['location' => $location->fresh()])
        ->set('latitude', 51.0)
        ->call('save');

    expect(CreateLocationCountingLookups::$lookups)->toBe(2);
});

it('keeps the NELM of a location when it is edited with an fstOffset', function () {
    $user = User::factory()->create(['fstOffset' => 0.3]);
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'limitingMagnitude' => 6.2, 'skyBackground' => -999,
        'country' => 'Belgium', 'timezone' => 'Europe/Brussels',
    ]);
    $this->actingAs($user);

    $component = Livewire::test(CreateLocationCountingLookups::class, ['location' => $location]);

    expect((float) $component->get('nelm'))->toEqualWithDelta($location->getNelm(0.3), 0.01)
        ->and($location->getNelm(0.3))->toEqualWithDelta(5.9, 0.001);

    $component->call('save');

    expect($location->fresh()->limitingMagnitude)->toEqualWithDelta(6.2, 0.01);
});

it('does not shift instrument values in inches on save', function () {
    $user = User::factory()->create(['showInches' => true]);
    $instrument = InstrumentFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'aperture_mm' => 200, 'focal_length_mm' => 1200,
    ]);
    $this->actingAs($user);

    Livewire::test(CreateInstrument::class, ['instrument' => $instrument])->call('save');

    expect($instrument->fresh()->aperture_mm)->toBe(200)
        ->and((float) $instrument->fresh()->focal_length_mm)->toBe(1200.0);
});

it('validates empty inch values instead of throwing', function () {
    $user = User::factory()->create(['showInches' => true]);
    $this->actingAs($user);

    Livewire::test(CreateInstrument::class)
        ->set('name', 'Dobson')
        ->set('aperture_mm', '')
        ->set('focal_length_mm', '')
        ->call('save')
        ->assertHasErrors(['aperture_mm'])
        ->assertSet('focal_length_mm', 0);
});

it('saves the other profile fields when the email changes', function () {
    Notification::fake();
    $user = User::factory()->create(['fstOffset' => 0]);

    (new UpdateUserProfileInformation)->update($user, [
        'name' => 'New Name',
        'email' => 'new@example.com',
        'country' => 'BE',
        'about' => 'About me',
        'fstOffset' => 0.5,
        'copyrightSelection' => 'Enter your own copyright text',
        'copyright' => 'Me',
        'current_password' => 'password',
    ]);

    $user->refresh();
    expect($user->name)->toBe('New Name')
        ->and($user->email)->toBe('new@example.com')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->country)->toBe('BE')
        ->and((float) $user->fstOffset)->toBe(0.5)
        ->and($user->copyright)->toBe('Me');
});

it('removes a user through the Jetstream action, including instrument sets', function () {
    $user = User::factory()->withPersonalTeam()->create();
    $set = InstrumentSet::factory()->create(['user_id' => $user->id]);
    $user->createToken('test');

    app(DeletesUsers::class)->delete($user);

    expect(User::find($user->id))->toBeNull()
        ->and(InstrumentSet::find($set->id))->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('team_user')->where('user_id', $user->id)->count())->toBe(0);
});

it('does not let a non-administrator remove users', function () {
    $victim = User::factory()->create();
    $this->actingAs(User::factory()->create());

    (new RemoveUserTable)->destroy($victim->id);

    expect(User::find($victim->id))->not->toBeNull();
});

it('takes the NELM of the observer (with the fstOffset) from the location of an observation', function () {
    $user = User::factory()->create(['fstOffset' => 0.3]);
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'limitingMagnitude' => 6.2, 'skyBackground' => -999,
    ]);
    $this->actingAs($user);

    $component = Livewire::test(ObservationConditions::class)
        ->call('onLocationSelected', $location->id);

    expect((float) $component->get('nelm'))->toEqualWithDelta(5.9, 0.001)
        // Converted back with the offset, this gives the SQM of the location
        ->and((float) $component->get('sqm'))->toEqualWithDelta($location->getSqm(), 0.01);
});

it('removes users with everything of their own, but not user 1, the administrator or staff', function () {
    $admin = $this->createUserAndAssignToTeam('Administrators');
    $otherAdmin = User::factory()->create();
    $otherAdmin->teams()->attach($this->getTeamFromString('Administrators'));
    $expert = User::factory()->create();
    $expert->teams()->attach($this->getTeamFromString('Database Experts'));
    $withSketch = User::factory()->create();
    DB::table('sketch_of_the_week')->insert(['observation_id' => 1, 'user_id' => $withSketch->id, 'date' => '2026-01-01']);
    $withLocation = User::factory()->create();
    LocationFactory::new()->create(['user_id' => $withLocation->id, 'observer' => $withLocation->username]);
    $withInstrument = User::factory()->create();
    $instrument = InstrumentFactory::new()->create(['user_id' => $withInstrument->id, 'observer' => $withInstrument->username]);
    $empty = User::factory()->create();
    InstrumentSet::factory()->create(['user_id' => $empty->id]);

    $this->actingAs($admin);
    $table = new RemoveUserTable;
    foreach ([$withSketch, $withLocation, $withInstrument, $empty, $admin, $otherAdmin, $expert] as $user) {
        $table->destroy($user->id);
    }

    expect(User::whereIn('id', [$withSketch->id, $withLocation->id, $withInstrument->id, $empty->id])->count())->toBe(0)
        ->and(User::whereIn('id', [$admin->id, $otherAdmin->id, $expert->id])->count())->toBe(3)
        ->and(DB::table('sketch_of_the_week')->count())->toBe(0)
        ->and(Location::where('user_id', $withLocation->id)->exists())->toBeFalse()
        ->and(Instrument::find($instrument->id))->toBeNull();
});

it('asks for the username before removing an observer with data', function () {
    $admin = $this->createUserAndAssignToTeam('Administrators');
    $withInstrument = User::factory()->create(['username' => 'deepsky_fan']);
    InstrumentFactory::new()->create(['user_id' => $withInstrument->id, 'observer' => $withInstrument->username]);
    $expert = User::factory()->create();
    $expert->teams()->attach($this->getTeamFromString('Database Experts'));

    $html = Livewire::actingAs($admin)->test(RemoveUserTable::class)->html();

    expect($html)->toContain('wire:confirm.prompt=')
        ->toContain('|deepsky_fan"')
        ->toContain('instruments: 1,')
        // Only the observer has a delete button: not the administrator
        // themselves, nor the database expert
        ->and(substr_count($html, '$dispatch(&#039;destroy&#039;'))->toBe(1);
});

it('shows a hidden location to everyone, but its coordinates only to the owner', function () {
    $owner = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $owner->id, 'observer' => $owner->username, 'hidden' => true,
    ]);
    $url = route('location.show', [$owner->slug, $location->slug]);
    $hidden = ['clearoutside.com', 'location-map', '>Latitude<'];

    $this->get($url)->assertOk()->assertSee($location->name)->assertDontSee($hidden, false);
    $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertDontSee($hidden, false);
    $this->actingAs($owner)->get($url)->assertOk()->assertSee($hidden, false);
});

it('shows the coordinates of a public location to everyone', function () {
    $owner = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $owner->id, 'observer' => $owner->username, 'hidden' => false,
    ]);

    $this->get(route('location.show', [$owner->slug, $location->slug]))
        ->assertOk()->assertSee(['clearoutside.com', 'location-map', '>Latitude<'], false);
});

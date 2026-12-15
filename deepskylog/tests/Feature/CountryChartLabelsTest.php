<?php

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Charts\CountriesChart;
use App\Models\Country;
use App\Models\User;
use Database\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\CreateLocationCountingLookups;

// The countries pie charts (observer page, /statistics) show a stored country
// that is not in the country list as its text, and ApexCharts writes the
// labels into its legend and tooltip as HTML. The location form sends the
// country as a hidden field, the profile the code of the country select.

const CCL_PAYLOAD = '<img src=x onerror=alert(1)>';

function cclObservationAt(User $user, string $country): void
{
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'country' => $country,
    ]);
    DB::table('observations')->insert([
        'observer_username' => $user->username, 'observed_on' => '2024-01-01', 'location_id' => $location->id,
        'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => 'M 31', 'target_name' => 'M 31',
        'has_drawing' => false, 'language' => 'en', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('leaves the characters that could make markup out of a chart label', function () {
    expect(Country::chartLabel(CCL_PAYLOAD.'Atlantis'))->toBe('img src=x onerror=alert(1) Atlantis')
        ->and(Country::chartLabel('&lt;b&gt;Yugoslavia'))->toBe('b Yugoslavia')
        ->and(Country::chartLabel("Côte d'Ivoire"))->toBe("Côte d'Ivoire")
        ->and(mb_strlen(Country::chartLabel(str_repeat('x', 200))))->toBe(60);
});

it('shows no markup of a stored country in the charts', function () {
    $user = User::factory()->create();
    cclObservationAt($user, CCL_PAYLOAD);
    cclObservationAt($user, 'Belgium');

    $chart = (new CountriesChart)->build($user)->toJsonEncodedString();
    expect($chart)->not->toContain('<img')
        ->and($chart)->toContain('Belgium');

    $this->get(route('statistics.index', ['country' => '']))
        ->assertOk()
        ->assertDontSee('<img src=x', false);
});

it('stores only a country DeepskyLog knows from the location form', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(CreateLocationCountingLookups::class)
        ->set('name', 'Dark site')
        ->set('latitude', 50.5)
        ->set('longitude', 4.5)
        ->set('elevation', 100)
        ->set('timezone', 'Europe/Brussels')
        ->set('country', CCL_PAYLOAD)
        ->call('save')
        ->assertHasNoErrors();
    expect(DB::table('locations')->where('name', 'Dark site')->value('country'))->toBe('Unknown');

    Livewire::test(CreateLocationCountingLookups::class)
        ->set('name', 'Other site')
        ->set('latitude', 50.5)
        ->set('longitude', 4.5)
        ->set('elevation', 100)
        ->set('timezone', 'Europe/Brussels')
        ->set('country', 'Czechia')
        ->call('save');
    expect(DB::table('locations')->where('name', 'Other site')->value('country'))->toBe(Country::canonicalName('Czechia'));
});

it('keeps the former country of a location that is edited', function () {
    $user = User::factory()->create();
    $location = LocationFactory::new()->create([
        'user_id' => $user->id, 'observer' => $user->username, 'latitude' => 44.8, 'longitude' => 20.5,
        'elevation' => 100, 'country' => 'Yugoslavia', 'timezone' => 'Europe/Belgrade',
    ]);
    $this->actingAs($user);

    Livewire::test(CreateLocationCountingLookups::class, ['location' => $location])->call('save');

    expect($location->fresh()->country)->toBe('Yugoslavia');
});

it('takes only a code of the country list as the country of residence', function () {
    $user = User::factory()->create(['email' => 'same@example.com']);
    $update = fn (string $country) => (new UpdateUserProfileInformation)->update($user, [
        'name' => $user->name, 'email' => 'same@example.com', 'country' => $country, 'about' => '',
        'fstOffset' => 0, 'copyrightSelection' => 'Enter your own copyright text', 'copyright' => 'Me',
    ]);

    expect(fn () => $update(CCL_PAYLOAD))->toThrow(ValidationException::class);

    // The country name of the old site, a code in lower case, none
    $update('Belgium');
    expect($user->fresh()->country)->toBe('BE');
    $update('nl');
    expect($user->fresh()->country)->toBe('NL');
    $update('');
    expect($user->fresh()->country)->toBe('');
});

<?php

use App\Models\Observation;
use App\Models\SuspectObservation;
use App\Models\User;
use App\Services\Observations\SuspectObservations;
use Illuminate\Support\Facades\DB;

// observations:delete-empty-duplicates (App\Console\Commands\DeleteEmptyDuplicates)
// and the "Wrong object?" links of /observations/suspect.

function duplicateObservation(User $user, string $description, array $attributes = []): Observation
{
    return Observation::create($attributes + [
        'observer_username' => $user->username, 'observer_user_id' => $user->id,
        'observed_on' => '2021-04-21', 'observed_time' => '21:00:00', 'description' => $description,
        'target_type' => 'deepsky', 'target_table' => 'objects', 'target_key' => 'NGC 4889', 'target_name' => 'NGC 4889',
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('deletes the empty duplicate and keeps the one with the description', function () {
    $empty = duplicateObservation($this->user, '');
    DB::table('deepsky_observation_details')->insert(['observation_id' => $empty->id, 'visibility' => 0, 'stellar' => -1]);
    $full = duplicateObservation($this->user, 'Easy at 124x');
    $single = duplicateObservation($this->user, '', ['observed_time' => '22:00:00']);
    $other = User::factory()->create();
    $others = [duplicateObservation($other, ''), duplicateObservation($other, 'Seen')];

    $this->artisan('observations:delete-empty-duplicates', ['username' => $this->user->username])->assertSuccessful();
    expect(Observation::count())->toBe(5);

    $this->artisan('observations:delete-empty-duplicates', ['username' => $this->user->username, '--date' => '2021-04-20', '--apply' => true])->assertSuccessful();
    expect(Observation::count())->toBe(5);

    $this->artisan('observations:delete-empty-duplicates', ['username' => $this->user->username, '--date' => '2021-04-21', '--apply' => true])->assertSuccessful();
    expect(Observation::orderBy('id')->pluck('id')->all())->toBe([$full->id, $single->id, $others[0]->id, $others[1]->id]);
});

it('keeps an empty duplicate that holds something of its own', function (string $what) {
    $empty = duplicateObservation($this->user, '', $what === 'seeing' ? ['seeing' => 2] : []);
    duplicateObservation($this->user, $what === 'both empty' ? '<p>&nbsp;</p>' : 'Seen');
    if ($what === 'details') {
        DB::table('deepsky_observation_details')->insert(['observation_id' => $empty->id, 'visibility' => 3]);
    } elseif ($what === 'drawing') {
        DB::table('observations')->where('id', $empty->id)->update(['has_drawing' => 1]);
    } elseif ($what === 'reference') {
        duplicateObservation($this->user, 'Seen too', ['target_key' => 'NGC 4874', 'target_name' => 'NGC 4874', 'seen_with_observation_id' => $empty->id]);
    }

    $this->artisan('observations:delete-empty-duplicates', ['username' => $this->user->username, '--apply' => true])->assertSuccessful();

    expect(Observation::whereKey($empty->id)->exists())->toBeTrue();
})->with(['seeing', 'details', 'drawing', 'reference', 'both empty']);

it('refuses an unknown observer or a wrong date', function () {
    $this->artisan('observations:delete-empty-duplicates', ['username' => 'nobody'])->assertFailed();
    $this->artisan('observations:delete-empty-duplicates', ['username' => $this->user->username, '--date' => '21/4/2021'])->assertFailed();
});

it('links both observations of a duplicate to the form that changes the object', function () {
    $first = duplicateObservation($this->user, 'Seen');
    $second = duplicateObservation($this->user, 'Seen again');
    (new SuspectObservations())->checkDuplicates();
    expect(SuspectObservation::count())->toBe(1);

    $this->actingAs($this->user)->get(route('observations.suspect'))
        ->assertOk()
        ->assertSee('Wrong object?')
        ->assertSee($first->detailUrl() . '/edit?change_object=1', false)
        ->assertSee($second->detailUrl() . '/edit?change_object=1', false);
});

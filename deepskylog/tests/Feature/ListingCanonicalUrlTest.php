<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

// A listing reached with a parameter that changes nothing is sent to the URL
// without it, and its links carry none (ListingPagination::canonicalRedirect()):
// crawlers walked every listing in all combinations of sort and view
// (December 2026).

function canonicalUrlM65(): void
{
    DB::table('objects')->insert([
        'name' => 'M 65', 'slug' => 'm-65', 'type' => 'GALXY', 'con' => 'LEO', 'ra' => 11.3155, 'decl' => 13.0922,
        'mag' => 9.3, 'subr' => 12.4, 'pa' => 174, 'urano' => 0, 'urano_new' => 0, 'sky' => 0, 'millenium' => '',
        'diam1' => 600.0, 'diam2' => 180.0, 'datasource' => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '',
        'psa' => '', 'torresB' => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP' => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0', 'DeepskyHunter' => '0',
        'Interstellarum' => '0', 'timestamp' => now(),
    ]);
}

it('drops a sort the object listings do not have', function (string $path, string $kept) {
    canonicalUrlM65();

    $this->get("$path?sort=id&view=list&deepsky=2")->assertRedirect("$path?$kept")->assertStatus(301);
})->with([
    ['/observations/object/m-65', 'view=list&deepsky=2'],
    ['/observations/m-65', 'view=list&deepsky=2'],
    ['/observations/drawings/m-65', 'deepsky=2'],
]);

it('drops a view the drawings and comet listings do not have', function () {
    $this->get('/observations/drawings/m-65?view=list')->assertRedirect('/observations/drawings/m-65');
    $this->get('/cometobservations?view=list&sort=id')->assertRedirect('/cometobservations');
});

it('drops the default sort and a guest\'s view=cards', function () {
    $observer = User::factory()->create();

    $this->get('/observations?sort=observed&view=cards&obs_type=deepsky')->assertRedirect('/observations?obs_type=deepsky');
    $this->get("/observations/{$observer->slug}?sort=observed")->assertRedirect("/observations/{$observer->slug}");
    $this->get('/observations/object/m-65?view=cards')->assertRedirect('/observations/object/m-65');
    $this->get('/observations?sort=whatever')->assertRedirect('/observations');
});

it('keeps the parameters that change the listing', function () {
    $observer = User::factory()->create();

    $this->get('/observations?sort=id&view=list')->assertOk();
    $this->get("/observations/{$observer->slug}?sort=id")->assertOk();
    $this->actingAs($observer)->get('/observations?view=cards')->assertOk();
});

it('links a guest to the canonical listings and shows sorting only where it works', function () {
    $observer = User::factory()->create();

    $this->get('/observations')
        ->assertOk()
        ->assertSee('Sort: ID')
        ->assertSee('/observations?sort=id', false)
        ->assertSee('/observations?view=list', false)
        ->assertDontSee('sort=observed', false)
        ->assertDontSee('view=cards', false);

    $this->get("/observations/{$observer->slug}")->assertOk()->assertSee('Sort: ID');
});

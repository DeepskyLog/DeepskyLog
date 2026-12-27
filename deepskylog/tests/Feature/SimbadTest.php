<?php

use App\Services\Simbad;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const SIMBAD_VOTABLE = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<VOTABLE version="1.2" xmlns="http://www.ivoa.net/xml/VOTable/v1.2"><RESOURCE><TABLE>
<FIELD name="MAIN_ID" datatype="char"/><FIELD name="RA_d" datatype="double"/><FIELD name="DEC_d" datatype="double"/><FIELD name="FLUX_V" datatype="float"/>
<DATA><TABLEDATA><TR><TD>ESO 245-9</TD><TD>27.45</TD><TD>-44.5</TD><TD>12.2</TD></TR></TABLEDATA></DATA>
</TABLE></RESOURCE></VOTABLE>
XML;

beforeEach(function () {
    config(['services.simbad.urls' => ['https://one.test/simbad', 'https://two.test/simbad', 'https://three.test/simbad']]);
    DB::table('deepskytypes')->insertOrIgnore(['code' => 'GALXY', 'name' => 'Galaxy']);
    DB::table('objects')->insert([
        'name' => 'ESO 245-9', 'slug' => 'eso-245-9', 'type' => 'GALXY', 'con' => 'PHE', 'ra' => 1.83, 'decl' => -44.5,
        'mag' => 12.2, 'subr' => 99.9, 'pa' => 999, 'urano' => 0, 'urano_new' => 0, 'sky' => 0, 'millenium' => '',
        'diam1' => 60.0, 'diam2' => 60.0, 'datasource' => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '',
        'psa' => '', 'torresB' => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP' => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0', 'DeepskyHunter' => '0',
        'Interstellarum' => '0', 'timestamp' => now(),
    ]);
});

it('takes the data from a mirror when SIMBAD is down', function () {
    Http::fake([
        'one.test/*' => Http::response('<!doctype html><html></html>', 404),
        'two.test/*' => fn () => throw new ConnectionException('timed out'),
        'three.test/*' => Http::response(SIMBAD_VOTABLE),
    ]);

    $this->actingAs($this->createUserAndAssignToTeam('Administrators'))
        ->getJson(route('api.objects.simbad-data', ['slug' => 'eso-245-9']))
        ->assertOk()
        ->assertJson(['success' => true, 'data' => ['ra' => 27.45, 'decl' => -44.5, 'mag' => 12.2]]);

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://three.test/simbad/sim-id?')
        && $request['Ident'] === 'ESO 245-9' && $request['output.format'] === 'votable');
});

it('does not ask the mirrors when SIMBAD answers', function () {
    Http::fake(['*' => Http::response(SIMBAD_VOTABLE)]);

    expect(Simbad::votable('ESO 245-9'))->toBe(SIMBAD_VOTABLE);
    Http::assertSentCount(1);
});

it('says that SIMBAD is not available when no server answers with a table', function () {
    Http::fake([
        'one.test/*' => Http::response('<html>Page unavailable</html>'),
        '*' => Http::response('', 503),
    ]);
    $this->actingAs($this->createUserAndAssignToTeam('Administrators'));

    foreach ([route('api.objects.simbad-data', ['slug' => 'eso-245-9']), route('api.objects.simbad-lookup', ['name' => 'M 31'])] as $url) {
        $this->getJson($url)->assertStatus(503)->assertJson(['error' => Simbad::unavailableMessage()]);
    }
});

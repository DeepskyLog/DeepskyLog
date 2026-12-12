<?php

use App\Models\ObservingList;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/*
 * The "Import objects" form of an observing list page
 * (POST /observing-list/{list}/import, ObservingListFileImportService):
 * deep-sky objects, comets, planets and lunar features in every format the
 * form accepts (.txt, .argo, .skylist, .apd, Stellarium .sol/.ol/.json, .csv,
 * OAL .xml), and the OAL (#114) and Stellarium exports of a list, which the
 * import reads back.
 */

function olfiIndex(string $name, string $table, string $pk, string $type): void
{
    DB::table('search_index')->insert([
        'name' => $name, 'name_normalized' => mb_strtolower($name), 'source_table' => $table,
        'source_pk' => $pk, 'display_name' => $name, 'source_type' => $type,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function olfiDeepsky(string $name, array $aliases = [], string $type = 'GALXY'): void
{
    $slug = str($name)->slug()->toString();
    DB::table('objects')->insert([
        'name' => $name, 'slug' => $slug, 'type' => $type, 'con' => 'AND', 'ra' => 0.71, 'decl' => 41.27,
        'mag' => 3.4, 'subr' => 13.5, 'pa' => 35, 'urano' => 0, 'urano_new' => 0, 'sky' => 0, 'millenium' => '',
        'diam1' => 10000.0, 'diam2' => 3000.0, 'datasource' => null, 'taki' => '', 'SBObj' => 0.0, 'description' => '',
        'psa' => '', 'torresB' => '', 'torresBC' => '', 'torresC' => '', 'milleniumbase' => '0', 'DSLDL' => '0',
        'DSLDP' => '0', 'DSLLL' => '0', 'DSLLP' => '0', 'DSLOL' => '0', 'DSLOP' => '0', 'DeepskyHunter' => '0',
        'Interstellarum' => '0', 'timestamp' => now(),
    ]);
    olfiIndex($name, 'objects', $slug, $type);
    foreach ($aliases as $alias) {
        olfiIndex($alias, 'objects', $slug, 'alias');
    }
}

/**
 * The search_index rows `search:reindex` writes for the other targets: the
 * resolver only looks at those, not at the source tables themselves.
 */
function olfiCatalogue(): void
{
    olfiDeepsky('M 31', ['NGC 224', 'Andromeda Galaxy']);
    olfiDeepsky('NGC 7000', ['North America Nebula'], 'EMINB');
    olfiDeepsky('NGC 1275');
    olfiDeepsky('B 33', ['Horsehead Nebula'], 'DRKNB');
    olfiDeepsky('Sh 2-91', [], 'SNREM');

    foreach (['1P/Halley', '12P/Pons-Brooks', 'C/2020 F3 (NEOWISE)', 'C/2023 A3 (Tsuchinshan-ATLAS)'] as $i => $comet) {
        olfiIndex($comet, 'cometobjects', (string) ($i + 1), 'comet');
    }
    foreach (['Mercury', 'Mars', 'Jupiter', 'Saturn', 'Neptune'] as $i => $planet) {
        olfiIndex($planet, 'planets', (string) ($i + 1), 'planet');
    }
    foreach (['Copernicus' => 'crater', 'Tycho' => 'crater', 'Mare Imbrium' => 'mare', 'Montes Apenninus' => 'mountain range', 'Rupes Recta' => 'scarp'] as $i => $type) {
        olfiIndex($i, 'lunar_features', (string) crc32($i), $type);
    }
}

function olfiList(User $owner): ObservingList
{
    return ObservingList::create(['owner_user_id' => $owner->id, 'name' => 'Test list', 'public' => true]);
}

function olfiItems(ObservingList $list): array
{
    return $list->items()->pluck('object_name')->sort()->values()->all();
}

/** A temporary file, removed when the test run ends. */
function olfiTempFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'apd');
    register_shutdown_function(fn () => @unlink($path));

    return $path;
}

/**
 * An AstroPlanner .apd file: an SQLite database with an Objects table.
 */
function olfiApd(array $names): UploadedFile
{
    $path = olfiTempFile();
    $db = new PDO('sqlite:' . $path);
    $db->exec('CREATE TABLE Objects (ID INTEGER PRIMARY KEY, Name TEXT, RA REAL, Dec REAL, Type TEXT)');
    $insert = $db->prepare('INSERT INTO Objects (Name, RA, Dec, Type) VALUES (?, 0, 0, ?)');
    foreach ($names as $name) {
        $insert->execute([$name, 'Galaxy']);
    }
    $db = null;

    return new UploadedFile($path, 'list.apd', null, null, true);
}

function olfiImport($test, User $owner, ObservingList $list, UploadedFile $file)
{
    return $test->actingAs($owner)->post(route('observing-list.import', $list), ['file' => $file]);
}

/** Every kind of target, with the name it must be stored under. */
const OLFI_EXPECTED = [
    '1P/Halley', '12P/Pons-Brooks', 'C/2020 F3 (NEOWISE)', 'C/2023 A3 (Tsuchinshan-ATLAS)',
    'Copernicus', 'Jupiter', 'M 31', 'Mare Imbrium', 'Mars', 'Montes Apenninus',
    'NGC 1275', 'NGC 7000', 'Saturn', 'Sh 2-91', 'Tycho',
];

beforeEach(function () {
    olfiCatalogue();
    $this->owner = User::factory()->create();
    $this->list = olfiList($this->owner);
});

it('imports every kind of object from a plain text file', function () {
    $content = implode("\n", [
        'M 31', 'NGC 7000', 'NGC 1275', 'Sh 2-91',
        '1P/Halley', '12P/Pons-Brooks', 'C/2020 F3 (NEOWISE)', 'C/2023 A3 (Tsuchinshan-ATLAS)',
        'Mars', 'Jupiter', 'Saturn',
        'Copernicus', 'Tycho', 'Mare Imbrium', 'Montes Apenninus',
    ]) . "\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('success', '15 object(s) imported, 0 skipped.');

    $sorted = OLFI_EXPECTED;
    sort($sorted);
    expect(olfiItems($this->list))->toBe($sorted);
    expect($this->list->items()->where('added_by_user_id', $this->owner->id)->where('source_mode', 'manual')->count())->toBe(15);
});

it('imports a text file with Windows line endings, blank lines and stray whitespace', function () {
    $content = "  M31  \r\n\r\nC/2020 F3 (NEOWISE)\r\n\tJupiter\r\nMare   Imbrium\r\n\r\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('success', '4 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['C/2020 F3 (NEOWISE)', 'Jupiter', 'M 31', 'Mare Imbrium']);
});

it('imports an Argo Navis file as DeepskyLog exports it', function () {
    $content = implode("\n", [
        'DSL M 31|00:42:44|+41:16:09|GALAXY|3.4|190.0\'x60.0\' @ 35;CR 1.20;56x',
        'DSL NGC 7000|20:58:48|+44:19:59|NEBULA|4|120.0\'x100.0\';CR -',
        'DSL 1P/Halley|||USER||CR -',
        'DSL C/2023 A3 (Tsuchinshan-ATLAS)|||USER||CR -',
        'DSL Saturn|||USER||CR -',
        'DSL Neptune|||USER||CR -',
        'DSL Copernicus|||USER||CR -',
        'DSL Rupes Recta|||USER||CR -',
    ]) . "\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.argo', $content))
        ->assertSessionHas('success', '8 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe([
        '1P/Halley', 'C/2023 A3 (Tsuchinshan-ATLAS)', 'Copernicus', 'M 31', 'NGC 7000', 'Neptune', 'Rupes Recta', 'Saturn',
    ]);
});

it('imports an Argo Navis file written by Argo Navis itself, with its own catalogue spellings', function () {
    // Argo Navis writes "N1275" and "Barnard 33", without the "DSL " prefix.
    $content = "N1275|03:19:48|+41:30:42|GALAXY|11.9||\nBarnard 33|05:40:59|-02:27:30|DARK||6'x4'|\nM31|00:42:44|+41:16:09|GALAXY|3.4||\nJUPITER|||USER|||\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.argo', $content))
        ->assertSessionHas('success', '4 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['B 33', 'Jupiter', 'M 31', 'NGC 1275']);
});

it('imports a SkySafari observing list', function () {
    $blocks = [];
    foreach (['M 31' => '4,-1,-1', 'Sh2-091' => '4,-1,-1', 'Horsehead Nebula' => '4,-1,-1', '12P/Pons-Brooks' => '1,-1,-1',
        'C/2020 F3 (NEOWISE)' => '1,-1,-1', 'Mercury' => '1,-1,-1', 'Mars' => '1,-1,-1', 'Tycho' => '1,-1,-1',
        'Montes Apenninus' => '1,-1,-1'] as $name => $id) {
        $blocks[] = "SkyObject=BeginObject\n   ObjectID={$id}\n   CatalogNumber={$name}\nEndObject=SkyObject";
    }
    $content = "SkySafariObservingListVersion=3.0\n" . implode("\n\n", $blocks) . "\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.skylist', $content))
        ->assertSessionHas('success', '9 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe([
        '12P/Pons-Brooks', 'B 33', 'C/2020 F3 (NEOWISE)', 'M 31', 'Mars', 'Mercury', 'Montes Apenninus', 'Sh 2-91', 'Tycho',
    ]);
});

it('imports an AstroPlanner file', function () {
    $file = olfiApd(['NGC 224', 'North America Nebula', '1P/Halley', 'C/2023 A3 (Tsuchinshan-ATLAS)', 'Jupiter', 'Saturn', 'Copernicus', 'Rupes Recta']);

    olfiImport($this, $this->owner, $this->list, $file)
        ->assertSessionHas('success', '8 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe([
        '1P/Halley', 'C/2023 A3 (Tsuchinshan-ATLAS)', 'Copernicus', 'Jupiter', 'M 31', 'NGC 7000', 'Rupes Recta', 'Saturn',
    ]);
});

it('imports a CSV file on its first column, with quoted names containing commas', function () {
    $content = implode("\n", [
        '"M 31",Andromeda,GALXY',
        'NGC7000,North America,EMINB',
        '"C/2023 A3 (Tsuchinshan-ATLAS)",comet,',
        '12P/Pons-Brooks,comet,',
        'Mercury,planet,',
        'Saturn,planet,',
        '"Mare Imbrium","Sea of Showers, the",mare',
        'Tycho,crater,',
    ]) . "\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.csv', $content))
        ->assertSessionHas('success', '8 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe([
        '12P/Pons-Brooks', 'C/2023 A3 (Tsuchinshan-ATLAS)', 'M 31', 'Mare Imbrium', 'Mercury', 'NGC 7000', 'Saturn', 'Tycho',
    ]);
});

it('ignores the byte order mark of a UTF-8 file', function (string $filename, string $content) {
    // Excel ("CSV UTF-8") and Notepad start the file with one.
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent($filename, "\xEF\xBB\xBF" . $content))
        ->assertSessionHas('success', '2 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['M 31', 'Mars']);
})->with([
    'txt' => ['list.txt', "M 31\nMars\n"],
    'csv' => ['list.csv', "M 31,galaxy\nMars,planet\n"],
    'argo' => ['list.argo', "DSL M 31|||GALAXY||\nDSL Mars|||USER||\n"],
    'skylist' => ['list.skylist', "SkySafariObservingListVersion=3.0\nSkyObject=BeginObject\n   CatalogNumber=M 31\nEndObject=SkyObject\n\nSkyObject=BeginObject\n   CatalogNumber=Mars\nEndObject=SkyObject\n"],
]);

/** An OAL document with only targets, as Eye&Telescope exports a plan. */
function olfiOal(string $targets, bool $defaultNamespace = false): string
{
    $root = $defaultNamespace
        ? '<observations xmlns="http://groups.google.com/group/openastronomylog" version="2.1">'
        : '<oal:observations xmlns:oal="http://groups.google.com/group/openastronomylog" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="2.1">';
    $end = $defaultNamespace ? '</observations>' : '</oal:observations>';

    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $root
        . '<observers/><sites/><sessions/><targets>' . $targets . '</targets>'
        . '<scopes/><eyepieces/><lenses/><filters/><imagers/>' . $end . "\n";
}

it('imports the targets of an OAL file, by an alias when DeepskyLog does not know the name', function () {
    $content = olfiOal(
        '<target id="t1" xsi:type="oal:deepSkyGX"><datasource>E&amp;T</datasource><name>M31</name></target>'
        . '<target id="t2" xsi:type="oal:deepSkyGN"><name>NGC7000</name></target>'
        . '<target id="t3" xsi:type="oal:deepSkyDN"><name>Pferdekopfnebel</name><alias>Barnard 33</alias></target>'
        . '<target id="t4" xsi:type="oal:CometTargetType"><name>1P/Halley</name></target>'
        . '<target id="t5" xsi:type="oal:PlanetTargetType"><name>Jupiter</name></target>'
        . '<target id="t6"><alias>Kopernikus</alias><name>Copernicus</name></target>'
        . '<target id="t7" xsi:type="oal:deepSkyGX"><name>Not an object</name><alias>Nor this</alias></target>'
    );

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('plan.xml', $content))
        ->assertSessionHas('warning', fn ($message) => str_starts_with($message, '6 object(s) imported, 1 skipped.')
            && str_contains($message, 'Unknown objects: Not an object'));

    expect(olfiItems($this->list))->toBe(['1P/Halley', 'B 33', 'Copernicus', 'Jupiter', 'M 31', 'NGC 7000']);
});

it('imports an OAL file with its sections in the default namespace, and with the .oal extension', function () {
    $content = olfiOal('<target id="a"><name>NGC 1275</name></target><target id="b"><name>Saturn</name></target>', true);

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('plan.oal', "\xEF\xBB\xBF" . $content))
        ->assertSessionHas('success', '2 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['NGC 1275', 'Saturn']);
});

it('imports only the targets of an OAL logbook with observations', function () {
    $content = str_replace('<imagers/>', '<imagers/><observation id="o1"><observer>x</observer><target>t1</target>'
        . '<begin>2024-01-01T20:00:00Z</begin><result><description>Nice</description></result></observation>',
        olfiOal('<target id="t1"><name>M 31</name></target>'));

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('logbook.xml', $content))
        ->assertSessionHas('success', '1 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['M 31'])
        ->and(DB::table('observations')->count())->toBe(0);
});

it('reports an XML file that is not well-formed or not OAL', function (string $content, string $error) {
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.xml', $content))
        ->assertSessionHas('warning', fn ($message) => str_contains($message, $error));

    expect($this->list->items()->count())->toBe(0);
})->with([
    'broken' => ['<observations><targets><target><name>M 31</name></targets>', 'Not a valid OAL file'],
    'other XML' => ['<objects><object><name>M 31</name></object></objects>', 'Not an OAL file'],
]);

it('exports a list as a valid OAL file that imports into the same list', function () {
    foreach (['M 31', 'NGC 7000', 'B 33', '1P/Halley', 'Jupiter', 'Copernicus'] as $name) {
        $this->list->items()->create(['object_name' => $name, 'source_mode' => 'manual', 'added_by_user_id' => $this->owner->id]);
    }

    $response = $this->actingAs($this->owner)->get(route('observing-list.export.oal', $this->list))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="Test_list.xml"');
    $content = $response->getContent();

    expect(app(\App\Services\Import\OalSchemaValidator::class)->validate($content))->toBe([]);

    $xml = simplexml_load_string($content);
    $targets = collect($xml->xpath('//target'))->keyBy(fn ($target) => (string) $target->name);
    expect($targets->keys()->sort()->values()->all())->toBe(['1P/Halley', 'B 33', 'Copernicus', 'Jupiter', 'M 31', 'NGC 7000'])
        ->and($xml->xpath('//observation'))->toBe([]);

    $m31 = $targets['M 31'];
    expect((string) $m31->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'])->toBe('oal:deepSkyGX')
        ->and((float) $m31->position->ra)->toEqualWithDelta(0.71 * 15, 1e-6)
        ->and((float) $m31->position->dec)->toEqualWithDelta(41.27, 1e-6)
        ->and((string) $m31->constellation)->toBe('AND')
        ->and((float) $m31->largeDiameter)->toBe(10000.0)
        ->and((int) $m31->pa)->toBe(35)
        ->and((string) $targets['1P/Halley']->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'])->toBe('oal:CometTargetType')
        ->and((string) $targets['Jupiter']->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'])->toBe('oal:PlanetTargetType');

    $copy = ObservingList::create(['owner_user_id' => $this->owner->id, 'name' => 'Copy', 'public' => true]);
    olfiImport($this, $this->owner, $copy, UploadedFile::fake()->createWithContent('Test_list.xml', $content))
        ->assertSessionHas('success', '6 object(s) imported, 0 skipped.');

    expect(olfiItems($copy))->toBe(olfiItems($this->list));
});

/** A Stellarium observing list file with these objects, as its Observing list dialog writes it. */
function olfiStellarium(array $objects): string
{
    return json_encode([
        'defaultListOlud' => '',
        'observingLists' => [
            '{0b5c8f0e-4a8e-4a37-9d6f-2f3f6f1b2c11}' => [
                'name' => 'Autumn', 'description' => '', 'sorting' => '',
                'creation date' => '2026-10-01 21:00:00', 'last edit' => '2026-10-01 21:00:00',
                'objects' => array_map(fn (array $object) => $object + [
                    'designation' => '', 'name' => '', 'nameI18n' => '', 'type' => 'Nebula', 'objtype' => '',
                    'ra' => '', 'dec' => '', 'magnitude' => '', 'constellation' => '', 'jd' => 0,
                    'location' => '', 'landscapeID' => '', 'fov' => 0, 'isVisibleMarker' => false,
                ], $objects),
            ],
        ],
        'shortName' => 'Observing list for Stellarium',
        'version' => '2.1',
    ]);
}

it('imports a Stellarium observing list, by a name when DeepskyLog does not know the designation', function () {
    $content = olfiStellarium([
        ['designation' => 'NGC 224', 'name' => 'Andromeda Galaxy', 'ra' => '0h42m44.3s', 'dec' => "+41°16'09\""],
        ['designation' => 'LDN 1630', 'name' => 'Horsehead Nebula', 'nameI18n' => 'Paardenkopnevel'],
        ['designation' => 'C/2020 F3 (NEOWISE)', 'type' => 'Planet'],
        ['designation' => 'Mars', 'name' => 'Mars', 'nameI18n' => 'Mars', 'type' => 'Planet'],
        ['designation' => 'Saturn', 'type' => 'Planet'],
    ]);

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('observingList_Autumn.sol', $content))
        ->assertSessionHas('success', '5 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['B 33', 'C/2020 F3 (NEOWISE)', 'M 31', 'Mars', 'Saturn']);
});

it('imports every list of a Stellarium .ol file and the legacy bookmarks file', function () {
    $all = json_decode(olfiStellarium([['designation' => 'M 31']]), true);
    $all['observingLists']['{9d1c3a52-1111-4bbb-8ccc-000000000002}'] = ['name' => 'Planets', 'objects' => [['designation' => 'Jupiter', 'type' => 'Planet']]];

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('observingList.ol', json_encode($all)))
        ->assertSessionHas('success', '2 object(s) imported, 0 skipped.');

    $bookmarks = ['bookmarks' => ['{c2a1}' => ['name' => 'NGC 7000', 'nameI18n' => 'North America Nebula'], '{c2a2}' => ['name' => 'Tycho']]];
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('bookmarks.json', json_encode($bookmarks)))
        ->assertSessionHas('success', '2 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe(['Jupiter', 'M 31', 'NGC 7000', 'Tycho']);
});

it('reports a JSON file that is not a Stellarium observing list', function (string $content) {
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.json', $content))
        ->assertSessionHas('warning', fn ($message) => str_contains($message, 'Not a Stellarium observing list'));

    expect($this->list->items()->count())->toBe(0);
})->with([
    'broken' => ['{"observingLists": {'],
    'other JSON' => ['{"objects": ["M 31"]}'],
]);

it('exports a list as a Stellarium observing list that imports into the same list', function () {
    foreach (['M 31', 'NGC 7000', 'B 33', '1P/Halley', 'Jupiter', 'Copernicus'] as $name) {
        $this->list->items()->create(['object_name' => $name, 'source_mode' => 'manual', 'added_by_user_id' => $this->owner->id]);
    }
    $this->list->update(['description' => '<p>Autumn &amp; winter</p>']);

    $response = $this->actingAs($this->owner)->get(route('observing-list.export.stellarium', $this->list))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertDownload('Test_list.sol');
    $content = $response->streamedContent();
    $data = json_decode($content, true);

    expect($data['shortName'])->toBe('Observing list for Stellarium')
        ->and($data['version'])->toBe('2.1')
        ->and($data['defaultListOlud'])->toBe('')
        ->and($data['observingLists'])->toHaveCount(1)
        ->and(array_key_first($data['observingLists']))->toMatch('/^\{[0-9a-f-]{36}\}$/');

    $exported = array_values($data['observingLists'])[0];
    expect($exported['name'])->toBe('Test list')
        ->and($exported['description'])->toBe('Autumn & winter');

    $objects = collect($exported['objects'])->keyBy('designation');
    expect($objects->keys()->sort()->values()->all())->toBe(['1P/Halley', 'B 33', 'Copernicus', 'Jupiter', 'M 31', 'NGC 7000'])
        ->and($objects['M 31'])->toMatchArray([
            'type' => 'Nebula', 'ra' => '0h42m36.0s', 'dec' => "+41°16'12\"", 'magnitude' => '3.40', 'constellation' => 'And',
        ])
        ->and($objects['Jupiter'])->toMatchArray(['type' => 'Planet', 'ra' => '', 'dec' => ''])
        ->and($objects['1P/Halley']['type'])->toBe('Planet');

    $copy = ObservingList::create(['owner_user_id' => $this->owner->id, 'name' => 'Copy', 'public' => true]);
    olfiImport($this, $this->owner, $copy, UploadedFile::fake()->createWithContent('Test_list.sol', $content))
        ->assertSessionHas('success', '6 object(s) imported, 0 skipped.');

    expect(olfiItems($copy))->toBe(olfiItems($this->list));
});

it('exports a list in the native format of the PiFinder', function () {
    olfiDeepsky('STF 2382', [], 'DS');
    $notes = ['NGC 7000' => '<p>Use the &quot;UHC&quot;</p>', 'M 31' => 'With M 32 and M 110'];
    foreach (['NGC 7000', 'M 31', 'B 33', 'STF 2382', '1P/Halley', 'Jupiter', 'Copernicus'] as $i => $name) {
        $this->list->items()->create([
            'object_name' => $name, 'source_mode' => 'manual', 'added_by_user_id' => $this->owner->id,
            'sort_order' => $i, 'item_description' => $notes[$name] ?? null,
        ]);
    }

    $response = $this->actingAs($this->owner)->get(route('observing-list.export.pifinder', $this->list))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertDownload('Test_list.pifinder');
    $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($data['version'])->toBe(1)
        ->and($data['name'])->toBe('Test list')
        ->and($data['epoch'])->toBe('J2000');

    // In the order of the list, without the lunar feature the PiFinder cannot find.
    $objects = $data['objects'];
    expect(array_column($objects, 'name'))->toBe(['NGC 7000', 'M 31', 'B 33', 'STF 2382', '1P/Halley', 'Jupiter']);

    // Every entry a coordinate entry with the fields the PiFinder's reader requires.
    foreach ($objects as $object) {
        expect($object)->not->toHaveKey('catalog_code')
            ->and($object)->toHaveKeys(['name', 'obj_type', 'ra', 'dec']);
    }

    expect($objects[1])->toBe([
        'name' => 'M 31', 'obj_type' => 'Gx', 'ra' => 10.65, 'dec' => 41.27, 'mag' => 3.4,
        'extents' => ['shape' => [10000.0, 3000.0], 'position_angle' => 35.0],
        'notes' => 'With M 32 and M 110',
    ])
        ->and($objects[0]['obj_type'])->toBe('Nb')
        ->and($objects[0]['notes'])->toBe('Use the "UHC"')
        ->and($objects[2]['obj_type'])->toBe('DN')
        // A double star's diam1 is its separation, not a size.
        ->and($objects[3]['obj_type'])->toBe('D*')
        ->and($objects[3])->not->toHaveKey('extents')
        ->and($objects[4])->toBe(['name' => '1P/Halley', 'obj_type' => 'CM', 'ra' => 0.0, 'dec' => 0.0])
        ->and($objects[5])->toBe(['name' => 'Jupiter', 'obj_type' => 'Pla', 'ra' => 0.0, 'dec' => 0.0]);
});

/** Items of the test list, some with a planned moment (UTC), in a list planned for a night in Brussels. */
function olfiPlannedItems($test, array $items): void
{
    $test->list->update(['planned_night' => '2026-12-12', 'planned_timezone' => 'Europe/Brussels']);
    $i = 0;
    foreach ($items as $name => $at) {
        $test->list->items()->create([
            'object_name' => $name, 'source_mode' => 'manual', 'added_by_user_id' => $test->owner->id,
            'sort_order' => $i++, 'planned_at' => $at, 'item_description' => $name === 'B 33' ? 'Use the H-beta' : null,
        ]);
    }
}

it('exports only the objects with a time of a planned list when asked, in time order', function () {
    olfiPlannedItems($this, ['NGC 7000' => '2026-12-12 20:15:00', 'M 31' => null, 'B 33' => '2026-12-12 19:30:00', 'Jupiter' => null]);

    $all = $this->actingAs($this->owner)->get(route('observing-list.export.pifinder', $this->list))->assertOk();
    $objects = json_decode($all->streamedContent(), true, 512, JSON_THROW_ON_ERROR)['objects'];
    // The objects with a time first, in time order, the time at the start of the notes.
    expect(array_column($objects, 'name'))->toBe(['B 33', 'NGC 7000', 'M 31', 'Jupiter'])
        ->and($objects[0]['notes'])->toBe('20:30 – Use the H-beta')
        ->and($objects[1]['notes'])->toBe('21:15')
        ->and($objects[2])->not->toHaveKey('notes');

    $timed = $this->get(route('observing-list.export.pifinder', [$this->list, 'timed' => 1]))->assertOk();
    expect(array_column(json_decode($timed->streamedContent(), true, 512, JSON_THROW_ON_ERROR)['objects'], 'name'))
        ->toBe(['B 33', 'NGC 7000']);

    // The other exports too.
    $names = $this->get(route('observing-list.export.stxt', [$this->list, 'timed' => 1]))->assertOk();
    expect($names->streamedContent())->toBe("B 33\nNGC 7000\n");
});

it('ignores the option to export only the objects with a time for a list without times', function () {
    foreach (['NGC 7000', 'M 31'] as $i => $name) {
        $this->list->items()->create([
            'object_name' => $name, 'source_mode' => 'manual', 'added_by_user_id' => $this->owner->id, 'sort_order' => $i,
        ]);
    }

    $response = $this->actingAs($this->owner)->get(route('observing-list.export.stxt', [$this->list, 'timed' => 1]))->assertOk();
    expect(collect(explode("\n", trim($response->streamedContent())))->sort()->values()->all())->toBe(['M 31', 'NGC 7000']);
});

it('offers the option to export only the objects with a time on the page of a planned list', function () {
    $this->actingAs($this->owner)->get(route('observing-list.show', $this->list))->assertOk()
        ->assertDontSee('Only the objects with a time');

    olfiPlannedItems($this, ['NGC 7000' => '2026-12-12 20:15:00', 'M 31' => null]);

    $this->get(route('observing-list.show', $this->list))->assertOk()
        ->assertSee('Only the objects with a time');
});

it('only exports a private list for the PiFinder for its owner', function () {
    $this->list->update(['public' => false]);

    $this->actingAs(User::factory()->create())->get(route('observing-list.export.pifinder', $this->list))
        ->assertForbidden();
});

it('only exports a private list for Stellarium for its owner', function () {
    $this->list->update(['public' => false]);

    $this->actingAs(User::factory()->create())->get(route('observing-list.export.stellarium', $this->list))
        ->assertForbidden();
});

it('only exports a private list as OAL for its owner', function () {
    $this->list->update(['public' => false]);

    $this->actingAs(User::factory()->create())->get(route('observing-list.export.oal', $this->list))
        ->assertForbidden();
});

it('stores names in any letter case under the canonical name', function () {
    $content = "m 31\nngc 1275\nc/2020 f3 (neowise)\n1p/halley\njupiter\nSATURN\ncopernicus\nMARE IMBRIUM\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('success', '8 object(s) imported, 0 skipped.');

    expect(olfiItems($this->list))->toBe([
        '1P/Halley', 'C/2020 F3 (NEOWISE)', 'Copernicus', 'Jupiter', 'M 31', 'Mare Imbrium', 'NGC 1275', 'Saturn',
    ]);
});

it('stores an object once when the file names it in several spellings', function () {
    $content = "M 31\nM31\nNGC 224\nAndromeda Galaxy\nJupiter\njupiter\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('success', '2 object(s) imported, 4 skipped.');

    expect(olfiItems($this->list))->toBe(['Jupiter', 'M 31']);
});

it('skips objects that are already on the list', function () {
    $content = "M 31\n1P/Halley\nMars\nTycho\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('success', '4 object(s) imported, 0 skipped.');
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.csv', "M31\nMars\nCopernicus\n"))
        ->assertSessionHas('success', '1 object(s) imported, 2 skipped.');

    expect(olfiItems($this->list))->toBe(['1P/Halley', 'Copernicus', 'M 31', 'Mars', 'Tycho']);
});

it('imports the known objects and reports the unknown ones', function () {
    $content = "M 31\nNot an object\nC/2099 Z9 (Nobody)\nVulcan\nCopernicus\nCrater Nonexistent\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('warning', fn ($message) => str_starts_with($message, '2 object(s) imported, 4 skipped.')
            && str_contains($message, 'Unknown objects: Not an object, C/2099 Z9 (Nobody), Vulcan, Crater Nonexistent'));

    expect(olfiItems($this->list))->toBe(['Copernicus', 'M 31']);
});

it('lists at most twenty unknown objects in the warning', function () {
    $content = implode("\n", array_map(fn ($i) => "Unknown {$i}", range(1, 25))) . "\nMars\n";

    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', $content))
        ->assertSessionHas('warning', fn ($message) => str_contains($message, 'Unknown 20 and 5 more')
            && ! str_contains($message, 'Unknown 21'));

    expect(olfiItems($this->list))->toBe(['Mars']);
});

it('imports nothing from an empty file', function () {
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.txt', "\n\n"))
        ->assertSessionHas('success', '0 object(s) imported, 0 skipped.');

    expect($this->list->items()->count())->toBe(0);
});

it('reports an AstroPlanner file without an Objects table', function () {
    $path = olfiTempFile();
    $db = new PDO('sqlite:' . $path);
    $db->exec('CREATE TABLE Other (Name TEXT)');
    $db = null;

    olfiImport($this, $this->owner, $this->list, new UploadedFile($path, 'list.apd', null, null, true))
        ->assertSessionHas('warning', fn ($message) => str_contains($message, 'Objects table not found'));

    expect($this->list->items()->count())->toBe(0);
});

it('rejects a file in an unsupported format', function () {
    olfiImport($this, $this->owner, $this->list, UploadedFile::fake()->createWithContent('list.pdf', "%PDF-1.4\nM 31\n"))
        ->assertSessionHasErrors('file')
        ->assertSessionHas('error');

    expect($this->list->items()->count())->toBe(0);
});

it('requires a file', function () {
    $this->actingAs($this->owner)->post(route('observing-list.import', $this->list))
        ->assertSessionHasErrors('file');
});

it('only lets the owner import into a list', function () {
    $other = User::factory()->create();

    olfiImport($this, $other, $this->list, UploadedFile::fake()->createWithContent('list.txt', "M 31\n"))
        ->assertForbidden();

    expect($this->list->items()->count())->toBe(0);
});

it('sends guests to the login page', function () {
    $this->post(route('observing-list.import', $this->list), ['file' => UploadedFile::fake()->createWithContent('list.txt', "M 31\n")])
        ->assertRedirect(route('login'));

    expect($this->list->items()->count())->toBe(0);
});

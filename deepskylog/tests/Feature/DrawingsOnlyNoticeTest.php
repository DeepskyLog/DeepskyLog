<?php

use App\Mcp\Servers\DeepskyLogServer;
use App\Mcp\Tools\CreateObservation;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Instructions;

// DeepskyLog takes sketches and drawings, no photographs: said next to every
// upload of a drawing, and to the assistants that use the MCP server.

it('says next to every upload of a drawing that photographs are not for DeepskyLog', function () {
    $uploads = collect(glob(resource_path('views/observations/{,partials/}*.blade.php'), GLOB_BRACE))
        ->filter(fn (string $file) => preg_match('/type="file" name="(sketch|drawings\[\])"/', file_get_contents($file)) === 1);

    expect($uploads)->toHaveCount(6);
    $uploads->each(fn (string $file) => expect(file_get_contents($file))->toContain("@include('observations.partials._drawings_only')"));

    app()->setLocale('nl');
    expect(view('observations.partials._drawings_only')->render())
        ->toContain('Alleen schetsen en tekeningen')
        ->toContain('<a href="https://www.astrobin.com/"');
});

it('tells the assistants to log only what was seen', function () {
    $text = fn (string $class, string $attribute) => (new ReflectionClass($class))->getAttributes($attribute)[0]->getArguments()[0];

    expect($text(DeepskyLogServer::class, Instructions::class))->toContain('visual observations only')
        ->and($text(CreateObservation::class, Description::class))->toContain('only photographed')
        ->and(file_get_contents(resource_path('mcp/skills/log-my-notes/SKILL.md')))->toContain('Only what they saw');
});

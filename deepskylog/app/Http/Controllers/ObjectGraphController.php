<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Services\ObjectGraphs;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The altitude graphs of the object pages as images (App\Services\ObjectGraphs).
 */
class ObjectGraphController extends Controller
{
    public function show(Request $request, string $graph): Response
    {
        $request->validate([
            'ra'   => ['required', 'numeric', 'between:0,360'],
            'dec'  => ['required', 'numeric', 'between:-90,90'],
            'date' => ['required', 'date_format:Y-m-d', 'after:1000-01-01', 'before:3000-01-01'],
        ]);

        // The viewer's own location, never one named in the address
        $location = Location::forEphemerides($request->user());
        abort_if($location === null, 404);

        $png = ObjectGraphs::png($graph, (float) $request->query('ra'), (float) $request->query('dec'), (string) $request->query('date'), $location);
        abort_if($png === null, 404);

        return response($png, 200, [
            'Content-Type'  => 'image/png',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }
}

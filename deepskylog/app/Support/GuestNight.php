<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;

/**
 * The night pages (/moon, /jupiter-saturn, /mars-venus) show guests only
 * tonight. Each night is calculated anew, so ?night= gave crawlers an endless
 * set of pages to walk (December 2026, nights up to 2030 at four requests a
 * second, ignoring robots.txt). A guest's ?night= and ?location= (which only
 * picks one of the observer's own locations) are sent back to the page
 * without them; ?time=, ?feature= and ?view= stay, as they are a few
 * choices within tonight. The views show guests no other nights to go to.
 */
final class GuestNight
{
    /** The query parameters a guest cannot use. */
    public const PARAMETERS = ['night', 'location'];

    /**
     * The redirect to the page without the parameters, or null when the
     * viewer is logged in or used none of them.
     */
    public static function redirect(Request $request, string $route): ?RedirectResponse
    {
        if (Auth::check() || ! Arr::hasAny($request->query(), self::PARAMETERS)) {
            return null;
        }

        return redirect()->route($route, Arr::except($request->query(), self::PARAMETERS));
    }

    /**
     * The night for a link: the night itself for a logged-in observer, null
     * (left out of the link) for a guest, who always sees tonight.
     */
    public static function param(?string $night): ?string
    {
        return Auth::check() ? $night : null;
    }
}

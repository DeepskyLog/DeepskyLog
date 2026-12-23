<?php

namespace App\Helpers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

/**
 * Pagination of the observation and drawing listings (/observations,
 * /cometobservations, /drawings and the per-observer and per-object lists).
 *
 * The paginator links and the filter/sort links only keep the parameters the
 * listings read (QUERY_PARAMS): copying every query parameter lets crawlers
 * (and junk parameters) multiply the URLs of every page. The global lists
 * hold every observation of every observer, so they stop at MAX_PAGES; the
 * observation search covers older observations.
 *
 * A listing reached with a parameter that changes nothing (a sort on a
 * listing that has one order, the default sort, a view on a listing without
 * the list view, or a guest's view=cards) is sent to the URL without it
 * (canonicalRedirect()), and the links never carry one: crawlers walked every
 * listing in all six combinations of sort and view (December 2026).
 */
class ListingPagination
{
    public const MAX_PAGES = 100;

    public const QUERY_PARAMS = ['obs_type', 'sort', 'images', 'following', 'new', 'view'];

    public const SORTS = ['observed', 'id'];

    /**
     * A redirect to the URL without the parameters that change nothing on
     * this listing, or null when there are none. $defaultSort is the order
     * of the listing without ?sort= (null when it has only one order),
     * $hasListView whether it offers the list view. A logged-in observer's
     * view=cards stays: it saves their choice (ObservationListView).
     */
    public static function canonicalRedirect(Request $request, ?string $defaultSort, bool $hasListView): ?RedirectResponse
    {
        $query = $request->query();
        $drop  = [];

        if (array_key_exists('sort', $query)) {
            $sort = $query['sort'];
            if ($defaultSort === null || !in_array($sort, self::SORTS, true) || $sort === $defaultSort) {
                $drop[] = 'sort';
            }
        }

        if (array_key_exists('view', $query)) {
            $view = $query['view'];
            if (!$hasListView || !in_array($view, ['cards', 'list'], true) || ($view === 'cards' && !$request->user())) {
                $drop[] = 'view';
            }
        }

        if ($drop === []) {
            return null;
        }

        $rest = Arr::except($query, $drop);

        return redirect($request->url() . ($rest ? '?' . http_build_query($rest) : ''), 301);
    }

    /**
     * The URL of this listing in the given order: without ?sort= for the
     * default one.
     */
    public static function sortUrl(string $sort, string $defaultSort): string
    {
        $params = array_merge(self::query(['sort']), $sort === $defaultSort ? [] : ['sort' => $sort]);

        return url()->current() . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * The URL of this listing as cards or as a list: a guest's cards are the
     * URL without ?view=.
     */
    public static function viewUrl(string $view): string
    {
        $params = array_merge(self::query(['view']), $view === 'cards' && !auth()->check() ? [] : ['view' => $view]);

        return url()->current() . ($params ? '?' . http_build_query($params) : '');
    }

    /**
     * The listing parameters of the current request, to append to links.
     *
     * @return array<string, string>
     */
    public static function query(array $except = []): array
    {
        $params = array_diff(self::QUERY_PARAMS, $except);

        return array_filter(request()->only($params), fn ($value) => is_scalar($value) && $value !== '');
    }

    /**
     * Whether the page parameter is absent or a page number between 1 and
     * MAX_PAGES.
     */
    public static function isValidPage(Request $request, string $pageName): bool
    {
        if (!$request->query->has($pageName)) {
            return true;
        }

        $page = filter_var($request->query($pageName), FILTER_VALIDATE_INT);

        return $page !== false && $page >= 1 && $page <= self::MAX_PAGES;
    }

    /**
     * Limit a paginator of a global list to MAX_PAGES so its links never point
     * past the cap, keeping only the listing parameters in its links.
     */
    public static function cap(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $capped = new LengthAwarePaginator(
            $paginator->getCollection(),
            min($paginator->total(), self::MAX_PAGES * $paginator->perPage()),
            $paginator->perPage(),
            $paginator->currentPage(),
            ['path' => $paginator->path(), 'pageName' => $paginator->getPageName()]
        );

        return $capped->appends(self::query());
    }
}

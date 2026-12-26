<?php

namespace App\Support;

/**
 * The title of the browser tab: the name of the page followed by the name of
 * the site. A page gives its name in the "title" slot of the app layout, else
 * it is the heading in its header (which can also hold filters and buttons),
 * the text of a header without a heading, or the first heading of the page.
 */
class PageTitle
{
    /** Longer headings are cut off. */
    private const MAX_LENGTH = 100;

    public static function for(string $title, string $header, string $content): string
    {
        $site = config('app.name', 'DeepskyLog');

        foreach ([$title, self::heading($header) ?: $header, self::heading($content)] as $candidate) {
            $name = self::text($candidate);
            if ($name !== '') {
                return $name === $site ? $site : mb_strimwidth($name, 0, self::MAX_LENGTH, '…').' · '.$site;
            }
        }

        return $site;
    }

    /** The first h1 of the page, else its first h2. */
    private static function heading(string $html): string
    {
        foreach (['h1', 'h2'] as $tag) {
            if (preg_match('/<'.$tag.'\b[^>]*>(.*?)<\/'.$tag.'>/is', $html, $match) && self::text($match[1]) !== '') {
                return $match[1];
            }
        }

        return '';
    }

    private static function text(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}

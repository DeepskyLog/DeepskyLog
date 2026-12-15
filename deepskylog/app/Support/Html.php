<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitizes the user-written rich text (descriptions, profile text, session
 * notes, messages) that is printed with {!! !!}.
 *
 * The allowlist keeps what the TinyMCE editors produce (bold, italic,
 * alignment, indent, lists) and the markup of the old DeepskyLog, and drops
 * scripts, event handlers and every other tag or attribute.
 */
class Html
{
    private static ?HTMLPurifier $purifier = null;

    private static ?HTMLPurifier $messagePurifier = null;

    /**
     * Returns the purified HTML. With $decodeEntities the text is first
     * entity-decoded: the old DeepskyLog stored descriptions with their HTML
     * as entities (&lt;br /&gt;), which were printed as markup.
     */
    public static function purify(?string $html, bool $decodeEntities = false): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        if ($decodeEntities) {
            $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return self::purifier()->purify($html);
    }

    /**
     * Purifies a message: as purify(), but images only from DeepskyLog itself
     * (relative or on the host of app.url). An image on another server would
     * tell its owner when, and from which IP address, the receiver read the
     * message, also in the notification mail.
     */
    public static function purifyMessage(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        if (self::$messagePurifier === null) {
            $config = self::config();
            $config->set('URI.Host', parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
            $config->set('URI.DisableExternalResources', true);
            self::$messagePurifier = new HTMLPurifier($config);
        }

        return self::$messagePurifier->purify($html);
    }

    /**
     * Whether the text shows nothing: empty, or only markup, entities and
     * (non-breaking) spaces, such as the <p>&nbsp;</p> of an empty editor.
     */
    public static function isBlank(?string $html): bool
    {
        $text = html_entity_decode(strip_tags(html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8')), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{00A0}", ' ', $text)) === '';
    }

    private static function purifier(): HTMLPurifier
    {
        return self::$purifier ??= new HTMLPurifier(self::config());
    }

    /**
     * The allowlist. No class attribute: the page's Tailwind classes would let
     * a text cover the whole page (fixed inset-0 z-50) with content of its own.
     */
    private static function config(): HTMLPurifier_Config
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed',
            'a[href|title|target],b,strong,i,em,u,s,strike,sub,sup,br,hr,'.
            'p[style|align],div[style|align],span[style],'.
            'h1[style],h2[style],h3[style],h4[style],h5[style],h6[style],'.
            'ul[style],ol[style],li[style],blockquote,code,pre,'.
            'img[src|alt|title|width|height]'
        );
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('CSS.AllowedProperties', [
            'text-align', 'margin', 'margin-left', 'padding-left', 'text-indent',
            'list-style-type', 'font-weight', 'font-style', 'text-decoration',
        ]);
        $config->set('Cache.DefinitionImpl', null);

        return $config;
    }
}

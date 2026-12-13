<?php

namespace App\Photos;

use DOMDocument;
use DOMXPath;

/**
 * The picture a web page names as its own (MM-35): what a link preview shows.
 *
 * Recipe sites put the dish's photo in `og:image` for link previews, so pasting
 * the recipe page's address is enough; nobody has to find the picture's own
 * address on a phone. Plain strings in and out, unit-tested with no network.
 */
final class PageImage
{
    /**
     * Where to look, best first: Open Graph, then Twitter's card, then the old
     * `image_src` link.
     */
    private const QUERIES = [
        '//meta[@property="og:image:secure_url"]/@content',
        '//meta[@property="og:image:url"]/@content',
        '//meta[@property="og:image"]/@content',
        '//meta[@name="og:image"]/@content',
        '//meta[@name="twitter:image"]/@content',
        '//meta[@name="twitter:image:src"]/@content',
        '//meta[@property="twitter:image"]/@content',
        '//link[@rel="image_src"]/@href',
    ];

    /**
     * The page's picture as an absolute http(s) address, or null when it names none.
     */
    public static function find(string $html, string $pageUrl): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // The prefix makes libxml read the page as UTF-8 when it does not say.
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);

        foreach (self::QUERIES as $query) {
            foreach ($xpath->query($query) ?: [] as $node) {
                $address = self::resolve(trim((string) $node->nodeValue), $pageUrl);

                if ($address !== null) {
                    return $address;
                }
            }
        }

        return null;
    }

    /**
     * An address as written on a page, made absolute against the page's own.
     * Null for anything that is not http or https in the end.
     */
    public static function resolve(string $address, string $base): ?string
    {
        if ($address === '') {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $address) === 1) {
            return self::isWebAddress($address) ? $address : null;
        }

        $parts = parse_url($base);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || ! self::isWebAddress($base)) {
            return null;
        }

        if (str_starts_with($address, '//')) {
            return $parts['scheme'].':'.$address;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($address, '/')) {
            return $origin.$address;
        }

        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin.($directory === '' ? '/' : $directory).$address;
    }

    public static function isWebAddress(string $address): bool
    {
        $parts = parse_url($address);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== '';
    }
}

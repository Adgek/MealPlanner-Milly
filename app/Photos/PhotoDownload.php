<?php

namespace App\Photos;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Number;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Fetches the picture behind a pasted link, once, when the recipe is saved (MM-35).
 *
 * The link may be the picture itself or a recipe page: a page is read for the
 * picture it names for link previews (PageImage), and that is fetched instead.
 * Only a picture is ever kept; nothing of a page is stored or shown. After this
 * the link is only a note, so the site going away never breaks the photo.
 */
final class PhotoDownload
{
    /**
     * The picture's bytes. What they are is PhotoImage's to judge.
     *
     * @throws PhotoRefused
     */
    public static function fetch(string $link): string
    {
        $link = trim($link);

        if (! PageImage::isWebAddress($link)) {
            throw new PhotoRefused('That is not a web address. Paste one that starts with https://.');
        }

        $response = self::get($link);

        if (self::isPage($response)) {
            $picture = PageImage::find($response->body(), self::finalAddress($response, $link));

            if ($picture === null) {
                throw new PhotoRefused('That page names no picture Milly can find. On the page, press and hold the photo, '
                    .'choose “Copy image address” (or “Copy image link”), and paste that here instead.');
            }

            $response = self::get($picture);

            if (self::isPage($response)) {
                throw new PhotoRefused('The picture that page names turned out to be another web page. Press and hold the photo on the page, '
                    .'choose “Copy image address”, and paste that here instead.');
            }
        }

        return $response->body();
    }

    /**
     * @throws PhotoRefused
     */
    private static function get(string $address): Response
    {
        $tooBig = sprintf(
            'That picture is bigger than %d MB, the most Milly takes. Find a smaller one, or upload a photo instead.',
            PhotoRules::maxMegabytes(),
        );

        try {
            $response = Http::timeout(PhotoRules::DOWNLOAD_TIMEOUT)
                ->connectTimeout(10)
                ->withHeaders([
                    // Some recipe sites turn away anything that does not look like a browser.
                    'User-Agent' => 'Mozilla/5.0 (compatible; Milly/1.0; home meal planner)',
                    'Accept' => 'image/avif,image/webp,image/*,text/html;q=0.9,*/*;q=0.5',
                ])
                ->withOptions([
                    'allow_redirects' => ['max' => 5, 'protocols' => ['http', 'https'], 'track_redirects' => true],
                    // Stop as soon as a site says, or shows, that the file is too big,
                    // rather than holding it all in memory first.
                    'on_headers' => function (ResponseInterface $response): void {
                        if ((int) $response->getHeaderLine('Content-Length') > PhotoRules::MAX_BYTES) {
                            throw new RuntimeException('too big');
                        }
                    },
                    'progress' => function (mixed $total, mixed $downloaded): void {
                        if ((int) $downloaded > PhotoRules::MAX_BYTES) {
                            throw new RuntimeException('too big');
                        }
                    },
                ])
                ->get($address);
        } catch (Throwable $failure) {
            for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause->getMessage() === 'too big') {
                    throw new PhotoRefused($tooBig);
                }
            }

            throw new PhotoRefused('That link did not answer: the site may be down, or the address mistyped. Check it, or upload a photo instead.');
        }

        if (in_array($response->status(), [401, 402, 403, 429], true)) {
            // Some big recipe sites turn away anything that is not a person's browser.
            throw new PhotoRefused(sprintf(
                'That site turned Milly away (“%d”), as some recipe sites do. On the page, press and hold the photo, '
                .'choose “Copy image address” and paste that instead, or save the photo and upload it.',
                $response->status(),
            ));
        }

        if (! $response->successful()) {
            throw new PhotoRefused(sprintf(
                'That link answered “%d %s” instead of a picture. Check the address, or upload a photo instead.',
                $response->status(),
                $response->toPsrResponse()->getReasonPhrase() ?: 'error',
            ));
        }

        if (strlen($response->body()) > PhotoRules::MAX_BYTES) {
            throw new PhotoRefused(sprintf(
                'That picture is %s, and Milly takes up to %d MB. Find a smaller one, or upload a photo instead.',
                Number::fileSize(strlen($response->body()), precision: 1),
                PhotoRules::maxMegabytes(),
            ));
        }

        return $response;
    }

    /**
     * Whether a response is a web page rather than a picture: by what the site says
     * it is, or, when it does not say, by how it starts.
     */
    private static function isPage(Response $response): bool
    {
        $type = strtolower((string) $response->header('Content-Type'));

        if (str_contains($type, 'html')) {
            return true;
        }

        if (str_starts_with($type, 'image/')) {
            return false;
        }

        $start = strtolower(ltrim(substr($response->body(), 0, 256)));

        return str_starts_with($start, '<!doctype html') || str_starts_with($start, '<html');
    }

    /**
     * The page's address after any redirects, so a relative picture address on it
     * resolves against where the page really is.
     */
    private static function finalAddress(Response $response, string $asked): string
    {
        $history = $response->header('X-Guzzle-Redirect-History');

        if ($history !== '') {
            $hops = array_map('trim', explode(',', $history));

            return (string) end($hops);
        }

        return $asked;
    }
}

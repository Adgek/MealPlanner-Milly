<?php

namespace App\Alerts;

use App\Alerts\Exceptions\CheckInFailed;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One ping to an outside dead man's switch (MM-10).
 *
 * The service expects to hear from the house on a schedule, and alerts the household
 * when it does not. So the ping is only ever sent after the thing it vouches for has
 * happened, and a ping that fails is not an error in the thing itself: the caller
 * tries again on its next run.
 *
 * The URL is the whole configuration, as healthchecks.io and its kind hand it out. The
 * body is a sentence the service shows in its log, so a person reading the check's
 * history sees which shop or which backup each ping was for.
 */
final class CheckIn
{
    public function __construct(
        private readonly string $url,
        private readonly string $name,
    ) {}

    /**
     * Why this URL cannot be pinged, as a sentence, or null when it can.
     *
     * Empty is not a problem here: it means the check is not set up, which callers
     * treat as "send nothing" (isSetUp()). Pure, so it is unit-tested without config.
     */
    public static function problemWith(?string $url, string $setting): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }

        if (str_contains($url, 'replace') || str_contains($url, 'your-check')) {
            return "{$setting} in .env is still the placeholder from .env.example. Paste the check's own ping URL there, or leave it empty.";
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return "{$setting} in .env is not a web address. It should be the check's ping URL, like https://hc-ping.com/<the check's id>.";
        }

        return null;
    }

    public static function isSetUp(?string $url): bool
    {
        return trim((string) $url) !== '';
    }

    /**
     * Tell the service that this happened.
     *
     * @throws CheckInFailed with a sentence, when the service could not be reached or
     *                       did not say yes
     */
    public function ping(string $what): void
    {
        $problem = self::problemWith($this->url, $this->name);

        if ($problem !== null) {
            throw new CheckInFailed($problem);
        }

        try {
            /** @var Response $response */
            $response = Http::timeout((int) config('alerts.timeout', 10))
                ->withBody($what, 'text/plain')
                ->post(trim($this->url));
        } catch (Throwable $failure) {
            throw new CheckInFailed(sprintf(
                'The outside check (%s) could not be reached: %s',
                $this->name,
                $failure->getMessage(),
            ), previous: $failure);
        }

        if (! $response->successful()) {
            throw new CheckInFailed(sprintf(
                'The outside check (%s) answered HTTP %d%s. Check that the ping URL in .env is the one the service shows for this check.',
                $this->name,
                $response->status(),
                $response->status() === 404 ? ', which means it does not know that check' : '',
            ));
        }
    }
}

<?php declare(strict_types=1);

namespace App\Http;

/**
 * Links out of third-party feeds are stored and shown as links, so only
 * absolute http(s) addresses count.
 */
final class WebAddress
{
    private function __construct()
    {
    }

    /** The trimmed address, or null if it is not an http(s) URL with a host. */
    public static function normalize(?string $url): ?string
    {
        $url = trim((string) $url);

        return preg_match('~^https?://[^\s/?#\\\\]~i', $url) === 1 ? $url : null;
    }
}

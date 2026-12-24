<?php declare(strict_types=1);

namespace App\MediaDownloader;

use App\Http\UnsafeUrlException;
use App\Http\UrlGuard;

/**
 * Decides what yt-dlp may do with a URL. Permalinks are third-party data, and
 * yt-dlp does its own networking: its generic extractor fetches any page and
 * follows any redirect, which no check of ours can see. It is therefore only
 * available for the media CDNs whose direct file URLs we download (nothing else
 * can load those); all other hosts, the platforms themselves included, are
 * limited to yt-dlp's site-specific extractors.
 */
class YtDlpUrlPolicy
{
    private const array DIRECT_MEDIA_HOSTS = ['cdninstagram.com', 'fbcdn.net'];

    public function __construct(
        private readonly UrlGuard $urlGuard,
    ) {
    }

    /**
     * @return list<string> extra yt-dlp arguments for this URL
     *
     * @throws UnsafeUrlException
     */
    public function arguments(string $url): array
    {
        $host = strtolower(rtrim($this->urlGuard->resolve($url)->host, '.'));

        if ($this->isRedirectPage($host, (string) parse_url($url, PHP_URL_PATH))) {
            throw new UnsafeUrlException('Redirect pages are not downloaded.');
        }

        foreach (self::DIRECT_MEDIA_HOSTS as $mediaHost) {
            if (self::isHostOrSubdomain($host, $mediaHost)) {
                return [];
            }
        }

        return ['--ies', 'default,-generic'];
    }

    /** Pages for which yt-dlp continues with the address given in the query string. */
    private function isRedirectPage(string $host, string $path): bool
    {
        return $host === 'consent.youtube.com'
            || (self::isHostOrSubdomain($host, 'facebook.com') && preg_match('~^/+flx/warn(?:/|$)~i', $path) === 1);
    }

    private static function isHostOrSubdomain(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.' . $domain);
    }
}

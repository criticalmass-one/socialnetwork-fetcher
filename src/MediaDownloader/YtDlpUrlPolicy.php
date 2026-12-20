<?php declare(strict_types=1);

namespace App\MediaDownloader;

use App\Http\UnsafeUrlException;
use App\Http\UrlGuard;

/**
 * Decides what yt-dlp may do with a URL. Permalinks are third-party data, and
 * yt-dlp does its own networking: its generic extractor fetches any page and
 * follows any redirect, which no check of ours can see. It is therefore only
 * available for the platforms we download from; other hosts must be publicly
 * routable and are limited to yt-dlp's site-specific extractors.
 */
class YtDlpUrlPolicy
{
    private const array TRUSTED_HOSTS = [
        'instagram.com', 'cdninstagram.com',
        'facebook.com', 'fb.watch', 'fbcdn.net',
        'threads.net', 'threads.com',
        'tiktok.com',
        'twitter.com', 'x.com',
        'youtube.com', 'youtu.be',
    ];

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

        foreach (self::TRUSTED_HOSTS as $trusted) {
            if ($host === $trusted || str_ends_with($host, '.' . $trusted)) {
                return [];
            }
        }

        return ['--ies', 'default,-generic'];
    }
}

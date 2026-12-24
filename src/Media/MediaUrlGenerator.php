<?php declare(strict_types=1);

namespace App\Media;

use Symfony\Component\HttpFoundation\UrlHelper;

/**
 * Builds and checks the signed addresses of stored photos and videos.
 *
 * API and RSS consumers keep the addresses (page caches, feed readers), so
 * theirs do not expire and never change. The public group pages get addresses
 * that end after one to two days; they change once a day only, so that browsers
 * can cache the files.
 *
 * Changing APP_SECRET invalidates every address handed out before.
 */
class MediaUrlGenerator
{
    private const string PATH_PREFIX = '/media/';
    private const int DAY = 86400;

    public function __construct(
        private readonly UrlHelper $urlHelper,
        private readonly string $appSecret,
    ) {
    }

    public function permanentUrl(string $mediaPath): string
    {
        return $this->build($mediaPath, null);
    }

    public function temporaryUrl(string $mediaPath): string
    {
        return $this->build($mediaPath, (intdiv(time(), self::DAY) + 2) * self::DAY);
    }

    public function isValid(string $mediaPath, string $signature, ?int $expires): bool
    {
        return hash_equals($this->sign($mediaPath, $expires), $signature)
            && ($expires === null || $expires > time());
    }

    private function build(string $mediaPath, ?int $expires): string
    {
        $mediaPath = ltrim($mediaPath, '/');
        $query = array_filter(['e' => $expires, 's' => $this->sign($mediaPath, $expires)]);

        return $this->urlHelper->getAbsoluteUrl(self::PATH_PREFIX . $mediaPath . '?' . http_build_query($query));
    }

    private function sign(string $mediaPath, ?int $expires): string
    {
        return substr(hash_hmac('sha256', sprintf('media|%s|%s', $mediaPath, $expires), $this->appSecret), 0, 32);
    }
}

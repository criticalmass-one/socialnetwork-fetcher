<?php declare(strict_types=1);

namespace App\Tests\Unit\MediaDownloader;

use App\Http\ResolvedTarget;
use App\Http\UnsafeUrlException;
use App\Http\UrlGuard;
use App\MediaDownloader\YtDlpUrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class YtDlpUrlPolicyTest extends TestCase
{
    /** @return iterable<array{string, string, bool}> */
    public static function urls(): iterable
    {
        yield ['https://www.instagram.com/p/abc/', 'www.instagram.com', false];
        yield ['https://scontent-fra3-1.cdninstagram.com/v.mp4', 'scontent-fra3-1.cdninstagram.com', true];
        yield ['https://video-fra3-1.xx.fbcdn.net/v.mp4', 'video-fra3-1.xx.FBCDN.net', true];
        yield ['https://www.facebook.com/page/videos/1', 'WWW.Facebook.com', false];
        yield ['https://www.youtube.com/watch?v=abc', 'www.youtube.com', false];
        yield ['https://notcdninstagram.com/v.mp4', 'notcdninstagram.com', false];
        yield ['https://cdninstagram.com.example.org/', 'cdninstagram.com.example.org', false];
        yield ['https://mastodon.social/@a/1', 'mastodon.social', false];
    }

    #[DataProvider('urls')]
    public function testGenericExtractorIsReservedForDirectMediaFiles(string $url, string $host, bool $generic): void
    {
        $guard = $this->createStub(UrlGuard::class);
        $guard->method('resolve')->willReturn(new ResolvedTarget($url, $host, '93.184.216.34'));

        self::assertSame($generic ? [] : ['--ies', 'default,-generic'], (new YtDlpUrlPolicy($guard))->arguments($url));
    }

    #[DataProvider('redirectPages')]
    public function testRedirectPagesAreRejected(string $url): void
    {
        $guard = $this->createStub(UrlGuard::class);
        $guard->method('resolve')->willReturn(new ResolvedTarget($url, (string) parse_url($url, PHP_URL_HOST), '93.184.216.34'));

        $this->expectException(UnsafeUrlException::class);

        (new YtDlpUrlPolicy($guard))->arguments($url);
    }

    /** @return iterable<array{string}> */
    public static function redirectPages(): iterable
    {
        yield ['https://www.facebook.com/flx/warn/?u=https%3A%2F%2Fexample.com'];
        yield ['https://m.facebook.com/flx/warn?u=https%3A%2F%2Fexample.com'];
        yield ['https://consent.youtube.com/m?continue=https%3A%2F%2Fexample.com'];
        yield ['https://Consent.YouTube.com./m?continue=https%3A%2F%2Fexample.com'];
    }

    public function testInternalAddressesAreRejected(): void
    {
        $this->expectException(UnsafeUrlException::class);

        (new YtDlpUrlPolicy(new UrlGuard()))->arguments('http://127.0.0.1:9200/_search');
    }
}

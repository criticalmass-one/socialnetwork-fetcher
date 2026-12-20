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
        yield ['https://www.instagram.com/p/abc/', 'www.instagram.com', true];
        yield ['https://scontent-fra3-1.cdninstagram.com/v.mp4', 'scontent-fra3-1.cdninstagram.com', true];
        yield ['https://www.facebook.com/page/videos/1', 'WWW.Facebook.com', true];
        yield ['https://evilinstagram.com/p/abc/', 'evilinstagram.com', false];
        yield ['https://instagram.com.example.org/', 'instagram.com.example.org', false];
        yield ['https://mastodon.social/@a/1', 'mastodon.social', false];
    }

    #[DataProvider('urls')]
    public function testGenericExtractorIsReservedForKnownPlatforms(string $url, string $host, bool $trusted): void
    {
        $guard = $this->createStub(UrlGuard::class);
        $guard->method('resolve')->willReturn(new ResolvedTarget($url, $host, '93.184.216.34'));

        self::assertSame($trusted ? [] : ['--ies', 'default,-generic'], (new YtDlpUrlPolicy($guard))->arguments($url));
    }

    public function testInternalAddressesAreRejected(): void
    {
        $this->expectException(UnsafeUrlException::class);

        (new YtDlpUrlPolicy(new UrlGuard()))->arguments('http://127.0.0.1:9200/_search');
    }
}

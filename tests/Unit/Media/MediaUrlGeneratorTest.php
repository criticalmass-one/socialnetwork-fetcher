<?php declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\MediaUrlGenerator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;

class MediaUrlGeneratorTest extends TestCase
{
    public function testPermanentUrlIsStableAndValid(): void
    {
        $url = $this->generator()->permanentUrl('1/2/photo_0.jpg');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringStartsWith('https://feeds.example/media/1/2/photo_0.jpg?s=', $url);
        self::assertSame($url, $this->generator()->permanentUrl('/1/2/photo_0.jpg'));
        self::assertTrue($this->generator()->isValid('1/2/photo_0.jpg', $query['s'], null));
        self::assertFalse($this->generator()->isValid('1/3/photo_0.jpg', $query['s'], null));
        self::assertFalse($this->generator('other')->isValid('1/2/photo_0.jpg', $query['s'], null));
        self::assertFalse($this->generator()->isValid('1/2/photo_0.jpg', '', null));
    }

    public function testTemporaryUrlEnds(): void
    {
        parse_str((string) parse_url($this->generator()->temporaryUrl('1/2/video.mp4'), PHP_URL_QUERY), $query);
        $expires = (int) $query['e'];

        self::assertGreaterThan(time() + 86000, $expires);
        self::assertLessThanOrEqual(time() + 2 * 86400, $expires);
        self::assertTrue($this->generator()->isValid('1/2/video.mp4', $query['s'], $expires));
        self::assertFalse($this->generator()->isValid('1/2/video.mp4', $query['s'], $expires + 1));
        self::assertFalse($this->generator()->isValid('1/2/video.mp4', $query['s'], null));

        // A correct signature does not help once the time is over.
        $past = time() - 1;
        $signature = (new \ReflectionMethod(MediaUrlGenerator::class, 'sign'))->invoke($this->generator(), '1/2/video.mp4', $past);
        self::assertFalse($this->generator()->isValid('1/2/video.mp4', $signature, $past));
    }

    private function generator(string $secret = 'secret'): MediaUrlGenerator
    {
        $requests = new RequestStack();
        $requests->push(Request::create('https://feeds.example/api/items'));

        return new MediaUrlGenerator(new UrlHelper($requests), $secret);
    }
}

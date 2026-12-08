<?php declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\SafeHttpFetcher;
use App\Http\UnsafeUrlException;
use App\Http\UrlGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Only IP literals are used here, so the tests never depend on DNS.
 */
class SafeHttpFetcherTest extends TestCase
{
    public function testFetchesAPublicUrl(): void
    {
        $client = new MockHttpClient([
            new MockResponse('image-bytes', ['response_headers' => ['content-type' => 'image/jpeg']]),
        ]);

        $resource = (new SafeHttpFetcher($client, new UrlGuard()))->get('https://8.8.8.8/photo.jpg');

        $this->assertSame('image-bytes', $resource->content);
        $this->assertSame(200, $resource->statusCode);
        $this->assertSame('image/jpeg', $resource->header('Content-Type'));
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testRefusesAPrivateUrlWithoutSendingARequest(): void
    {
        $client = new MockHttpClient([new MockResponse('secret')]);

        try {
            (new SafeHttpFetcher($client, new UrlGuard()))->get('http://127.0.0.1/admin');
            $this->fail('Expected an UnsafeUrlException.');
        } catch (UnsafeUrlException) {
            $this->assertSame(0, $client->getRequestsCount());
        }
    }

    public function testRefusesARedirectIntoThePrivateNetwork(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://169.254.169.254/latest/meta-data/']]),
            new MockResponse('metadata'),
        ]);

        try {
            (new SafeHttpFetcher($client, new UrlGuard()))->get('https://8.8.8.8/redirect');
            $this->fail('Expected an UnsafeUrlException.');
        } catch (UnsafeUrlException) {
            $this->assertSame(1, $client->getRequestsCount());
        }
    }

    public function testFollowsAPublicRedirect(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/moved.jpg']]),
            new MockResponse('moved-bytes'),
        ]);

        $resource = (new SafeHttpFetcher($client, new UrlGuard()))->get('https://8.8.8.8/photo.jpg');

        $this->assertSame('https://8.8.8.8/moved.jpg', $resource->url);
        $this->assertSame('moved-bytes', $resource->content);
    }

    public function testCapsTheResponseBody(): void
    {
        $client = new MockHttpClient([new MockResponse(str_repeat('x', 2048))]);

        $this->expectException(UnsafeUrlException::class);

        (new SafeHttpFetcher($client, new UrlGuard()))->get('https://8.8.8.8/huge', 1024);
    }
}

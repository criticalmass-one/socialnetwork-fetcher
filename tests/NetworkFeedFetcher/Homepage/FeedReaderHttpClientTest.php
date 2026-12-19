<?php declare(strict_types=1);

namespace App\Tests\NetworkFeedFetcher\Homepage;

use App\Http\SafeHttpFetcher;
use App\Http\UnsafeUrlException;
use App\Http\UrlGuard;
use App\NetworkFeedFetcher\Homepage\FeedReaderHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Only IP literals are used here, so the tests never depend on DNS.
 */
class FeedReaderHttpClientTest extends TestCase
{
    public function testReturnsStatusBodyAndHeaders(): void
    {
        $client = $this->createClient(new MockHttpClient(new MockResponse('<rss/>', [
            'response_headers' => ['ETag' => '"abc"', 'Vary' => ['Accept', 'Cookie']],
        ])));

        $response = $client->get('https://8.8.8.8/feed');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<rss/>', $response->getBody());
        $this->assertSame('"abc"', $response->getHeaderLine('ETag'));
        $this->assertSame('Accept, Cookie', $response->getHeaderLine('Vary'));
    }

    public function testSendsItsOwnUserAgentOnEveryHop(): void
    {
        $redirect = new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => '/feed.xml']]);
        $feed = new MockResponse('<rss/>');

        $this->createClient(new MockHttpClient([$redirect, $feed]))->get('https://8.8.8.8/feed');

        $this->assertContains('User-Agent: FeedFetcher/1.0', $redirect->getRequestOptions()['headers']);
        $this->assertContains('User-Agent: FeedFetcher/1.0', $feed->getRequestOptions()['headers']);
    }

    public function testRefusesARedirectIntoThePrivateNetwork(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://127.0.0.1/']]),
            new MockResponse('internal'),
        ]);

        try {
            $this->createClient($httpClient)->get('https://8.8.8.8/feed');
            $this->fail('Expected an UnsafeUrlException.');
        } catch (UnsafeUrlException) {
            $this->assertSame(1, $httpClient->getRequestsCount());
        }
    }

    private function createClient(MockHttpClient $httpClient): FeedReaderHttpClient
    {
        return new FeedReaderHttpClient(new SafeHttpFetcher($httpClient, new UrlGuard()));
    }
}

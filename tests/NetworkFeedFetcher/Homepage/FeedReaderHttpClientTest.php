<?php declare(strict_types=1);

namespace App\Tests\NetworkFeedFetcher\Homepage;

use App\NetworkFeedFetcher\Homepage\FeedReaderHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class FeedReaderHttpClientTest extends TestCase
{
    public function testReturnsStatusBodyAndHeaders(): void
    {
        $client = new FeedReaderHttpClient(new MockHttpClient(new MockResponse('<rss/>', [
            'response_headers' => ['ETag' => '"abc"', 'Vary' => ['Accept', 'Cookie']],
        ])));

        $response = $client->get('https://example.com/feed');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<rss/>', $response->getBody());
        $this->assertSame('"abc"', $response->getHeaderLine('ETag'));
        $this->assertSame('Accept, Cookie', $response->getHeaderLine('Vary'));
    }

    public function testSendsGetRequestWithHeadersAndLimits(): void
    {
        $mockResponse = new MockResponse('');
        $client = new FeedReaderHttpClient(new MockHttpClient($mockResponse));

        $client->get('https://example.com/feed', ['If-None-Match' => ['"abc"']]);

        $options = $mockResponse->getRequestOptions();
        $this->assertSame('GET', $mockResponse->getRequestMethod());
        $this->assertSame('https://example.com/feed', $mockResponse->getRequestUrl());
        $this->assertContains('If-None-Match: "abc"', $options['headers']);
        $this->assertSame(5, $options['max_redirects']);
        $this->assertSame(10.0, (float) $options['timeout']);
    }

    public function testReturnsErrorStatusInsteadOfThrowing(): void
    {
        $client = new FeedReaderHttpClient(new MockHttpClient(new MockResponse('gone', ['http_code' => 410])));

        $response = $client->get('https://example.com/feed');

        $this->assertSame(410, $response->getStatusCode());
        $this->assertSame('gone', $response->getBody());
    }
}

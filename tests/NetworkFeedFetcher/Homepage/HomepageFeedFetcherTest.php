<?php declare(strict_types=1);

namespace App\Tests\NetworkFeedFetcher\Homepage;

use App\FeedFetcher\FetchInfo;
use App\Http\SafeHttpFetcher;
use App\Http\UrlGuard;
use App\Model\Profile;
use App\NetworkFeedFetcher\Homepage\EntryConverter;
use App\NetworkFeedFetcher\Homepage\FeedReaderHttpClient;
use App\NetworkFeedFetcher\Homepage\HomepageFeedFetcher;
use Laminas\Feed\Reader\Reader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class HomepageFeedFetcherTest extends TestCase
{
    private const string HOMEPAGE = '<!DOCTYPE html><html><head><title>Blog</title>'
        .'<link rel="alternate" type="application/rss+xml" href="/feed.xml"></head><body></body></html>';

    private const string FEED = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel>
            <title>Blog</title><link>https://example.com</link><description>Posts</description>
            <item>
                <title>Erste Tour</title>
                <link>https://example.com/erste-tour</link>
                <guid>https://example.com/?p=1</guid>
                <description>Schöne Fahrt</description>
                <pubDate>Fri, 04 Dec 2026 18:00:00 +0000</pubDate>
            </item>
        </channel></rss>
        XML;

    protected function tearDown(): void
    {
        Reader::reset();
    }

    public function testDiscoversFeedAndConvertsEntries(): void
    {
        $httpClient = new MockHttpClient([new MockResponse(self::HOMEPAGE), $feed = new MockResponse(self::FEED)]);
        $profile = $this->createProfile();

        $items = $this->createFetcher($httpClient)->fetch($profile, new FetchInfo());

        $this->assertNull($profile->getLastFetchFailureError());
        $this->assertSame('https://8.8.8.8/feed.xml', $feed->getRequestUrl());
        $this->assertCount(1, $items);
        $this->assertSame('https://example.com/?p=1', $items[0]->getUniqueIdentifier());
        $this->assertSame('https://example.com/erste-tour', $items[0]->getPermalink());
        $this->assertSame('Erste Tour', $items[0]->getTitle());
        $this->assertSame('Schöne Fahrt', $items[0]->getText());
    }

    public function testReturnsNothingWhenHomepageHasNoFeed(): void
    {
        $httpClient = new MockHttpClient([new MockResponse('<html><head><title>Blog</title></head></html>')]);
        $profile = $this->createProfile();

        $this->assertSame([], $this->createFetcher($httpClient)->fetch($profile, new FetchInfo()));
        $this->assertNull($profile->getLastFetchFailureError());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testMarksProfileAsFailedOnErrorStatus(): void
    {
        $profile = $this->createProfile();
        $httpClient = new MockHttpClient([new MockResponse('', ['http_code' => 503])]);

        $this->assertSame([], $this->createFetcher($httpClient)->fetch($profile, new FetchInfo()));
        $this->assertStringContainsString('503', (string) $profile->getLastFetchFailureError());
    }

    public function testMarksProfileAsFailedOnNetworkError(): void
    {
        $profile = $this->createProfile();
        $httpClient = new MockHttpClient([new MockResponse('', ['error' => 'Could not resolve host'])]);

        $this->assertSame([], $this->createFetcher($httpClient)->fetch($profile, new FetchInfo()));
        $this->assertStringContainsString('Could not resolve host', (string) $profile->getLastFetchFailureError());
    }

    public function testMarksProfileAsFailedWhenFeedLinkPointsIntoPrivateNetwork(): void
    {
        $homepage = str_replace('/feed.xml', 'http://127.0.0.1/feed.xml', self::HOMEPAGE);
        $httpClient = new MockHttpClient([new MockResponse($homepage), new MockResponse(self::FEED)]);
        $profile = $this->createProfile();

        $this->assertSame([], $this->createFetcher($httpClient)->fetch($profile, new FetchInfo()));
        $this->assertStringContainsString('non-routable network', (string) $profile->getLastFetchFailureError());
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    private function createFetcher(MockHttpClient $httpClient): HomepageFeedFetcher
    {
        $httpFetcher = new SafeHttpFetcher($httpClient, new UrlGuard());

        return new HomepageFeedFetcher(
            new NullLogger(),
            new EntryConverter($httpFetcher),
            new FeedReaderHttpClient($httpFetcher),
        );
    }

    private function createProfile(): Profile
    {
        return (new Profile())->setId(42)->setIdentifier('https://8.8.8.8');
    }
}

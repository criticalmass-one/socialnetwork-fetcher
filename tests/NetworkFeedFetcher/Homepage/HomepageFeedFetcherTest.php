<?php declare(strict_types=1);

namespace App\Tests\NetworkFeedFetcher\Homepage;

use App\FeedFetcher\FetchInfo;
use App\Http\SafeHttpFetcher;
use App\Http\UrlGuard;
use App\Model\Item;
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

    public function testKeepsOnlyTheNewestEntriesOfALongFeed(): void
    {
        $feed = $this->feed([
            ['alt', 'Tue, 01 Dec 2026 18:00:00 +0000'],
            ['neu', 'Fri, 04 Dec 2026 18:00:00 +0000'],
            ['neu', 'Thu, 03 Dec 2026 18:00:00 +0000'],
            ['mittel', 'Wed, 02 Dec 2026 18:00:00 +0000'],
        ]);
        $httpClient = new MockHttpClient([new MockResponse(self::HOMEPAGE), new MockResponse($feed)]);

        $items = $this->createFetcher($httpClient)->fetch($this->createProfile(), (new FetchInfo())->setCount(2));

        $this->assertSame(['neu', 'mittel'], array_map(static fn (Item $item): string => $item->getUniqueIdentifier(), $items));
    }

    public function testLongIdentifierIsShortenedTheSameWayEveryTime(): void
    {
        $long = str_repeat('ä', 256);
        $feed = $this->feed([[$long, 'Fri, 04 Dec 2026 18:00:00 +0000'], [str_repeat('b', 255), 'Thu, 03 Dec 2026 18:00:00 +0000']]);
        $httpClient = new MockHttpClient([new MockResponse(self::HOMEPAGE), new MockResponse($feed)]);

        $items = $this->createFetcher($httpClient)->fetch($this->createProfile(), new FetchInfo());

        $this->assertSame('sha256:' . hash('sha256', $long), $items[0]->getUniqueIdentifier());
        $this->assertSame(str_repeat('b', 255), $items[1]->getUniqueIdentifier());
    }

    public function testSkipsEntriesWithAnImplausibleDate(): void
    {
        $feed = $this->feed([
            ['zu alt', 'Mon, 01 Jan 0001 00:00:00 +0000'],
            ['zu neu', 'Fri, 31 Dec 9999 23:59:59 +0000'],
            ['gut', 'Fri, 04 Dec 2026 18:00:00 +0000'],
        ]);
        $httpClient = new MockHttpClient([new MockResponse(self::HOMEPAGE), new MockResponse($feed)]);

        $items = $this->createFetcher($httpClient)->fetch($this->createProfile(), new FetchInfo());

        $this->assertCount(1, $items);
        $this->assertSame('gut', $items[0]->getUniqueIdentifier());
    }

    public function testLoadsThePageOnlyForKeptEntries(): void
    {
        $feed = $this->feed([['a', 'Fri, 04 Dec 2026 18:00:00 +0000'], ['b', 'Thu, 03 Dec 2026 18:00:00 +0000']], 'https://8.8.8.8/tour');
        $httpClient = new MockHttpClient([
            new MockResponse(self::HOMEPAGE),
            new MockResponse($feed),
            new MockResponse('<html><body><article>Bericht</article></body></html>'),
        ]);

        $items = $this->createFetcher($httpClient)->fetch($this->createProfile()->setFetchSource(true), (new FetchInfo())->setCount(1));

        $this->assertCount(1, $items);
        $this->assertSame('<article>Bericht</article>', $items[0]->getParsedSource());
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    /** @param list<array{string, string}> $entries guid and date */
    private function feed(array $entries, string $link = 'https://example.com/tour'): string
    {
        $items = '';

        foreach ($entries as [$guid, $date]) {
            $items .= sprintf('<item><title>Tour</title><link>%s</link><guid>%s</guid><description>Text</description><pubDate>%s</pubDate></item>', $link, $guid, $date);
        }

        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Blog</title><link>https://example.com</link>'
            .'<description>Posts</description>'.$items.'</channel></rss>';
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

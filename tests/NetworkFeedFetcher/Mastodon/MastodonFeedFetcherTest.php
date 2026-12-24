<?php declare(strict_types=1);

namespace App\Tests\NetworkFeedFetcher\Mastodon;

use App\FeedFetcher\FetchInfo;
use App\Http\SafeHttpFetcher;
use App\Http\UrlGuard;
use App\Model\Item;
use App\Model\Profile;
use App\NetworkFeedFetcher\Mastodon\MastodonFeedFetcher;
use App\Serializer\SerializerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MastodonFeedFetcherTest extends KernelTestCase
{
    public function testKeepsTheRequestedNumberOfDifferentEntries(): void
    {
        $timeline = array_map(static fn (int $id): array => [
            'id' => (string) $id,
            'created_at' => '2026-12-04T18:00:00+00:00',
            'url' => 'https://8.8.8.8/@tour/' . $id,
            'content' => '<p>Tour</p>',
        ], [5, 5, 4, 3, 2, 1]);
        $httpClient = new MockHttpClient([
            new MockResponse('{"id": "1"}'),
            new MockResponse((string) json_encode($timeline)),
        ]);
        $fetcher = new MastodonFeedFetcher(
            static::getContainer()->get(SerializerInterface::class),
            new SafeHttpFetcher($httpClient, new UrlGuard()),
            new NullLogger(),
        );
        $profile = (new Profile())->setId(42)->setIdentifier('https://8.8.8.8/@tour');

        $items = $fetcher->fetch($profile, (new FetchInfo())->setCount(3));

        self::assertNull($profile->getLastFetchFailureError());
        self::assertSame(
            ['https://8.8.8.8/@tour/5', 'https://8.8.8.8/@tour/4'],
            array_map(static fn (Item $item): ?string => $item->getUniqueIdentifier(), $items),
        );
        self::assertSame('4', json_decode((string) $items[1]->getRaw(), true)['id']);
    }
}

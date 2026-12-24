<?php declare(strict_types=1);

namespace App\Tests\Unit\FeedItemPersister;

use App\BrightData\BrightDataInterface;
use App\BrightData\PostConverter as BrightDataPostConverter;
use App\Entity\Item as ItemEntity;
use App\Entity\Profile as ProfileEntity;
use App\FeedItemPersister\DoctrineFeedItemPersister;
use App\Http\SafeHttpFetcher;
use App\Http\UrlGuard;
use App\Model\Item;
use App\Model\Profile;
use App\NetworkFeedFetcher\Bluesky\EntryConverter as BlueskyEntryConverter;
use App\NetworkFeedFetcher\Homepage\EntryConverter as HomepageEntryConverter;
use App\NetworkFeedFetcher\Mastodon\EntryConverter as MastodonEntryConverter;
use App\NetworkFeedFetcher\Mastodon\Model\Status;
use App\Repository\ItemRepository;
use App\Repository\ProfileRepository;
use App\ScrapeCreators\PostConverter as ScrapeCreatorsPostConverter;
use App\Tests\Unit\BrightData\PostConverterTest as BrightDataPosts;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Feed\Reader\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;

class DoctrineFeedItemPersisterTest extends TestCase
{
    /** @var array<string, ItemEntity> stored items by unique identifier */
    private array $stored = [];

    #[DataProvider('provideConvertedItems')]
    public function testKnownItemKeepsItsFlags(Item $item): void
    {
        foreach ([[true, false], [false, true], [true, true]] as [$hidden, $deleted]) {
            $known = (new ItemEntity())->setUniqueIdentifier($item->getUniqueIdentifier())->setText('old')
                ->setHidden($hidden)->setDeleted($deleted);
            $this->stored = [$item->getUniqueIdentifier() => $known];
            $persister = $this->persister();

            $persister->persistFeedItemList([$item], null)->flush();

            self::assertSame(1, $persister->getDuplicateCount());
            self::assertSame([$item->getUniqueIdentifier() => $known], $this->stored);
            self::assertSame($item->getText(), $known->getText(), 'content is still updated');
            self::assertSame($hidden, $known->isHidden());
            self::assertSame($deleted, $known->isDeleted());
        }
    }

    #[DataProvider('provideConvertedItems')]
    public function testNewItemIsVisible(Item $item): void
    {
        $persister = $this->persister();

        $persister->persistFeedItemList([$item], null)->flush();

        self::assertSame(1, $persister->getNewCount());
        self::assertFalse($this->stored[$item->getUniqueIdentifier()]->isHidden());
        self::assertFalse($this->stored[$item->getUniqueIdentifier()]->isDeleted());
    }

    public function testNewItemTakesTheFlagsOfTheModel(): void
    {
        $persister = $this->persister();

        $persister->persistFeedItem(self::bluesky()->setHidden(true)->setDeleted(true), null);

        $entity = array_values($this->stored)[0];
        self::assertTrue($entity->isHidden());
        self::assertTrue($entity->isDeleted());
    }

    /** @return iterable<string, array{Item}> */
    public static function provideConvertedItems(): iterable
    {
        $profile = self::profile();

        yield 'homepage' => [self::homepage()];
        yield 'mastodon' => [MastodonEntryConverter::convert($profile, (new Status())
            ->setId('1')
            ->setCreatedAt(new \DateTime('2026-06-10 12:00:00'))
            ->setUrl('https://mastodon.social/@Example/1')
            ->setContent('<p>Hello world</p>'))];
        yield 'bluesky' => [self::bluesky()];

        $post = ['code' => 'DfnONvgDTop', 'taken_at' => 1794424951, 'caption' => ['text' => 'Hello'], 'user' => ['username' => 'example']];
        yield 'scrapecreators instagram' => [ScrapeCreatorsPostConverter::convertInstagram($profile, $post)];
        yield 'scrapecreators threads' => [ScrapeCreatorsPostConverter::convertThreads($profile, $post)];

        foreach ([
            BrightDataInterface::NETWORK_INSTAGRAM => BrightDataPosts::instagram(),
            BrightDataInterface::NETWORK_FACEBOOK => BrightDataPosts::facebook(),
            BrightDataInterface::NETWORK_THREADS => BrightDataPosts::threads(),
            BrightDataInterface::NETWORK_TIKTOK => BrightDataPosts::tiktok(),
        ] as $network => $row) {
            yield 'brightdata ' . $network => [BrightDataPostConverter::convert($network, 42, $row)];
        }
    }

    private static function homepage(): Item
    {
        $feed = Reader::importString(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <rss version="2.0"><channel>
                <title>Example</title><link>https://example.com/</link><description>Example</description>
                <item>
                    <guid>https://example.com/?p=1</guid><link>https://example.com/post</link>
                    <title>Post</title><description>Hello</description>
                    <pubDate>Wed, 10 Jun 2026 12:00:00 +0000</pubDate>
                </item>
            </channel></rss>
            XML);

        return (new HomepageEntryConverter(new SafeHttpFetcher(new MockHttpClient(), new UrlGuard(false))))
            ->convert(self::profile(), $feed->current());
    }

    private static function bluesky(): Item
    {
        return BlueskyEntryConverter::convert(self::profile(), ['post' => [
            'uri' => 'at://did:plc:abc123/app.bsky.feed.post/xyz789',
            'author' => ['handle' => 'test.bsky.social'],
            'record' => ['text' => 'Hello Bluesky!', 'createdAt' => '2026-07-01T12:00:00.000Z'],
        ]]);
    }

    private static function profile(): Profile
    {
        return (new Profile())->setId(42)->setIdentifier('https://example.com/');
    }

    private function persister(): DoctrineFeedItemPersister
    {
        $profileRepository = self::createStub(ProfileRepository::class);
        $profileRepository->method('find')->willReturn((new ProfileEntity())->setId(42));

        $itemRepository = self::createStub(ItemRepository::class);
        $itemRepository->method('findOneByProfileAndUniqueIdentifier')
            ->willReturnCallback(fn (ProfileEntity $profile, string $id): ?ItemEntity => $this->stored[$id] ?? null);

        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (ItemEntity $item): void {
            $this->stored[$item->getUniqueIdentifier()] = $item;
        });

        return new DoctrineFeedItemPersister($entityManager, $profileRepository, $itemRepository);
    }
}

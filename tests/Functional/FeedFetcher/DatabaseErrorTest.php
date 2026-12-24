<?php declare(strict_types=1);

namespace App\Tests\Functional\FeedFetcher;

use App\BrightData\BrightDataException;
use App\BrightData\BrightDataInterface;
use App\BrightData\BrightDataSnapshotFailedException;
use App\BrightData\SnapshotRunner;
use App\Entity\BrightDataSnapshot;
use App\Entity\Item;
use App\Entity\Network;
use App\Entity\Profile;
use App\FeedFetcher\FeedFetcher;
use App\FeedFetcher\FeedFetcherInterface;
use App\FeedFetcher\FetchInfo;
use App\Model\Item as ItemModel;
use App\Model\Profile as ProfileModel;
use App\NetworkFeedFetcher\NetworkFeedFetcherInterface;
use App\Tests\Functional\AbstractWebTestCase;
use App\Tests\Unit\BrightData\PostConverterTest;
use PHPUnit\Framework\Attributes\DataProvider;

/** A database error of one profile must not keep the others from being fetched. */
class DatabaseErrorTest extends AbstractWebTestCase
{
    private const int BROKEN = 97001;
    private const int HEALTHY = 97002;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new \DateTimeImmutable('2026-12-20 12:00:00');
        $this->entityManager()->getConnection()->executeStatement('UPDATE profile SET auto_fetch = 0');
    }

    public function testNetworkRunGoesOnAndRecordsTheError(): void
    {
        $this->profile(self::BROKEN, 'mastodon', 'https://social.example/@kaputt');
        $this->profile(self::HEALTHY, 'mastodon', 'https://social.example/@heil');
        $this->rejectItemsOfBrokenProfile();
        $calls = 0;

        $this->feedFetcher()->fetch((new FetchInfo())->addNetwork('mastodon'), static function () use (&$calls): void { ++$calls; });

        self::assertSame(1, $calls);
        self::assertStringContainsString('rejected', (string) $this->reload(self::BROKEN)->getLastFetchFailureError());
        self::assertSame(0, $this->countItems(self::BROKEN));
        self::assertNull($this->reload(self::HEALTHY)->getLastFetchFailureError());
        self::assertNotNull($this->reload(self::HEALTHY)->getLastFetchSuccessDateTime());
        self::assertSame(1, $this->countItems(self::HEALTHY));
    }

    public function testNetworkRunFailsWhenTheErrorCannotBeRecorded(): void
    {
        $this->profile(self::BROKEN, 'mastodon', 'https://social.example/@kaputt');
        $this->profile(self::HEALTHY, 'mastodon', 'https://social.example/@heil');
        $this->rejectItemsOfBrokenProfile();
        $this->trigger('BEFORE UPDATE ON profile WHEN NEW.id = ' . self::BROKEN);

        try {
            $this->feedFetcher()->fetch((new FetchInfo())->addNetwork('mastodon'), static function (): void {});
            self::fail('The run has to report the profile.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString((string) self::BROKEN, $e->getMessage());
        }

        self::assertSame(1, $this->countItems(self::HEALTHY));
    }

    public function testCollectionIsRetriedForFreeAndNeverOrderedAgain(): void
    {
        $api = $this->brightData();
        $this->profile(self::BROKEN, 'instagram_profile', 'https://www.instagram.com/criticalmassbern/');
        $this->profile(self::HEALTHY, 'facebook_page', 'https://www.facebook.com/criticalneuss');
        $third = $this->profile(97003, 'instagram_profile', 'https://www.instagram.com/bd_still/');
        $snapshots = $this->runner()->request(array_map($this->reload(...), [self::BROKEN, self::HEALTHY, $third->getId()]), $this->now);
        self::assertCount(2, $snapshots);
        $brokenId = $snapshots[0]->getId();
        $healthyId = $snapshots[1]->getId();
        $this->rejectItemsOfBrokenProfile();

        $closed = $this->runner()->collect($this->now->modify('+10 minutes'));

        self::assertCount(1, $closed, 'the other collection is imported');
        self::assertSame(BrightDataSnapshot::STATUS_IMPORTED, $this->snapshot($healthyId)->getStatus());
        self::assertSame(BrightDataSnapshot::STATUS_DELIVERED, $this->snapshot($brokenId)->getStatus());
        self::assertSame(1, $this->countItems(self::HEALTHY));
        self::assertEquals($this->now, $this->reload(97003)->getLastFetchSuccessDateTime(), 'the rest of the collection is stored');
        self::assertSame([self::BROKEN], array_keys($this->snapshot($brokenId)->getProfileUrls()));
        self::assertSame([self::HEALTHY, 97003], $this->dueIds('+10 hours'), 'only the profile that was not stored waits');

        $closed = $this->runner()->collect($this->now->modify('+25 hours'));

        self::assertCount(1, $closed);
        self::assertSame(BrightDataSnapshot::STATUS_NOT_STORED, $this->snapshot($brokenId)->getStatus());
        self::assertStringContainsString('rejected', (string) $this->reload(self::BROKEN)->getLastFetchFailureError());
        self::assertNull($this->reload(97003)->getLastFetchFailureError());
        self::assertSame([], $this->runner()->collect($this->now->modify('+26 hours')));
        self::assertSame([self::HEALTHY, 97003], $this->dueIds('+30 days'), 'posts already paid for are not ordered again');
        self::assertSame([], $this->runner()->request([$this->reload(self::BROKEN)], $this->now->modify('+30 days')));

        $this->entityManager()->getConnection()->executeStatement('DROP TRIGGER reject_item');
        self::assertSame(1, $this->runner()->reopenNotStored());
        $closed = $this->runner()->collect($this->now->modify('+30 days'));

        self::assertSame(1, $closed[0]['newItems']);
        self::assertSame(BrightDataSnapshot::STATUS_IMPORTED, $this->snapshot($brokenId)->getStatus());
        self::assertNull($this->reload(self::BROKEN)->getLastFetchFailureError());
        self::assertContains(self::BROKEN, $this->dueIds('+30 days'));
        self::assertCount(2, $api->triggered, 'collecting never orders');
    }

    public function testCollectionIsImportedOnceTheErrorIsGone(): void
    {
        $api = $this->brightData();
        $this->profile(self::BROKEN, 'instagram_profile', 'https://www.instagram.com/criticalmassbern/');
        $this->runner()->request([$this->reload(self::BROKEN)], $this->now);
        $this->rejectItemsOfBrokenProfile();
        self::assertSame([], $this->runner()->collect($this->now->modify('+10 minutes')));

        $this->entityManager()->getConnection()->executeStatement('DROP TRIGGER reject_item');
        $closed = $this->runner()->collect($this->now->modify('+20 minutes'));

        self::assertSame(1, $closed[0]['newItems']);
        self::assertSame(1, $this->countItems(self::BROKEN));
        self::assertNull($this->reload(self::BROKEN)->getLastFetchFailureError());
        self::assertCount(1, $api->triggered);
    }

    /** @return iterable<string, array{?\Throwable}> null: Bright Data answers, but the collection is not ready */
    public static function brightDataOutages(): iterable
    {
        yield 'no answer' => [new BrightDataException('HTTP 503: unavailable')];
        yield 'not ready' => [null];
    }

    #[DataProvider('brightDataOutages')]
    public function testPaidCollectionStaysBlockedWhenBrightDataFailsAsItIsGivenUp(?\Throwable $outage): void
    {
        $api = $this->brightData();
        $id = $this->collectionThatCannotBeStored();
        $this->entityManager()->getConnection()->executeStatement('DROP TRIGGER reject_item');
        $this->outage($api, $outage);

        self::assertCount(1, $this->runner()->collect($this->now->modify('+25 hours')));

        self::assertSame(BrightDataSnapshot::STATUS_NOT_STORED, $this->snapshot($id)->getStatus());
        self::assertSame([], $this->dueIds('+30 days'));
        self::assertCount(1, $api->triggered);
    }

    #[DataProvider('brightDataOutages')]
    public function testPaidCollectionStaysBlockedWhenBrightDataFailsDuringTheRetry(?\Throwable $outage): void
    {
        $api = $this->brightData();
        $id = $this->collectionThatCannotBeStored();
        $this->runner()->collect($this->now->modify('+25 hours'));
        self::assertSame(BrightDataSnapshot::STATUS_NOT_STORED, $this->snapshot($id)->getStatus());
        $this->entityManager()->getConnection()->executeStatement('DROP TRIGGER reject_item');
        $this->outage($api, $outage);

        self::assertSame(1, $this->runner()->reopenNotStored());
        $this->runner()->collect($this->now->modify('+26 hours'));

        self::assertSame(BrightDataSnapshot::STATUS_NOT_STORED, $this->snapshot($id)->getStatus());
        self::assertSame([], $this->dueIds('+30 days'));

        $api->error = null;
        $api->ready = true;
        self::assertSame(1, $this->runner()->reopenNotStored(), 'the retry can be repeated');
        self::assertSame(1, $this->runner()->collect($this->now->modify('+27 hours'))[0]['newItems']);
        self::assertSame(BrightDataSnapshot::STATUS_IMPORTED, $this->snapshot($id)->getStatus());
        self::assertCount(1, $api->triggered, 'nothing is ordered twice');
    }

    public function testPaidCollectionThatBrightDataReportsAsFailedReleasesItsProfile(): void
    {
        $api = $this->brightData();
        $id = $this->collectionThatCannotBeStored();
        $api->error = new BrightDataSnapshotFailedException('failed');

        $this->runner()->collect($this->now->modify('+20 minutes'));

        self::assertSame(BrightDataSnapshot::STATUS_FAILED, $this->snapshot($id)->getStatus());
        self::assertSame([self::BROKEN], $this->dueIds('+10 hours'));
    }

    public function testFetchButtonReportsTheError(): void
    {
        $this->profile(self::BROKEN, 'mastodon', 'https://social.example/@kaputt');
        $this->client->disableReboot();
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/profiles/' . self::BROKEN);
        $token = $crawler->filter('[data-profile-fetch-token-value]')->attr('data-profile-fetch-token-value');
        $this->feedFetcher();
        $this->rejectItemsOfBrokenProfile();

        $this->client->xmlHttpRequest('POST', '/profiles/' . self::BROKEN . '/fetch', ['_token' => $token]);

        self::assertResponseStatusCodeSame(500);
        self::assertJson((string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('rejected', (string) $this->reload(self::BROKEN)->getLastFetchFailureError());
    }

    /** Requests one collection and loads it once while the database rejects its post. */
    private function collectionThatCannotBeStored(): ?int
    {
        $this->profile(self::BROKEN, 'instagram_profile', 'https://www.instagram.com/criticalmassbern/');
        $id = $this->runner()->request([$this->reload(self::BROKEN)], $this->now)[0]->getId();
        $this->rejectItemsOfBrokenProfile();
        self::assertSame([], $this->runner()->collect($this->now->modify('+10 minutes')));

        return $id;
    }

    /** @param BrightDataInterface&object{error: ?\Throwable, ready: bool} $api */
    private function outage(BrightDataInterface $api, ?\Throwable $error): void
    {
        $api->error = $error;
        $api->ready = false;
    }

    private function rejectItemsOfBrokenProfile(): void
    {
        $this->trigger('BEFORE INSERT ON item WHEN NEW.profile_id = ' . self::BROKEN, 'reject_item');
    }

    private function trigger(string $condition, string $name = 'reject_profile'): void
    {
        $this->entityManager()->getConnection()->executeStatement(sprintf("CREATE TRIGGER %s %s BEGIN SELECT RAISE(ABORT, 'rejected'); END", $name, $condition));
    }

    /** The real fetcher, reading one post per profile without a request. */
    private function feedFetcher(): FeedFetcher
    {
        $feedFetcher = static::getContainer()->get(FeedFetcherInterface::class);
        self::assertInstanceOf(FeedFetcher::class, $feedFetcher);

        $stub = new class implements NetworkFeedFetcherInterface {
            public function fetch(ProfileModel $profile, FetchInfo $fetchInfo): array
            {
                return [(new ItemModel())->setProfileId((int) $profile->getId())->setUniqueIdentifier('1')
                    ->setPermalink('https://social.example/1')->setText('Text')->setDateTime(new \DateTime('2026-12-20'))];
            }

            public function supports(ProfileModel $profile): bool
            {
                return true;
            }

            public function supportsNetwork(string $network): bool
            {
                return true;
            }

            public function getNetworkIdentifier(): string
            {
                return 'mastodon';
            }
        };
        (new \ReflectionProperty(FeedFetcher::class, 'networkFetcherList'))->setValue($feedFetcher, [$stub]);

        return $feedFetcher;
    }

    /** @return BrightDataInterface&object{triggered: list<string>, error: ?\Throwable, ready: bool} */
    private function brightData(): BrightDataInterface
    {
        $api = new class implements BrightDataInterface {
            /** @var list<string> */
            public array $triggered = [];
            public ?\Throwable $error = null;
            public bool $ready = true;

            public function trigger(string $network, array $inputs): string
            {
                $this->triggered[] = $network;

                return $network;
            }

            public function isReady(string $snapshotId): bool
            {
                $this->error && throw $this->error;

                return $this->ready;
            }

            public function download(string $snapshotId): array
            {
                return $snapshotId === BrightDataInterface::NETWORK_FACEBOOK ? [PostConverterTest::facebook()] : [
                    PostConverterTest::instagram(),
                    ['input' => ['url' => 'https://www.instagram.com/bd_still/'], 'error' => 'There are no public posts in the profile for the specified period'],
                ];
            }
        };
        static::getContainer()->set(BrightDataInterface::class, $api);

        return $api;
    }

    private function runner(): SnapshotRunner
    {
        return static::getContainer()->get(SnapshotRunner::class);
    }

    /** @return list<int> */
    private function dueIds(string $offset): array
    {
        return array_map(static fn (Profile $profile): int => (int) $profile->getId(), $this->runner()->findDue($this->now->modify($offset)));
    }

    private function profile(int $id, string $network, string $identifier): Profile
    {
        $em = $this->entityManager();
        $profile = (new Profile())->setId($id)->setIdentifier($identifier)->setAutoFetch(true)->setCreatedAt($this->now)
            ->setNetwork($em->getRepository(Network::class)->findOneBy(['identifier' => $network]));
        $em->persist($profile);
        $em->flush();

        return $profile;
    }

    private function reload(int $id): Profile
    {
        $profile = $this->entityManager()->find(Profile::class, $id);
        self::assertNotNull($profile);

        return $profile;
    }

    private function snapshot(?int $id): BrightDataSnapshot
    {
        $snapshot = $this->entityManager()->find(BrightDataSnapshot::class, $id);
        self::assertNotNull($snapshot);
        $this->entityManager()->refresh($snapshot);

        return $snapshot;
    }

    private function countItems(int $profileId): int
    {
        return $this->entityManager()->getRepository(Item::class)->count(['profile' => $profileId]);
    }
}

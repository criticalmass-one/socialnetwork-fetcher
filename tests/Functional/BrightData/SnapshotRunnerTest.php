<?php declare(strict_types=1);

namespace App\Tests\Functional\BrightData;

use App\BrightData\BrightDataException;
use App\BrightData\BrightDataInterface;
use App\BrightData\BrightDataSnapshotFailedException;
use App\BrightData\InvalidInputException;
use App\BrightData\SnapshotRunner;
use App\Entity\BrightDataSnapshot;
use App\Entity\Item;
use App\Entity\Network;
use App\Entity\Profile;
use App\FeedFetcher\FeedFetcherInterface;
use App\FeedFetcher\FetchInfo;
use App\Tests\Functional\AbstractWebTestCase;
use App\Tests\Unit\BrightData\PostConverterTest;

class SnapshotRunnerTest extends AbstractWebTestCase
{
    private BrightDataInterface $api;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new \DateTimeImmutable('2026-12-20 12:00:00');
        $this->api = new class implements BrightDataInterface {
            public array $triggered = [];
            public bool $ready = true;
            public ?array $records = [];
            public ?\Throwable $error = null;
            public array $invalid = [];

            public function trigger(string $network, array $inputs): string
            {
                $this->triggered[] = [$network, $inputs];
                $this->error && throw $this->error;

                foreach (array_intersect(array_column($inputs, 'url'), $this->invalid) as $url) {
                    throw new InvalidInputException($url, 'Adresse nicht angenommen: url');
                }

                return 'sd_' . count($this->triggered);
            }

            public function isReady(string $snapshotId): bool
            {
                $this->error && throw $this->error;

                return $this->ready;
            }

            public function download(string $snapshotId): ?array
            {
                return $this->records;
            }
        };
        static::getContainer()->set(BrightDataInterface::class, $this->api);
    }

    public function testRequestsOnceWithAStartDateBeforeTheLastSuccess(): void
    {
        $profile = $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/bd_eins/');
        $profile->setLastFetchSuccessDateTime(new \DateTimeImmutable('2026-11-18 06:00'));
        $this->entityManager()->flush();

        $this->runner()->request($this->due(), $this->now);

        self::assertCount(1, $this->api->triggered);
        self::assertSame('2026-11-17', $this->api->triggered[0][1][0]['since']->format('Y-m-d'));
        self::assertSame([], $this->due(), 'waits for its result');
        self::assertSame([], $this->runner()->request([$profile], $this->now), 'nothing is ordered twice');
        self::assertCount(1, $this->api->triggered);
    }

    public function testPostsWeAlreadyHaveAreExcluded(): void
    {
        $profile = $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/bd_bekannt/');
        $profile->setLastFetchSuccessDateTime(new \DateTimeImmutable('2026-12-19 12:00'));

        foreach (['Dg84X8xBfOR' => '2026-12-19 08:00', 'Dge-ZNUDfn7' => '2026-12-17 09:00', 'DgKcHGbjczV' => '2026-11-25 11:00'] as $code => $date) {
            $this->entityManager()->persist((new Item())->setProfile($profile)->setUniqueIdentifier('https://www.instagram.com/p/' . $code)
                ->setPermalink('https://www.instagram.com/p/' . $code)->setText('')->setDateTime(new \DateTimeImmutable($date)));
        }
        $this->entityManager()->flush();

        $this->runner()->request([$profile], $this->now);

        $exclude = $this->api->triggered[0][1][0]['exclude'];
        sort($exclude);
        self::assertSame(['4043943926590994939', '4052361701126173585'], $exclude, 'only from the requested period, plus a day');
    }

    public function testOnlySwitchedProfilesWhoseIntervalIsOverAreDue(): void
    {
        $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/bd_rss/')->setFetchProvider(null);
        $this->profile(97002, 'instagram_profile', 'https://www.instagram.com/bd_aus/')->setAutoFetch(false);
        $this->profile(97003, 'instagram_profile', 'https://www.instagram.com/bd_frisch/')->setLastFetchFailureDateTime($this->now->modify('-2 hours'));
        $this->profile(97004, 'instagram_profile', 'https://www.instagram.com/bd_gestern/')->setLastFetchSuccessDateTime($this->now->modify('-1435 minutes'));
        $this->profile(97005, 'instagram_profile', 'https://www.instagram.com/bd_intervall/')
            ->setFetchMode('interval')->setFetchIntervalHours(48)->setLastFetchSuccessDateTime($this->now->modify('-30 hours'));
        $this->entityManager()->flush();

        self::assertSame([97004], array_map(static fn (Profile $p) => $p->getId(), $this->due()));
    }

    public function testImportDistinguishesQuietFromBrokenProfiles(): void
    {
        $bern = $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/criticalmassbern/');
        $quiet = $this->profile(97002, 'instagram_profile', 'https://www.instagram.com/bd_still/');
        $private = $this->profile(97003, 'instagram_profile', 'https://www.instagram.com/bd_privat/');
        $missing = $this->profile(97004, 'instagram_profile', 'https://www.instagram.com/bd_fehlt/');
        $bern->setSavePhotos(true)->setLastFetchFailureError('alt')->setLastFetchFailureDateTime(new \DateTimeImmutable('2026-12-01'));
        $this->entityManager()->flush();
        $this->runner()->request($this->due(), $this->now);

        $this->api->records = [
            PostConverterTest::instagram(),
            ['input' => ['url' => 'https://www.instagram.com/bd_still/'], 'error' => 'There are no public posts in the profile for the specified period', 'error_code' => 'dead_page'],
            ['input' => ['url' => 'https://www.instagram.com/bd_privat/'], 'error' => 'This profile is private', 'error_code' => 'dead_page'],
        ];
        $closed = $this->runner()->collect($this->now->modify('+10 minutes'));

        self::assertSame(1, $closed[0]['newItems']);
        self::assertSame(BrightDataSnapshot::STATUS_IMPORTED, $closed[0]['snapshot']->getStatus());
        self::assertSame(3, $closed[0]['snapshot']->getRecords());

        self::assertEquals($this->now, $bern->getLastFetchSuccessDateTime(), 'time of the request');
        self::assertNull($bern->getLastFetchFailureError());
        self::assertSame('pending', $this->items($bern)[0]->getMediaStatus());
        self::assertEquals($this->now, $quiet->getLastFetchSuccessDateTime());
        self::assertNull($quiet->getLastFetchFailureError());
        self::assertSame('Bright Data: This profile is private', $private->getLastFetchFailureError());
        self::assertNull($private->getLastFetchSuccessDateTime());
        self::assertSame('Bright Data: keine Antwort für dieses Profil', $missing->getLastFetchFailureError());
    }

    public function testPostRowsFindAProfileWithoutWww(): void
    {
        // Real case: Bright Data names the profile https://www.instagram.com/criticalmassantwerpen/ in post rows.
        $profile = $this->profile(97001, 'instagram_profile', 'https://instagram.com/criticalmassbern');
        $this->runner()->request([$profile], $this->now);
        $this->api->records = [PostConverterTest::instagram()];

        $closed = $this->runner()->collect($this->now);

        self::assertSame(1, $closed[0]['newItems']);
        self::assertNull($profile->getLastFetchFailureError());
    }

    public function testThreadsAndTikTokUpdateTheirRssAppItems(): void
    {
        $threads = $this->profile(97001, 'threads_profile', 'https://www.threads.com/@criticalmassmelb');
        $tiktok = $this->profile(97002, 'tiktok', 'https://www.tiktok.com/@anna_bauseneick_mdl');

        foreach ([[$threads, 'https://threads.net/@criticalmassmelb/post/DgykLDSDZep', '2026-12-11 01:38:06'], [$tiktok, 'https://www.tiktok.com/@anna_bauseneick_mdl/video/7720703425071041825', '2026-12-18 17:52:39']] as [$profile, $url, $date]) {
            $this->entityManager()->persist((new Item())->setProfile($profile)->setUniqueIdentifier($url)->setPermalink($url)
                ->setText('alt')->setDateTime(new \DateTimeImmutable($date)));
        }
        $this->entityManager()->flush();

        $snapshots = $this->runner()->request($this->due(), $this->now);
        self::assertCount(2, $snapshots, 'one collection per network');
        $this->api->records = [PostConverterTest::threads(), PostConverterTest::tiktok()];
        $closed = $this->runner()->collect($this->now);

        self::assertSame([0, 0], array_column($closed, 'newItems'));
        self::assertSame('Her name was Yukako.', $this->items($threads)[0]->getText());
        self::assertSame('Lichterglanz vor dem Rathaus', $this->items($tiktok)[0]->getText());
        self::assertNull($threads->getLastFetchFailureError());
        self::assertNull($tiktok->getLastFetchFailureError());
    }

    public function testFacebookPostFromRssAppIsUpdatedInsteadOfDuplicated(): void
    {
        $profile = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/criticalneuss');
        $old = (new Item())->setProfile($profile)->setUniqueIdentifier('https://m.facebook.com/criticalneuss/posts/pfbidAlt')
            ->setPermalink('https://m.facebook.com/criticalneuss/posts/pfbidAlt')->setText('alt')->setHidden(true)->setDeleted(true)
            ->setDateTime(new \DateTimeImmutable('2026-12-19 20:10:43'));
        $this->entityManager()->persist($old);
        $this->entityManager()->flush();

        $this->api->records = [
            PostConverterTest::facebook(),
            // Another post of the same second must not be folded into the first one.
            PostConverterTest::facebook(['post_id' => '42', 'url' => 'https://www.facebook.com/criticalneuss/posts/pfbidZwei']),
        ];

        foreach ([1, 2] as $run) {
            $this->runner()->request([$profile], $this->now);
            $this->runner()->collect($this->now);

            self::assertCount(2, $this->items($profile), 'run ' . $run);
        }

        self::assertSame('Lesenswert', $old->getText());
        self::assertSame('https://m.facebook.com/criticalneuss/posts/pfbidAlt', $old->getPermalink());
        self::assertTrue($old->isHidden(), 'hidden by hand stays hidden');
        self::assertTrue($old->isDeleted(), 'deleted by hand stays deleted');
    }

    public function testUnfinishedCollectionStaysOpenUntilItIsTooOld(): void
    {
        $profile = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/bd_lang');
        $this->runner()->request([$profile], $this->now);
        $this->api->ready = false;

        self::assertSame([], $this->runner()->collect($this->now->modify('+1 hour')));

        $this->api->error = new BrightDataException('HTTP 503');
        self::assertSame([], $this->runner()->collect($this->now->modify('+2 hours')));

        $closed = $this->runner()->collect($this->now->modify('+25 hours'));
        self::assertSame(BrightDataSnapshot::STATUS_FAILED, $closed[0]['snapshot']->getStatus());
        self::assertSame('Bright Data: HTTP 503', $profile->getLastFetchFailureError());
    }

    public function testFailedCollectionMarksItsProfiles(): void
    {
        $profile = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/bd_kaputt');
        $this->runner()->request([$profile], $this->now);
        $this->api->error = new BrightDataSnapshotFailedException('failed');

        $this->runner()->collect($this->now);

        self::assertSame('Bright Data: failed', $profile->getLastFetchFailureError());
    }

    public function testRejectedRequestWaitsForTheNextInterval(): void
    {
        $profile = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/bd_konto');
        $twitter = $this->profile(97002, 'twitter', 'https://x.com/bd');
        $this->api->error = new BrightDataException('HTTP 400: Customer is not active');

        $snapshots = $this->runner()->request($this->due(), $this->now);

        self::assertSame(BrightDataSnapshot::STATUS_FAILED, $snapshots[0]->getStatus());
        self::assertStringContainsString('not active', $profile->getLastFetchFailureError());
        self::assertStringContainsString('nicht unterstützt', $twitter->getLastFetchFailureError());
        self::assertSame([], $this->due());
    }

    public function testAnInvalidAddressCostsOnlyItsOwnProfile(): void
    {
        $good = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/bd_gut');
        $bad = $this->profile(97002, 'facebook_page', 'https://www.facebook.com/bd_kaputt');
        $alsoBad = $this->profile(97003, 'facebook_page', 'https://www.facebook.com/bd_auch');
        $this->api->invalid = ['https://www.facebook.com/bd_kaputt', 'https://www.facebook.com/bd_auch'];

        $snapshots = $this->runner()->request([$good, $bad, $alsoBad], $this->now);

        self::assertCount(3, $this->api->triggered);
        self::assertSame(BrightDataSnapshot::STATUS_RUNNING, $snapshots[0]->getStatus());
        self::assertSame([97001 => 'https://www.facebook.com/bd_gut'], $snapshots[0]->getProfileUrls());
        self::assertNull($good->getLastFetchFailureError());
        self::assertSame('Bright Data: Adresse nicht angenommen: url', $bad->getLastFetchFailureError());
        self::assertEquals($this->now, $alsoBad->getLastFetchFailureDateTime());
    }

    public function testARequestWithOnlyInvalidAddressesFails(): void
    {
        $bad = $this->profile(97001, 'facebook_page', 'https://www.facebook.com/bd_kaputt');
        $this->api->invalid = ['https://www.facebook.com/bd_kaputt'];

        $snapshots = $this->runner()->request([$bad], $this->now);

        self::assertCount(1, $this->api->triggered);
        self::assertSame(BrightDataSnapshot::STATUS_FAILED, $snapshots[0]->getStatus());
        self::assertSame('Bright Data: Adresse nicht angenommen: url', $bad->getLastFetchFailureError());
    }

    public function testAnswersFindAProfileSavedWithShareParameters(): void
    {
        $profile = $this->profile(97001, 'instagram_profile', 'http://instagram.com/bd_still?igsh=abc');
        $this->runner()->request([$profile], $this->now);
        self::assertSame('https://www.instagram.com/bd_still', $this->api->triggered[0][1][0]['url']);
        $this->api->records = [['input' => ['url' => 'https://www.instagram.com/bd_still'], 'error' => 'There are no public posts in the profile for the specified period']];

        $this->runner()->collect($this->now->modify('+10 minutes'));

        self::assertNull($profile->getLastFetchFailureError());
        self::assertEquals($this->now, $profile->getLastFetchSuccessDateTime());
    }

    public function testNetworkRunLeavesTheProfileAlone(): void
    {
        $profile = $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/bd_fremd/');
        $this->entityManager()->getConnection()->executeStatement('UPDATE profile SET auto_fetch = 0 WHERE id <> 97001');
        $calls = 0;

        static::getContainer()->get(FeedFetcherInterface::class)->fetch(
            (new FetchInfo())->addNetwork('instagram_profile'),
            static function () use (&$calls): void { ++$calls; },
        );

        self::assertSame(0, $calls);
        self::assertNull($profile->getLastFetchFailureDateTime());
    }

    public function testFetchButtonPlacesARequest(): void
    {
        $this->profile(97001, 'instagram_profile', 'https://www.instagram.com/bd_knopf/');
        $this->client->disableReboot();
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/profiles/97001');
        self::assertSelectorTextContains('body', 'Bright Data');
        $token = $crawler->filter('[data-profile-fetch-token-value]')->attr('data-profile-fetch-token-value');

        $this->client->xmlHttpRequest('POST', '/profiles/97001/fetch', ['_token' => $token]);
        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->api->triggered);

        $this->client->xmlHttpRequest('POST', '/profiles/97001/fetch', ['_token' => $token]);
        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->api->triggered);
    }

    private function profile(int $id, string $network, string $identifier): Profile
    {
        $em = $this->entityManager();
        $networkEntity = $em->getRepository(Network::class)->findOneBy(['identifier' => $network]);

        if ($networkEntity === null) {
            // The fixtures predate TikTok.
            $networkEntity = (new Network())->setIdentifier($network)->setName($network)->setIcon('')->setBackgroundColor('')->setTextColor('')->setProfileUrlPattern('#.#');
            $em->persist($networkEntity);
        }

        $profile = (new Profile())->setId($id)->setIdentifier($identifier)->setNetwork($networkEntity)
            ->setAutoFetch(true)->setFetchProvider(Profile::FETCH_PROVIDER_BRIGHTDATA);
        $em->persist($profile);
        $em->flush();

        return $profile;
    }

    private function runner(): SnapshotRunner
    {
        return static::getContainer()->get(SnapshotRunner::class);
    }

    /** @return list<Profile> */
    private function due(): array
    {
        return $this->runner()->findDue($this->now);
    }

    /** @return list<Item> */
    private function items(Profile $profile): array
    {
        return $this->entityManager()->getRepository(Item::class)->findBy(['profile' => $profile], ['id' => 'ASC']);
    }
}

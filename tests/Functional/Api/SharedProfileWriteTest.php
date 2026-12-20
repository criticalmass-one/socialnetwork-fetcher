<?php declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Entity\Item;
use App\Entity\Profile;
use App\Tests\Functional\AbstractApiTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/** 90001 is linked to clients A and B, 90002 only to A, 90003 only to B. */
class SharedProfileWriteTest extends AbstractApiTestCase
{
    /** @return iterable<string, array{string, string, string, string}> */
    public static function profileWrites(): iterable
    {
        yield 'patch' => ['PATCH', '', 'application/merge-patch+json', '{"autoFetch": false}'];
        yield 'put' => ['PUT', '', 'application/ld+json', '{"identifier": "https://mastodon.social/@hijacked"}'];
        yield 'change identifier' => ['POST', '/change-identifier', 'application/ld+json', '{"identifier": "https://mastodon.social/@hijacked"}'];
    }

    #[DataProvider('profileWrites')]
    public function testSharedProfileCannotBeChangedByOneClient(string $method, string $suffix, string $type, string $body): void
    {
        $this->requestAsClientA($method, '/api/profiles/90001' . $suffix, ['headers' => ['Content-Type' => $type], 'body' => $body]);
        self::assertResponseStatusCodeSame(403);

        $profile = $this->em()->getRepository(Profile::class)->find(90001);
        self::assertSame('https://mastodon.social/@shared', $profile->getIdentifier());
        self::assertTrue($profile->isAutoFetch());
    }

    public function testItemsCanOnlyBeWrittenInAnExclusiveProfile(): void
    {
        $item = static fn (int $profileId): array => ['json' => [
            'profile' => '/api/profiles/' . $profileId,
            'uniqueIdentifier' => 'written-by-a',
            'permalink' => 'https://example.com/1',
            'text' => 'Written by A',
            'dateTime' => '2026-12-01T10:00:00+00:00',
        ]];

        $this->requestAsClientA('POST', '/api/items', $item(90001));
        self::assertResponseStatusCodeSame(403);

        $response = $this->requestAsClientA('POST', '/api/items', $item(90003));
        self::assertContains($response->getStatusCode(), [400, 403, 404]);

        $created = $this->requestAsClientA('POST', '/api/items', $item(90002))->toArray();
        self::assertResponseStatusCodeSame(201);

        // Nor can an own item be moved into a shared profile.
        $this->requestAsClientA('PUT', '/api/items/' . $created['id'], $item(90001));
        self::assertResponseStatusCodeSame(403);

        $sharedItem = $this->em()->getRepository(Item::class)->findOneBy(['uniqueIdentifier' => 'shared-item-1']);
        $this->requestAsClientA('PUT', '/api/items/' . $sharedItem->getId(), $item(90001));
        self::assertResponseStatusCodeSame(403);
        $this->requestAsClientA('PUT', '/api/items/' . $sharedItem->getId(), $item(90002));
        self::assertResponseStatusCodeSame(403);

        self::assertCount(1, $this->em()->getRepository(Item::class)->findBy(['uniqueIdentifier' => 'written-by-a']));
    }

    public function testRssAppFeedIdCannotBeSetThroughTheApi(): void
    {
        $this->requestAsClientA('PATCH', '/api/profiles/90002', [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'body' => '{"rssAppFeedId": "fixture-feed-shared"}',
        ]);

        self::assertNull($this->em()->getRepository(Profile::class)->find(90002)->getRssAppFeedId());
    }

    public function testCookieUploadIsLimitedToTheConfiguredClient(): void
    {
        $body = ['headers' => ['Content-Type' => 'text/plain'], 'body' => ".instagram.com\tTRUE\t/\tTRUE\t0\tname\tvalue"];

        $this->requestAsClientB('PUT', '/api/yt-dlp-cookies', $body);
        self::assertResponseStatusCodeSame(403);

        // Allowed client: gets past the check, no file is configured in tests.
        $this->requestAsClientA('PUT', '/api/yt-dlp-cookies', $body);
        self::assertResponseStatusCodeSame(503);
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $em->clear();

        return $em;
    }
}

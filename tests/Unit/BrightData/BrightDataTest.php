<?php declare(strict_types=1);

namespace App\Tests\Unit\BrightData;

use App\BrightData\BrightData;
use App\BrightData\BrightDataException;
use App\BrightData\BrightDataSnapshotFailedException;
use App\BrightData\InvalidInputException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class BrightDataTest extends TestCase
{
    #[DataProvider('networks')]
    public function testTriggerLimitsPostsAndDates(string $network, string $expectedQuery): void
    {
        $response = new MockResponse('{"snapshot_id":"sd_1"}');
        $id = (new BrightData(new MockHttpClient($response), 'geheim'))->trigger($network, [[
            'url' => 'https://example.com/a',
            'since' => new \DateTimeImmutable('2026-11-18'),
            'until' => new \DateTimeImmutable('2026-12-20'),
        ]]);

        self::assertSame('sd_1', $id);
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame($expectedQuery, parse_url($response->getRequestUrl(), PHP_URL_QUERY));
        self::assertContains('Authorization: Bearer geheim', $response->getRequestOptions()['headers']);
        self::assertSame(
            [['url' => 'https://example.com/a', 'num_of_posts' => 100, 'start_date' => '11-18-2026', 'end_date' => '12-20-2026']],
            json_decode($response->getRequestOptions()['body'], true),
        );
    }

    public static function networks(): iterable
    {
        yield ['instagram_profile', 'dataset_id=gd_lk5ns7kz21pck8jpis&type=discover_new&discover_by=url&limit_per_input=100&include_errors=true'];
        yield ['facebook_page', 'dataset_id=gd_lkaxegm826bjpoo9m5&include_errors=true'];
        yield ['tiktok', 'dataset_id=gd_lu702nij2f790tmv9h&type=discover_new&discover_by=profile_url&include_errors=true'];
    }

    public function testThreadsSendsOnlyProfileUrlAndDates(): void
    {
        $response = new MockResponse('{"snapshot_id":"sd_1"}');
        (new BrightData(new MockHttpClient($response), 'geheim'))->trigger('threads_profile', [[
            'url' => 'https://www.threads.com/@a',
            'since' => new \DateTimeImmutable('2026-11-18'),
            'until' => new \DateTimeImmutable('2026-12-20'),
            'exclude' => ['x'],
        ]]);

        self::assertSame('dataset_id=gd_md75myxy14rihbjksa&type=discover_new&discover_by=profile&include_errors=true', parse_url($response->getRequestUrl(), PHP_URL_QUERY));
        // Bright Data rejects url, num_of_posts and posts_to_not_include for this dataset.
        self::assertSame(
            [['profile_url' => 'https://www.threads.com/@a', 'start_date' => '11-18-2026', 'end_date' => '12-20-2026']],
            json_decode($response->getRequestOptions()['body'], true),
        );
    }

    public function testProgress(): void
    {
        $api = $this->api(new MockResponse('{"status":"running"}'), new MockResponse('{"status":"ready"}'));

        self::assertFalse($api->isReady('sd_1'));
        self::assertTrue($api->isReady('sd_1'));
    }

    public function testFailedCollectionIsFinal(): void
    {
        $this->expectException(BrightDataSnapshotFailedException::class);
        $this->api(new MockResponse('{"status":"failed"}'))->isReady('sd_1');
    }

    public function testDownloadWaitsWhileTheFileIsBuilt(): void
    {
        $api = $this->api(
            new MockResponse('{"status":"building"}', ['http_code' => 202]),
            new MockResponse('[{"url":"a"}]'),
        );

        self::assertNull($api->download('sd_1'));
        self::assertSame([['url' => 'a']], $api->download('sd_1'));
    }

    public function testPlainTextErrorIsPassedOn(): void
    {
        $this->expectException(BrightDataException::class);
        $this->expectExceptionMessage('HTTP 400: Customer is not active');
        $this->api(new MockResponse('Customer is not active', ['http_code' => 400]))->isReady('sd_1');
    }

    public function testARejectedAddressIsNamed(): void
    {
        $body = json_encode(['error' => 'Invalid input provided', 'code' => 'validation_error', 'type' => 'validation',
            'line' => '{"url":"http://instagram.com/a","num_of_posts":100}', 'index' => 60, 'errors' => [['url', 'Value should match pattern ^https://']]]);

        try {
            $this->api(new MockResponse($body, ['http_code' => 400]))->trigger('instagram_profile', []);
            self::fail('not rejected');
        } catch (InvalidInputException $e) {
            self::assertSame('http://instagram.com/a', $e->url);
            self::assertStringContainsString('Value should match pattern ^https://', $e->getMessage());
        }
    }

    public function testMissingKey(): void
    {
        $this->expectExceptionMessage('BRIGHTDATA_API_KEY');
        (new BrightData(new MockHttpClient()))->isReady('sd_1');
    }

    private function api(MockResponse ...$responses): BrightData
    {
        return new BrightData(new MockHttpClient($responses), 'geheim');
    }

    public function testKnownPostsAreExcludedAsStrings(): void
    {
        $response = new MockResponse('{"snapshot_id":"sd_1"}');
        (new BrightData(new MockHttpClient($response), 'geheim'))->trigger('instagram_profile', [[
            'url' => 'https://example.com/a',
            'since' => new \DateTimeImmutable('2026-11-18'),
            'until' => new \DateTimeImmutable('2026-12-20'),
            'exclude' => ['4052361701126173585'],
        ]]);

        self::assertStringContainsString('"posts_to_not_include":["4052361701126173585"]', $response->getRequestOptions()['body']);
    }
}

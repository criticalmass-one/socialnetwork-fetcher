<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ImportProfilesCommand;
use App\Entity\Network;
use App\Repository\NetworkRepository;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

class ImportProfilesCommandTest extends TestCase
{
    public function testEveryPageIsRequestedWithTheServiceToken(): void
    {
        $responses = [self::page(1), self::page(2)];

        $tester = $this->tester('secret', $responses);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('2 erstellt', $tester->getDisplay());

        foreach ($responses as $response) {
            $options = $response->getRequestOptions();
            self::assertStringStartsWith('https://example.com/api/socialnetwork-profiles?', $response->getRequestUrl());
            self::assertSame(['X-Criticalmass-Token: secret'], $options['normalized_headers']['x-criticalmass-token']);
            self::assertSame(0, $options['max_redirects']);
        }
    }

    public function testWithoutTokenNoHeaderIsSent(): void
    {
        $response = new JsonMockResponse(['data' => []]);

        $this->tester('', [$response])->execute([]);

        self::assertArrayNotHasKey('x-criticalmass-token', $response->getRequestOptions()['normalized_headers']);
    }

    /** @return iterable<string, array{int}> */
    public static function refusedStatusCodes(): iterable
    {
        yield 'no token' => [401];
        yield 'redirect' => [301];
    }

    #[DataProvider('refusedStatusCodes')]
    public function testRefusedReadFailsTheImport(int $status): void
    {
        $tester = $this->tester('secret', [new JsonMockResponse(['data' => []], ['http_code' => $status])]);

        try {
            $tester->execute([]);
            self::fail('Expected an HTTP exception');
        } catch (HttpExceptionInterface $e) {
            self::assertStringContainsString((string) $status, $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    private static function page(int $id): JsonMockResponse
    {
        return new JsonMockResponse([
            'data' => [['id' => $id, 'network' => 'mastodon', 'identifier' => 'https://example.social/@'.$id]],
            'meta' => ['totalPages' => 2],
        ]);
    }

    /** @param list<JsonMockResponse> $responses */
    private function tester(string $token, array $responses): CommandTester
    {
        $networkRepository = self::createStub(NetworkRepository::class);
        $networkRepository->method('findAll')->willReturn([(new Network())->setIdentifier('mastodon')]);

        return new CommandTester(new ImportProfilesCommand(
            new MockHttpClient($responses),
            self::createStub(EntityManagerInterface::class),
            $networkRepository,
            self::createStub(ProfileRepository::class),
            'example.com',
            $token,
        ));
    }
}

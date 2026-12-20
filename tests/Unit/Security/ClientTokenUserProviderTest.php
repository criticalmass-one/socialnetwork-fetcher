<?php declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\Client;
use App\Repository\ClientRepository;
use App\Security\ClientTokenUserProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

class ClientTokenUserProviderTest extends TestCase
{
    public function testLoadUserByIdentifierReturnsClient(): void
    {
        $client = new Client();
        $client->setToken('valid-token');

        $repository = $this->createMock(ClientRepository::class);
        $repository->expects($this->once())->method('findOneByToken')->with('valid-token')->willReturn($client);

        $provider = new ClientTokenUserProvider($repository);

        $this->assertSame($client, $provider->loadUserByIdentifier('valid-token'));
    }

    public function testLoadUserByIdentifierThrowsForInvalidToken(): void
    {
        $repository = $this->createStub(ClientRepository::class);
        $repository->method('findOneByToken')->willReturn(null);

        $provider = new ClientTokenUserProvider($repository);

        $this->expectException(UserNotFoundException::class);
        $provider->loadUserByIdentifier('invalid-token');
    }

    public function testFailedLookupDoesNotPutTheTokenOnTheException(): void
    {
        $repository = $this->createStub(ClientRepository::class);
        $repository->method('findOneByToken')->willReturn(null);

        $provider = new ClientTokenUserProvider($repository);

        try {
            $provider->loadUserByIdentifier('super-secret-token');
            $this->fail('Expected a UserNotFoundException.');
        } catch (UserNotFoundException $exception) {
            $this->assertStringNotContainsString('super-secret-token', (string) $exception->getUserIdentifier());
            $this->assertStringStartsWith('client-token#', (string) $exception->getUserIdentifier());
        }
    }

    public function testSupportsClassReturnsTrueForClient(): void
    {
        $repository = $this->createStub(ClientRepository::class);
        $provider = new ClientTokenUserProvider($repository);

        $this->assertTrue($provider->supportsClass(Client::class));
    }

    public function testSupportsClassReturnsFalseForOther(): void
    {
        $repository = $this->createStub(ClientRepository::class);
        $provider = new ClientTokenUserProvider($repository);

        $this->assertFalse($provider->supportsClass(\stdClass::class));
    }

    public function testRefreshUserReloadsTheClientFromTheDatabase(): void
    {
        $fresh = $this->client('valid-token');

        $this->assertSame($fresh, $this->providerFinding($fresh)->refreshUser($this->client('valid-token')));
    }

    public function testRefreshUserRejectsARotatedToken(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->providerFinding($this->client('new-token'))->refreshUser($this->client('old-token'));
    }

    public function testRefreshUserRejectsADisabledClient(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->providerFinding($this->client('valid-token')->setEnabled(false))->refreshUser($this->client('valid-token'));
    }

    public function testRefreshUserRejectsADeletedClient(): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->providerFinding(null)->refreshUser($this->client('valid-token'));
    }

    private function client(string $token): Client
    {
        return (new Client())->setName('Client')->setToken($token);
    }

    private function providerFinding(?Client $client): ClientTokenUserProvider
    {
        $repository = $this->createStub(ClientRepository::class);
        $repository->method('find')->willReturn($client);

        return new ClientTokenUserProvider($repository);
    }
}

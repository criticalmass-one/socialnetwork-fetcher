<?php declare(strict_types=1);

namespace App\Tests\Functional\Group;

use App\Entity\Client;
use App\Tests\Functional\AbstractWebTestCase;

class ClientGroupFormTest extends AbstractWebTestCase
{
    public function testClientOnlySeesItsOwnProfiles(): void
    {
        $clientA = $this->entityManager()->getRepository(Client::class)->findOneBy(['name' => 'Client A']);
        $this->client->loginUser($clientA, 'main');

        $this->client->request('GET', '/groups/new');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('onlya.bsky.social', $html);
        self::assertStringContainsString('@shared', $html);
        self::assertStringNotContainsString('@onlyb', $html);
    }

    public function testAdminStillSeesAllProfiles(): void
    {
        $this->loginAsAdmin();
        $this->client->request('GET', '/groups/new');

        self::assertStringContainsString('@onlyb', (string) $this->client->getResponse()->getContent());
    }
}

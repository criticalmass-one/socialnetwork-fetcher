<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Entity\Client;
use App\Tests\Functional\AbstractWebTestCase;

class ClientTokenWebTest extends AbstractWebTestCase
{
    public function testTokenIsShownOnceAndWorks(): void
    {
        $this->loginAsAdmin();
        $client = $this->entityManager()->getRepository(Client::class)->findOneBy(['name' => 'Client A']);

        $crawler = $this->client->request('GET', '/clients/' . $client->getId());
        self::assertResponseIsSuccessful();
        self::assertDoesNotMatchRegularExpression('/\b[0-9a-f]{64}\b/', $crawler->filter('.detail-table')->text());

        $this->client->submit($crawler->filter('form[action$="/regenerate-token"]')->form());
        $text = $this->client->followRedirect()->text();
        self::assertSame(1, preg_match('/Token neu generiert: ([0-9a-f]{64})/', $text, $match));

        $this->client->request('GET', '/clients/' . $client->getId());
        self::assertStringNotContainsString($match[1], (string) $this->client->getResponse()->getContent());

        self::assertSame(200, $this->apiStatus($match[1]));
        self::assertSame(401, $this->apiStatus(str_repeat('a', 64)), 'the previous token');
        self::assertSame(401, $this->apiStatus(Client::hashToken($match[1])), 'the stored hash');
        self::assertSame(401, $this->apiStatus('client:' . $client->getId()), 'the user identifier');
    }

    public function testClientSessionEndsWhenTheTokenIsRotated(): void
    {
        $client = $this->entityManager()->getRepository(Client::class)->findOneBy(['name' => 'Client A']);
        $this->client->loginUser($client, 'main');
        $this->client->request('GET', '/groups');
        self::assertResponseIsSuccessful();

        $em = $this->entityManager();
        $em->getRepository(Client::class)->find($client->getId())->setToken(Client::generateToken());
        $em->flush();

        $this->client->request('GET', '/groups');
        self::assertResponseRedirects();
    }

    public function testReadOnlyCanBeSwitched(): void
    {
        $this->loginAsAdmin();
        $id = $this->entityManager()->getRepository(Client::class)->findOneBy(['name' => 'Client A'])->getId();

        foreach ([true, false] as $readOnly) {
            $crawler = $this->client->request('GET', '/clients/' . $id);
            $this->client->submit($crawler->filter('form[action$="/toggle-read-only"]')->form());

            self::assertSame($readOnly, $this->entityManager()->getRepository(Client::class)->find($id)->isReadOnly());
            self::assertSame($readOnly ? 1 : 0, $this->client->followRedirect()->filter('.badge:contains("Nur lesen")')->count());
        }

        $this->client->request('POST', '/clients/' . $id . '/toggle-read-only');
        self::assertFalse($this->entityManager()->getRepository(Client::class)->find($id)->isReadOnly());
    }

    private function apiStatus(string $token): int
    {
        $this->client->request('GET', '/api/profiles', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return $this->client->getResponse()->getStatusCode();
    }
}

<?php declare(strict_types=1);

namespace App\Tests\Functional\Group;

use App\Entity\Client;
use App\Entity\Group;
use App\Tests\Functional\AbstractWebTestCase;

/**
 * An empty or duplicate group name, or a missing client, must end in a form
 * error (422) instead of running into the database constraints (500).
 */
class GroupNameValidationWebTest extends AbstractWebTestCase
{
    public function testCreateGroupViaForm(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/groups/new');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Anlegen')->form([
            'group[name]' => 'Klimagruppen',
            'group[client]' => (string) $this->findClient('Client A')->getId(),
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects();

        $group = $this->entityManager()->getRepository(Group::class)->findOneBy(['name' => 'Klimagruppen']);
        self::assertNotNull($group);
        self::assertSame('Client A', $group->getClient()?->getName());
    }

    public function testCreateGroupWithEmptyNameShowsFormError(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/groups/new');

        $form = $crawler->selectButton('Anlegen')->form([
            'group[name]' => '',
            'group[client]' => (string) $this->findClient('Client A')->getId(),
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte einen Namen', (string) $this->client->getResponse()->getContent());
    }

    public function testCreateGroupWithDuplicateNameShowsFormError(): void
    {
        $clientA = $this->findClient('Client A');
        $this->createGroup('Doppelt', $clientA);

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/groups/new');

        $form = $crawler->selectButton('Anlegen')->form([
            'group[name]' => 'Doppelt',
            'group[client]' => (string) $clientA->getId(),
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('existiert für diesen Client bereits', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $this->entityManager()->getRepository(Group::class)->findBy(['name' => 'Doppelt']));
    }

    public function testSameNameForDifferentClientIsAllowed(): void
    {
        $this->createGroup('Geteilt', $this->findClient('Client A'));

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/groups/new');

        $form = $crawler->selectButton('Anlegen')->form([
            'group[name]' => 'Geteilt',
            'group[client]' => (string) $this->findClient('Client B')->getId(),
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertCount(2, $this->entityManager()->getRepository(Group::class)->findBy(['name' => 'Geteilt']));
    }

    public function testCreateGroupWithoutClientShowsFormError(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/groups/new');

        $form = $crawler->selectButton('Anlegen')->form([
            'group[name]' => 'Ohne Client',
            'group[client]' => '',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte einen Client wählen', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->entityManager()->getRepository(Group::class)->findOneBy(['name' => 'Ohne Client']));
    }

    public function testRenameGroupToExistingNameShowsFormError(): void
    {
        $clientA = $this->findClient('Client A');
        $this->createGroup('Vorhanden', $clientA);
        $group = $this->createGroup('Umbenennen', $clientA);

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', sprintf('/groups/%d/edit', $group->getId()));
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Speichern')->form([
            'group[name]' => 'Vorhanden',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('existiert für diesen Client bereits', (string) $this->client->getResponse()->getContent());
    }

    public function testEditGroupKeepingItsOwnNameIsAllowed(): void
    {
        $group = $this->createGroup('Bleibt', $this->findClient('Client A'));

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', sprintf('/groups/%d/edit', $group->getId()));

        $form = $crawler->selectButton('Speichern')->form([
            'group[description]' => 'Nur die Beschreibung ändert sich.',
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects(sprintf('/groups/%d', $group->getId()));
    }

    private function findClient(string $name): Client
    {
        /** @var Client $client */
        $client = $this->entityManager()->getRepository(Client::class)->findOneBy(['name' => $name]);

        return $client;
    }

    private function createGroup(string $name, Client $client): Group
    {
        $em = $this->entityManager();

        $group = new Group();
        $group->setName($name);
        $group->setClient($client);
        $em->persist($group);
        $em->flush();

        return $group;
    }
}

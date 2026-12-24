<?php declare(strict_types=1);

namespace App\Tests\Functional\PublicPage;

use App\Entity\Client;
use App\Entity\Group;
use App\Entity\Profile;
use App\Entity\PushSubscription;
use App\Tests\Functional\AbstractApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

class PublicGroupPushTest extends AbstractApiTestCase
{
    private const SUBSCRIPTION = [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123',
        'keys' => [
            'p256dh' => 'BMT5_U4QEeMM_XQA3vRfvj-KZyNDpkJ4mkSnw0w-MqKSxuof5sm3_qPdmHWGDgaJZhuxlyHYv3z_Zs9QMhftNYw',
            'auth' => 'AAAAAAAAAAAAAAAAAAAAAA',
        ],
    ];

    public function testSubscribeThenUnsubscribe(): void
    {
        $client = static::createClient();
        $group = $this->makePublicGroup('pushslug01');

        // Subscribe.
        $client->request('POST', '/p/pushslug01/push/subscribe', ['json' => self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->subscriptionCount($group));

        // Subscribing again with the same endpoint is idempotent (upsert).
        $client->request('POST', '/p/pushslug01/push/subscribe', ['json' => self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->subscriptionCount($group));

        // Unsubscribe removes it.
        $client->request('POST', '/p/pushslug01/push/unsubscribe', ['json' => ['endpoint' => self::SUBSCRIPTION['endpoint']]]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->subscriptionCount($group));
    }

    public function testSubscribeRejectsInvalidPayload(): void
    {
        $client = static::createClient();
        $group = $this->makePublicGroup('pushslug02');

        $client->request('POST', '/p/pushslug02/push/subscribe', ['json' => ['endpoint' => '']]);
        self::assertResponseStatusCodeSame(400);

        $client->request('POST', '/p/pushslug02/push/subscribe', ['json' => ['endpoint' => 'https://127.0.0.1/hook'] + self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->subscriptionCount($group));
    }

    public function testSubscribeOnUnknownGroupIs404(): void
    {
        $client = static::createClient();
        $client->request('POST', '/p/does-not-exist/push/subscribe', ['json' => self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testSubscribeRejectsUnusableKeys(): void
    {
        $client = static::createClient();
        $group = $this->makePublicGroup('pushslug03');

        $client->request('POST', '/p/pushslug03/push/subscribe', ['json' => ['keys' => ['p256dh' => 'AAAA', 'auth' => 'AAAA']] + self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->subscriptionCount($group));
    }

    public function testSubscribeIsRateLimited(): void
    {
        $client = static::createClient();
        $group = $this->makePublicGroup('pushslug04');

        for ($i = 0; $i < 20; ++$i) {
            $client->request('POST', '/p/pushslug04/push/subscribe', ['json' => ['endpoint' => self::SUBSCRIPTION['endpoint'] . $i] + self::SUBSCRIPTION]);
            self::assertResponseStatusCodeSame(201);
        }

        $client->request('POST', '/p/pushslug04/push/subscribe', ['json' => ['endpoint' => self::SUBSCRIPTION['endpoint'] . 'x'] + self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(20, $this->subscriptionCount($group));
    }

    public function testNumberOfSubscriptionsPerGroupIsLimited(): void
    {
        $client = static::createClient();
        $group = $this->makePublicGroup('pushslug05');
        $em = $this->em();
        for ($i = 0; $i < 500; ++$i) {
            $em->persist((new PushSubscription())
                ->setGroup($group)
                ->setEndpoint(self::SUBSCRIPTION['endpoint'] . ($i ?: ''))
                ->setP256dh('p')
                ->setAuth('a')
                ->setCreatedAt(new \DateTimeImmutable()));
        }
        $em->flush();

        $client->request('POST', '/p/pushslug05/push/subscribe', ['json' => ['endpoint' => self::SUBSCRIPTION['endpoint'] . 'new'] + self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(409);

        // Renewing an existing subscription still works.
        $client->request('POST', '/p/pushslug05/push/subscribe', ['json' => self::SUBSCRIPTION]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(500, $this->subscriptionCount($group));
    }

    private function makePublicGroup(string $slug): Group
    {
        $em = $this->em();
        $clientA = $em->getRepository(Client::class)->findOneBy(['name' => 'Client A']);
        $profile = $em->getRepository(Profile::class)->find(90001);

        $group = new Group();
        $group->setName('Push Group');
        $group->setClient($clientA);
        $group->addProfile($profile);
        $group->setPublicPageEnabled(true);
        $group->setPublicSlug($slug);
        $em->persist($group);
        $em->flush();

        return $group;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine.orm.entity_manager');
    }

    private function subscriptionCount(Group $group): int
    {
        $em = $this->em();
        $em->clear();

        return (int) $em->getRepository(PushSubscription::class)->count([
            'group' => $em->getRepository(Group::class)->find($group->getId()),
        ]);
    }
}

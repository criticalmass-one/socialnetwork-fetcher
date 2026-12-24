<?php declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Entity\Client;
use App\Entity\Profile;
use App\Tests\Functional\AbstractApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

/** 90001 is linked to clients A and B; B only reads. */
class ReadOnlyClientTest extends AbstractApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->em()->getRepository(Client::class)->findOneBy(['name' => 'Client B'])->setReadOnly(true);
        $this->em(false)->flush();
    }

    public function testReadsButCannotWrite(): void
    {
        $this->requestAsClientB('GET', '/api/profiles/90001');
        self::assertResponseIsSuccessful();
        $this->requestAsClientB('GET', '/api/items');
        self::assertResponseIsSuccessful();

        foreach (['/api/profiles/90001', '/api/profiles/90003'] as $url) {
            $this->requestAsClientB('DELETE', $url);
            self::assertResponseStatusCodeSame(403);
            $this->requestAsClientB('PATCH', $url, ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'body' => '{"autoFetch": false}']);
            self::assertResponseStatusCodeSame(403);
        }

        $this->requestAsClientB('POST', '/api/profiles/90001/download-media', ['json' => []]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDoesNotPreventTheOwnerFromChangingTheProfile(): void
    {
        $this->requestAsClientA('PATCH', '/api/profiles/90001', ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'body' => '{"autoFetch": false}']);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->em()->getRepository(Profile::class)->find(90001)->isAutoFetch());
    }

    public function testDoesNotKeepAProfileAlive(): void
    {
        $this->requestAsClientA('DELETE', '/api/profiles/90001');

        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->em()->getRepository(Profile::class)->find(90001)->isDeleted());
    }

    private function em(bool $clear = true): EntityManagerInterface
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $clear && $em->clear();

        return $em;
    }
}

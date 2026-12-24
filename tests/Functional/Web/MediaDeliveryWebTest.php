<?php declare(strict_types=1);

namespace App\Tests\Functional\Web;

use App\Controller\MediaController;
use App\Entity\Client;
use App\Entity\Group;
use App\Entity\Item;
use App\Entity\Profile;
use App\Media\MediaFileLocator;
use App\Media\MediaUrlGenerator;
use App\Repository\ItemRepository;
use App\Tests\Functional\AbstractWebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MediaDeliveryWebTest extends AbstractWebTestCase
{
    private string $directory;
    private Item $item;
    private string $photo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->item = $this->entityManager()->getRepository(Item::class)->findOneBy(['uniqueIdentifier' => 'shared-item-1']);
        $path = sprintf('90001/%d', $this->item->getId());
        $this->photo = $path . '/photo_0.jpg';
        $this->directory = static::getContainer()->getParameter('kernel.project_dir') . '/var/media/' . $path;
        (new Filesystem())->dumpFile($this->directory . '/photo_0.jpg', '0123456789');
        (new Filesystem())->dumpFile($this->directory . '/video.mp4.part', 'partial');
        $this->item->setPhotoPaths([$this->photo]);
        $this->entityManager()->flush();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
        parent::tearDown();
    }

    public function testApiAndRssAddressesDeliverThePhoto(): void
    {
        $url = $this->photoUrlFromApi();
        self::assertStringContainsString('?s=', $url);

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('0123456789', $this->client->getInternalResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        $this->client->request('GET', $url, server: ['HTTP_RANGE' => 'bytes=2-4']);
        self::assertResponseStatusCodeSame(206);
        self::assertSame('234', $this->client->getInternalResponse()->getContent());

        $this->client->request('GET', '/api/feeds/timeline.rss', server: $this->token());
        $rss = simplexml_load_string((string) $this->client->getResponse()->getContent());
        $enclosures = $rss->xpath('//enclosure/@url');
        self::assertCount(1, $enclosures);
        self::assertSame($url, (string) $enclosures[0]);
    }

    public function testHiddenAndDeletedContentIsOnlyVisibleToTheAdmin(): void
    {
        $url = $this->photoUrlFromApi();
        $changes = [
            static fn (Item $item) => $item->setHidden(true),
            static fn (Item $item) => $item->setHidden(false)->setDeleted(true),
            static function (Item $item): void {
                $item->setDeleted(false);
                $item->getProfile()->setDeleted(true);
            },
        ];

        foreach ($changes as $change) {
            $change($this->entityManager()->getRepository(Item::class)->find($this->item->getId()));
            $this->entityManager()->flush();

            foreach ([$url, '/media/' . $this->photo] as $address) {
                $this->client->request('GET', $address);
                self::assertResponseStatusCodeSame(404);
            }
        }

        $this->loginAsAdmin();
        $this->client->request('GET', '/media/' . $this->photo);
        self::assertResponseIsSuccessful();
    }

    public function testUnsignedAddressesOnlyWorkForOlderItems(): void
    {
        // .env: "now"
        $this->client->request('GET', '/media/' . $this->photo);
        self::assertResponseIsSuccessful();

        self::assertSame(200, $this->deliver('+1 day'));
        self::assertSame(404, $this->deliver('-1 day'));
        self::assertSame(404, $this->deliver(''));
    }

    public function testOnlyStoredMediaIsDelivered(): void
    {
        foreach (['photo_9.jpg', 'video.mp4.part', '..%2Fphoto_0.jpg'] as $file) {
            $this->client->request('GET', sprintf('/media/90001/%d/%s', $this->item->getId(), $file));
            self::assertNotSame(200, $this->client->getResponse()->getStatusCode(), $file);
        }

        $this->client->request('GET', '/media/90001/999999999/photo_0.jpg');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPublicPageUsesAddressesThatEnd(): void
    {
        $em = $this->entityManager();
        $group = (new Group())
            ->setName('Media')
            ->setClient($em->getRepository(Client::class)->findOneBy(['name' => 'Client A']))
            ->setPublicPageEnabled(true)
            ->setPublicSlug('media-delivery')
            ->setShowPhotos(true);
        $group->addProfile($em->getRepository(Profile::class)->find(90001));
        $em->persist($group);
        $em->flush();

        $crawler = $this->client->request('GET', '/p/media-delivery');
        $url = $crawler->filter('.post-photo img')->attr('src');
        self::assertMatchesRegularExpression('~\?e=\d+&s=[0-9a-f]{32}$~', $url);

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, string> */
    private function token(): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . str_repeat('a', 64), 'HTTP_ACCEPT' => 'application/json'];
    }

    private function photoUrlFromApi(): string
    {
        $this->client->request('GET', '/api/items/' . $this->item->getId(), server: $this->token());
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true)['photoUrls'][0];
    }

    private function deliver(string $unsignedBefore): int
    {
        $container = static::getContainer();
        $controller = new MediaController(
            $container->get(ItemRepository::class),
            $container->get(MediaUrlGenerator::class),
            $container->get(MediaFileLocator::class),
            $unsignedBefore,
        );
        $controller->setContainer($container);

        try {
            return $controller(Request::create('/media/' . $this->photo), 90001, $this->item->getId(), 'photo_0.jpg')->getStatusCode();
        } catch (NotFoundHttpException) {
            return 404;
        }
    }
}

<?php declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ImportItemsCommand;
use App\Entity\Item;
use App\Entity\Network;
use App\Entity\Profile;
use App\Repository\ItemRepository;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class ImportItemsCommandTest extends TestCase
{
    public function testKnownItemKeepsItsFlagsAndNewItemTakesThemFromTheApi(): void
    {
        $known = (new Item())->setUniqueIdentifier('known')->setText('old')->setHidden(true)->setDeleted(true);
        $profile = (new Profile())->setId(42)->setNetwork((new Network())->setIdentifier('mastodon'));

        $profileRepository = self::createStub(ProfileRepository::class);
        $profileRepository->method('findAll')->willReturn([$profile]);
        $itemRepository = self::createStub(ItemRepository::class);
        $itemRepository->method('findOneByProfileAndUniqueIdentifier')
            ->willReturnCallback(static fn (int $profileId, string $id): ?Item => $id === 'known' ? $known : null);

        $created = [];
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturn($profile);
        $entityManager->method('persist')->willReturnCallback(static function (Item $item) use (&$created): void {
            $created[] = $item;
        });

        $httpClient = new MockHttpClient(new JsonMockResponse(['data' => [
            ['unique_identifier' => 'known', 'text' => 'updated', 'date_time' => 1781092800, 'hidden' => false, 'deleted' => false],
            ['unique_identifier' => 'new', 'text' => 'new', 'date_time' => 1781092800, 'hidden' => true, 'deleted' => true],
        ]]));

        $tester = new CommandTester(new ImportItemsCommand($httpClient, $entityManager, $profileRepository, $itemRepository, 'example.com'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame('updated', $known->getText());
        self::assertTrue($known->isHidden());
        self::assertTrue($known->isDeleted());
        self::assertCount(1, $created);
        self::assertTrue($created[0]->isHidden());
        self::assertTrue($created[0]->isDeleted());
    }
}

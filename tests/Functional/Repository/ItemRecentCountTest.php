<?php declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Entity\Item;
use App\Entity\Network;
use App\Entity\Profile;
use App\Repository\ItemRepository;
use App\Tests\Functional\AbstractWebTestCase;

class ItemRecentCountTest extends AbstractWebTestCase
{
    public function testCountsOnlyItemsSinceTheGivenDate(): void
    {
        $em = $this->entityManager();
        $network = $em->getRepository(Network::class)->findOneBy(['identifier' => 'mastodon']);

        $profiles = [];
        foreach ([98001, 98002, 98003] as $id) {
            $profile = (new Profile())->setId($id)->setIdentifier('recentcount-' . $id)->setNetwork($network);
            $em->persist($profile);
            $profiles[$id] = $profile;
        }

        $dates = [98001 => ['2026-12-01', '2026-12-10', '2026-09-01'], 98002 => ['2026-08-01']];
        foreach ($dates as $id => $list) {
            foreach ($list as $index => $date) {
                $item = (new Item())
                    ->setProfile($profiles[$id])
                    ->setUniqueIdentifier(sprintf('recentcount-%d-%d', $id, $index))
                    ->setText('x')
                    ->setDateTime(new \DateTimeImmutable($date));
                $em->persist($item);
            }
        }
        $em->flush();

        /** @var ItemRepository $repository */
        $repository = $em->getRepository(Item::class);

        self::assertSame(
            [98001 => 2],
            $repository->countByProfileIdsSince([98001, 98002, 98003], new \DateTimeImmutable('2026-11-01')),
        );
    }
}

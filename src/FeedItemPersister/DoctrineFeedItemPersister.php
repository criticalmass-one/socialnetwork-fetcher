<?php declare(strict_types=1);

namespace App\FeedItemPersister;

use App\Entity\Item as ItemEntity;
use App\Entity\Profile as ProfileEntity;
use App\FeedFetcher\FetchResult;
use App\Model\Item as ItemModel;
use App\Repository\ItemRepository;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;

class DoctrineFeedItemPersister implements FeedItemPersisterInterface
{
    private int $newCount = 0;
    private int $duplicateCount = 0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProfileRepository $profileRepository,
        private readonly ItemRepository $itemRepository,
    ) {
    }

    public function persistFeedItemList(array $feedItemList, ?FetchResult $fetchResult): FeedItemPersisterInterface
    {
        foreach ($feedItemList as $feedItem) {
            if ($feedItem instanceof ItemModel) {
                $this->persistFeedItem($feedItem, $fetchResult);
            }
        }

        return $this;
    }

    public function persistFeedItem(ItemModel $feedItem, ?FetchResult $fetchResult): FeedItemPersisterInterface
    {
        $profileEntity = $this->resolveProfileEntity($feedItem);
        if (!$profileEntity) {
            return $this;
        }

        $uniqueIdentifier = (string) $feedItem->getUniqueIdentifier();

        $entity = $this->itemRepository->findOneByProfileAndUniqueIdentifier($profileEntity, $uniqueIdentifier);

        if (!$entity) {
            $entity = new ItemEntity();
            $entity
                ->setProfile($profileEntity)
                ->setUniqueIdentifier($uniqueIdentifier)
                // Only for new items: on known ones both flags belong to the admin.
                ->setHidden($feedItem->getHidden())
                ->setDeleted($feedItem->getDeleted());
            $this->newCount++;
        } else {
            $this->duplicateCount++;
        }

        $dateTime = $feedItem->getDateTime();
        $entity
            ->setPermalink($feedItem->getPermalink() ?: null)
            ->setTitle($feedItem->getTitle() ?: null)
            ->setText((string) $feedItem->getText())
            ->setDateTime($dateTime ? \DateTimeImmutable::createFromInterface($dateTime) : new \DateTimeImmutable())
            ->setRaw($feedItem->getRaw())
            ->setRawSource($feedItem->getRawSource())
            ->setParsedSource($feedItem->getParsedSource());

        $this->entityManager->persist($entity);

        return $this;
    }

    public function flush(): FeedItemPersisterInterface
    {
        $this->entityManager->flush();

        return $this;
    }

    public function getNewCount(): int
    {
        return $this->newCount;
    }

    public function getDuplicateCount(): int
    {
        return $this->duplicateCount;
    }

    public function resetCounters(): self
    {
        $this->newCount = 0;
        $this->duplicateCount = 0;

        return $this;
    }

    private function resolveProfileEntity(ItemModel $feedItem): ?ProfileEntity
    {
        $profileId = $feedItem->getProfileId();
        if (!$profileId) {
            return null;
        }

        /** @var ProfileEntity|null $entity */
        $entity = $this->profileRepository->find($profileId);

        return $entity;
    }
}


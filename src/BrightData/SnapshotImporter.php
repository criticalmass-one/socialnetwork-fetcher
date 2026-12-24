<?php declare(strict_types=1);

namespace App\BrightData;

use App\Entity\BrightDataSnapshot;
use App\Entity\Item;
use App\Entity\Profile;
use App\FeedFetcher\FetchResult;
use App\FeedItemPersister\FeedItemPersisterInterface;
use App\MediaDownloader\MediaDownloadService;
use App\Model\Item as ItemModel;
use App\Model\Profile as ProfileModel;
use App\Push\GroupPushNotifier;
use App\Repository\ItemRepository;
use App\Repository\ProfileRepository;
use App\SourceFetcher\SourceFetcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Stores the records of a finished collection and sets the fetch state of every
 * profile that took part. Importing the same records twice changes nothing.
 */
class SnapshotImporter
{
    /**
     * A quiet profile is reported with the same error_code (dead_page) as a
     * deleted or private one; only the message tells them apart:
     * "Posts for the specified period were not found" (Facebook),
     * "There are no public posts in the profile for the specified period" (Instagram).
     */
    private const NO_POSTS_PATTERN = '/\bfor the specified period\b/i';

    public function __construct(
        private readonly ProfileRepository $profileRepository,
        private readonly ItemRepository $itemRepository,
        private readonly FeedItemPersisterInterface $feedItemPersister,
        private readonly SourceFetcher $sourceFetcher,
        private readonly MediaDownloadService $mediaDownloadService,
        private readonly GroupPushNotifier $groupPushNotifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $records
     *
     * @return int number of new items
     *
     * @throws SnapshotImportException if posts could not be stored; the other profiles are imported nevertheless
     */
    public function import(BrightDataSnapshot $snapshot, array $records): int
    {
        $rowsByUrl = [];

        foreach ($records as $record) {
            // Discovered rows name the post in "input" and the profile in "discovery_input";
            // Threads calls the profile field profile_url.
            $url = $record['discovery_input']['url'] ?? $record['discovery_input']['profile_url']
                ?? $record['input']['url'] ?? $record['input']['profile_url'] ?? null;

            if (is_string($url)) {
                $rowsByUrl[self::normalizeUrl($url)][] = $record;
            }
        }

        $newItems = 0;
        $notStored = [];
        $lastError = null;

        foreach ($snapshot->getProfileUrls() as $profileId => $url) {
            $profile = $this->profileRepository->find($profileId);

            if ($profile === null) {
                continue;
            }

            try {
                $newItems += $this->importProfile($snapshot, $profile, $rowsByUrl[self::normalizeUrl($url)] ?? []);
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('Bright-Data-Import für Profil %d: %s', $profileId, $e->getMessage()), ['exception' => $e]);

                // A database error closes the EntityManager. The records are paid for,
                // so the caller decides whether a later run tries this profile again.
                if (!$this->entityManager->isOpen()) {
                    $this->managerRegistry->resetManager();
                    $notStored[] = $profileId;
                    $lastError = $e;
                    continue;
                }

                $this->markFailed($profile, $e->getMessage(), $snapshot->getRequestedAt());
            }
        }

        $this->entityManager->flush();
        $this->groupPushNotifier->dispatch();

        if ($lastError !== null) {
            throw new SnapshotImportException($notStored, $newItems, $lastError);
        }

        return $newItems;
    }

    public function markFailed(Profile $profile, string $error, \DateTimeImmutable $attemptedAt): void
    {
        $profile->setLastFetchFailureDateTime($attemptedAt);
        $profile->setLastFetchFailureError('Bright Data: ' . $error);
    }

    /** @param list<array<string, mixed>> $rows */
    private function importProfile(BrightDataSnapshot $snapshot, Profile $profile, array $rows): int
    {
        $items = [];
        $errors = [];
        $noPosts = false;

        foreach ($rows as $row) {
            $item = PostConverter::convert($snapshot->getNetwork(), $profile->getId(), $row);

            if ($item !== null) {
                $items[$item->getUniqueIdentifier()] = $item;
                continue;
            }

            $error = $row['error'] ?? $row['warning'] ?? null;
            $error = is_string($error) && $error !== '' ? $error : 'Beitrag ohne Kennung oder Datum';

            if (preg_match(self::NO_POSTS_PATTERN, $error)) {
                $noPosts = true;
            } else {
                $errors[] = $error;
            }
        }

        // Quiet profiles get a row of their own, so no row at all is an anomaly.
        if ($items === [] && !$noPosts) {
            $this->markFailed($profile, $errors[0] ?? 'keine Antwort für dieses Profil', $snapshot->getRequestedAt());
            $this->entityManager->flush();

            return 0;
        }

        if ($errors !== []) {
            $this->logger->warning(sprintf('Bright Data: %d Beiträge von Profil %d nicht lesbar: %s', count($errors), $profile->getId(), $errors[0]));
        }

        $model = (new ProfileModel())
            ->setId($profile->getId())
            ->setIdentifier($profile->getIdentifier())
            ->setFetchSource($profile->isFetchSource());

        $adopted = [];

        foreach ($items as $item) {
            $this->adoptExisting($snapshot->getNetwork(), $profile, $item, $adopted);
            $this->sourceFetcher->fetch($item, $model);
        }

        $newBefore = $this->feedItemPersister->getNewCount();
        $result = (new FetchResult())->setProfile($model)->setCounterFetched(count($items));
        $this->feedItemPersister->persistFeedItemList(array_values($items), $result)->flush();
        $newItems = $this->feedItemPersister->getNewCount() - $newBefore;

        // The time of the request, not of the import: posts published in between
        // are not in the result and must be covered by the next start date.
        $profile->setLastFetchSuccessDateTime($snapshot->getRequestedAt());
        $profile->setLastFetchFailureDateTime(null);
        $profile->setLastFetchFailureError(null);
        $this->entityManager->flush();

        // Only queued: `app:download-media --pending` does the slow part.
        if ($items !== [] && ($profile->isSavePhotos() || $profile->isSaveVideos())) {
            foreach ($this->itemRepository->findBy(['profile' => $profile, 'mediaStatus' => null]) as $item) {
                $this->mediaDownloadService->queueItem($item);
            }
        }

        $this->groupPushNotifier->recordNewItems($profile, $newItems);

        return $newItems;
    }

    /**
     * Points the converted post at the item we already have. Facebook items that
     * came through RSS.app carry an unstable pfbid address, so they are
     * recognised by their publishing time (identical to the second).
     *
     * @param array<int, true> $adopted ids of items already taken by another post of this import
     */
    private function adoptExisting(string $network, Profile $profile, ItemModel $item, array &$adopted): void
    {
        $existing = $this->itemRepository->findOneByProfileAndUniqueIdentifier($profile, (string) $item->getUniqueIdentifier());

        if ($existing === null && $network === BrightDataInterface::NETWORK_FACEBOOK) {
            $id = json_decode((string) $item->getRaw(), true)['id'];
            $sameTime = $this->itemRepository->findBy([
                'profile' => $profile,
                'dateTime' => \DateTimeImmutable::createFromInterface($item->getDateTime()),
            ], ['id' => 'ASC']);

            foreach ($sameTime as $candidate) {
                if (!isset($adopted[$candidate->getId()]) && $this->isSamePost($candidate, $id)) {
                    $existing = $candidate;
                    break;
                }
            }
        }

        if ($existing === null) {
            return;
        }

        $adopted[$existing->getId()] = true;
        $item
            ->setUniqueIdentifier($existing->getUniqueIdentifier())
            ->setPermalink($existing->getPermalink() ?? $item->getPermalink())
            ->setHidden($existing->isHidden())
            ->setDeleted($existing->isDeleted());
    }

    private function isSamePost(Item $candidate, string $postId): bool
    {
        $raw = json_decode((string) $candidate->getRaw(), true);

        // Two posts of the same second: one that was already matched to another id stays untouched.
        return ($raw['provider'] ?? null) !== PostConverter::PROVIDER || ($raw['id'] ?? null) === $postId;
    }

    /**
     * Bright Data answers post rows with its own spelling of the profile URL
     * (https://www.instagram.com/name/), while ours may lack www or the slash.
     */
    private static function normalizeUrl(string $url): string
    {
        return (string) preg_replace('#^(?:https?://)?(?:www\.|m\.)?#', '', strtolower(rtrim(trim($url), '/')));
    }
}

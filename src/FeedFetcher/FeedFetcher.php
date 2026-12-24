<?php declare(strict_types=1);

namespace App\FeedFetcher;

use App\Entity\Profile as EntityProfile;
use App\FeedItemPersister\FeedItemPersisterInterface;
use App\MediaDownloader\MediaDownloadService;
use App\NetworkFeedFetcher\NetworkFeedFetcherInterface;
use App\Model\Profile;
use App\ProfileFetcher\ProfileFetcherInterface;
use App\ProfilePersister\ProfilePersisterInterface;
use App\Push\GroupPushNotifier;
use App\Repository\ProfileRepository;
use App\SourceFetcher\SourceFetcher;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

class FeedFetcher extends AbstractFeedFetcher
{
    private MediaDownloadService $mediaDownloadService;
    private ProfileRepository $profileRepository;
    private GroupPushNotifier $groupPushNotifier;
    private FetchScheduler $fetchScheduler;

    public function __construct(
        FeedItemPersisterInterface $feedItemPersister,
        ProfileFetcherInterface $profileFetcher,
        ProfilePersisterInterface $profilePersister,
        SourceFetcher $sourceFetcher,
        MediaDownloadService $mediaDownloadService,
        ProfileRepository $profileRepository,
        GroupPushNotifier $groupPushNotifier,
        FetchScheduler $fetchScheduler,
        private readonly ManagerRegistry $managerRegistry,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($feedItemPersister, $profileFetcher, $profilePersister, $sourceFetcher);
        $this->mediaDownloadService = $mediaDownloadService;
        $this->profileRepository = $profileRepository;
        $this->groupPushNotifier = $groupPushNotifier;
        $this->fetchScheduler = $fetchScheduler;
    }
    protected function getFeedFetcherForProfile(Profile $profile): ?NetworkFeedFetcherInterface
    {
        /** @var NetworkFeedFetcherInterface $fetcher */
        foreach ($this->networkFetcherList as $fetcher) {
            if ($fetcher->supports($profile)) {
                return $fetcher;
            }
        }

        return null;
    }

    public function fetch(FetchInfo $fetchInfo, callable $callback): FeedFetcherInterface
    {
        // Bright Data profiles are fetched by app:brightdata:sync. Even passing them
        // through here would write back fetch dates read at the start of the run.
        $profileList = array_values(array_filter(
            $this->getProfiles($fetchInfo),
            static fn (Profile $profile): bool => $profile->getFetchProvider() !== EntityProfile::FETCH_PROVIDER_BRIGHTDATA,
        ));

        // Profiles with their own rhythm (smart or fixed interval) only take part
        // in a run once they are due.
        if (!$fetchInfo->isIgnoreSchedule()) {
            $profileList = $this->fetchScheduler->filterDue($profileList, new \DateTimeImmutable());
        }

        $unsavedProfileIds = [];
        $lastStorageError = null;

        /** @var Profile $profile */
        foreach ($profileList as $profile) {
            try {
                // Erst Profil upserten, damit es für FK-Lookups durch FeedItems existiert.
                $this->profilePersister->persistProfile($profile);

                $fetcher = $this->getFeedFetcherForProfile($profile);

                if ($fetcher) {
                    $this->fetchProfile($profile, $fetcher, $fetchInfo, $callback);
                }
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('Abruf von Profil %d: %s', $profile->getId(), $e->getMessage()), ['exception' => $e]);

                // After a database error Doctrine closes the EntityManager. A fresh one also drops
                // the unsaved items of this profile, so they cannot fail the next one as well.
                $this->managerRegistry->resetManager();

                $profile->setLastFetchFailureDateTime(new \DateTimeImmutable());
                $profile->setLastFetchFailureError($e->getMessage());

                try {
                    $this->profilePersister->persistProfile($profile);
                } catch (\Throwable $storageError) {
                    $this->managerRegistry->resetManager();
                    $unsavedProfileIds[] = $profile->getId();
                    $lastStorageError = $storageError;
                }
            }
        }

        // Send bundled push notifications for all groups that gained new items.
        $this->groupPushNotifier->dispatch();

        // A failed fetch is recorded on its profile. If not even that worked, the run itself has failed.
        if ($unsavedProfileIds !== []) {
            throw new \RuntimeException(sprintf('Abrufstand nicht gespeichert für Profile %s', implode(', ', $unsavedProfileIds)), 0, $lastStorageError);
        }

        return $this;
    }

    private function fetchProfile(Profile $profile, NetworkFeedFetcherInterface $fetcher, FetchInfo $fetchInfo, callable $callback): void
    {
        $failureDateTimeBefore = $profile->getLastFetchFailureDateTime();
        $feedItemList = $fetcher->fetch($profile, $fetchInfo);

        // Check if the fetcher marked the profile as failed (e.g. invalid identifier).
        // markAsFailed() always sets a fresh DateTimeImmutable, so compare by identity:
        // comparing the error message would miss a failure that repeats with the same
        // message and wrongly flip the profile back to "success" on every other run.
        $fetcherMarkedAsFailed = $profile->getLastFetchFailureDateTime() !== $failureDateTimeBefore;

        foreach ($feedItemList as $feedItem) {
            $this->sourceFetcher->fetch($feedItem, $profile);
        }

        $fetchResult = new FetchResult();
        $fetchResult
            ->setProfile($profile)
            ->setCounterFetched(count($feedItemList));

        $newCountBefore = $this->feedItemPersister->getNewCount();
        $this->feedItemPersister->persistFeedItemList($feedItemList, $fetchResult)->flush();
        $newItemsForProfile = $this->feedItemPersister->getNewCount() - $newCountBefore;

        if (!$fetcherMarkedAsFailed) {
            $profile->setLastFetchSuccessDateTime(new \DateTimeImmutable());
            $profile->setLastFetchFailureDateTime(null);
            $profile->setLastFetchFailureError(null);
        }

        $this->profilePersister->persistProfile($profile);

        // Download media if profile has savePhotos or saveVideos enabled
        $entityProfile = $this->profileRepository->find($profile->getId());

        if ($entityProfile && ($entityProfile->isSavePhotos() || $entityProfile->isSaveVideos())) {
            $this->mediaDownloadService->downloadNewItemsForProfile($entityProfile);
        }

        if ($entityProfile) {
            // Accumulate per group; bundled notifications go out after the run.
            $this->groupPushNotifier->recordNewItems($entityProfile, $newItemsForProfile);
        }

        $callback($fetchResult);
    }

    protected function stripNetworkList(FetchInfo $fetchInfo): FeedFetcher
    {
        if (count($this->fetchableNetworkList) === 0) {
            return $this;
        }

        /** @var NetworkFeedFetcherInterface $fetcher */
        foreach ($this->networkFetcherList as $key => $fetcher) {
            if (!in_array($fetcher->getNetworkIdentifier(), $this->fetchableNetworkList)) {
                unset($this->networkFetcherList[$key]);
            }
        }

        return $this;
    }

    public function persist(): FeedFetcherInterface
    {
        return $this;
    }
}

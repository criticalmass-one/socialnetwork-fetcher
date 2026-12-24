<?php declare(strict_types=1);

namespace App\BrightData;

use App\Entity\BrightDataSnapshot;
use App\Entity\Profile;
use App\FeedFetcher\FetchScheduler;
use App\Repository\BrightDataSnapshotRepository;
use App\Repository\ItemRepository;
use App\Repository\ProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * Fetches all profiles with fetchProvider=brightdata. A collection takes
 * minutes, so nothing waits for it: one run requests it, a later one imports it.
 */
class SnapshotRunner
{
    /** A collection that is not done after this time is given up. */
    private const MAX_AGE_HOURS = 24;

    /**
     * Posts are requested from this many days before the last success … The
     * overlap costs nothing: posts we already have are excluded by id, and
     * excluded posts are not billed.
     */
    private const OVERLAP_DAYS = 1;

    /** Upper bound of excluded ids per profile, keeps the request small. */
    private const MAX_EXCLUDED = 300;

    /** … but at most this far back, and this far for a profile without success. */
    private const MAX_DAYS_BACK = 90;
    private const FIRST_FETCH_DAYS = 30;

    /** Rejected addresses per request; with more of them something else is wrong. */
    private const MAX_REJECTED = 25;

    /** Keeps a profile in its slot, see FetchScheduler. */
    private const GRACE_MINUTES = 15;

    public function __construct(
        private readonly BrightDataInterface $brightData,
        private readonly SnapshotImporter $importer,
        private readonly BrightDataSnapshotRepository $snapshotRepository,
        private readonly ProfileRepository $profileRepository,
        private readonly ItemRepository $itemRepository,
        private readonly FetchScheduler $fetchScheduler,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly LoggerInterface $logger,
        private readonly int $brightDataMinIntervalHours = 6,
    ) {
    }

    /**
     * Imports every finished collection.
     *
     * @return list<array{snapshot: BrightDataSnapshot, newItems: int}> collections closed in this run
     */
    public function collect(\DateTimeImmutable $now): array
    {
        $closed = [];

        // Ids, because the entities do not survive a database error in between.
        foreach (array_map(static fn (BrightDataSnapshot $open): ?int => $open->getId(), $this->snapshotRepository->findOpen()) as $id) {
            $snapshot = $this->snapshotRepository->find($id);

            if ($snapshot === null) {
                continue;
            }

            $newItems = 0;
            $isTooOld = $snapshot->getRequestedAt() < $now->modify(sprintf('-%d hours', self::MAX_AGE_HOURS));

            try {
                $records = $this->loadRecords($snapshot);

                if ($records !== null) {
                    // Saved before the import, so the next run knows it even if this one breaks off.
                    $snapshot->markDelivered();
                    $this->entityManager->flush();
                    $newItems = $this->importer->import($snapshot, $records);
                    $snapshot->markImported(count($records), $now);
                } elseif ($isTooOld) {
                    $this->giveUp($snapshot, 'Sammelabruf wurde nicht fertig.', $now, $snapshot->isDelivered());
                } else {
                    continue;
                }
            } catch (BrightDataSnapshotFailedException $e) {
                $this->fail($snapshot, $e->getMessage(), $now);
            } catch (\Throwable $e) {
                // Not readable or not storable right now; the collection is paid for, so
                // try again on the next run until it is too old. The other collections go on.
                $this->logger->warning(sprintf('Bright Data, Sammelabruf %s: %s', $snapshot->getSnapshotId(), $e->getMessage()), ['exception' => $e]);

                if (!$this->entityManager->isOpen()) {
                    $this->managerRegistry->resetManager();
                }

                $snapshot = $this->snapshotRepository->find($id) ?? $snapshot;

                if ($e instanceof SnapshotImportException) {
                    $newItems = $e->newItems;
                    $snapshot->keepProfiles($e->profileIds);
                    $this->entityManager->flush();
                }

                if (!$isTooOld) {
                    continue;
                }

                $this->giveUp($snapshot, $e->getMessage(), $now, $snapshot->isDelivered() || !$e instanceof BrightDataException);
            }

            $this->entityManager->flush();
            $closed[] = ['snapshot' => $snapshot, 'newItems' => $newItems];
        }

        return $closed;
    }

    /**
     * Collections given up because their posts could not be stored are loaded
     * once more by the next collect(), without ordering anything.
     *
     * @return int number of collections
     */
    public function reopenNotStored(): int
    {
        $snapshots = $this->snapshotRepository->findNotStored();

        foreach ($snapshots as $snapshot) {
            $snapshot->reopen();
        }

        $this->entityManager->flush();

        return count($snapshots);
    }

    /** @return list<Profile> */
    public function findDue(\DateTimeImmutable $now): array
    {
        $busy = $this->busyProfileIds();

        $profiles = array_values(array_filter(
            $this->profileRepository->findBy([
                'fetchProvider' => Profile::FETCH_PROVIDER_BRIGHTDATA,
                'autoFetch' => true,
                'deleted' => false,
            ], ['id' => 'ASC']),
            fn (Profile $profile): bool => !isset($busy[$profile->getId()])
                && ($profile->getFetchMode() !== null || $this->isDefaultIntervalOver($profile, $now)),
        ));

        return $this->fetchScheduler->filterDue($profiles, $now);
    }

    /**
     * Requests one collection per network. Profiles already waiting for a
     * result, or with a paid one that could not be stored, are left out, so
     * nothing is ordered twice.
     *
     * A failed request counts as an attempt: whether Bright Data accepted it is
     * unknown after a timeout, and retrying every run could bill it every run.
     *
     * @param list<Profile> $profiles
     *
     * @return list<BrightDataSnapshot>
     */
    public function request(array $profiles, \DateTimeImmutable $now): array
    {
        $busy = $this->busyProfileIds();
        $byNetwork = [];

        foreach ($profiles as $profile) {
            if (isset($busy[$profile->getId()])) {
                continue;
            }

            $network = (string) $profile->getNetwork()?->getIdentifier();

            if (!in_array($network, BrightDataInterface::NETWORKS, true)) {
                $this->importer->markFailed($profile, sprintf('Netzwerk "%s" wird nicht unterstützt.', $network), $now);
                continue;
            }

            $byNetwork[$network][] = $profile;
        }

        $snapshots = [];

        foreach ($byNetwork as $network => $group) {
            $urls = [];
            $inputs = [];

            foreach ($group as $profile) {
                $since = $this->startDate($profile, $now);
                $url = ProfileUrl::forRequest($network, (string) $profile->getIdentifier());
                $urls[$profile->getId()] = $url;
                $inputs[$profile->getId()] = [
                    'url' => $url,
                    'since' => $since,
                    'until' => $now,
                    'exclude' => $this->knownPostIds($network, $profile, $since),
                ];
            }

            $snapshot = new BrightDataSnapshot($network, $urls, $now);
            $this->entityManager->persist($snapshot);
            $this->entityManager->flush();

            try {
                $snapshot->markRunning($this->trigger($snapshot, $inputs, $now));
            } catch (BrightDataException $e) {
                $this->fail($snapshot, $e->getMessage(), $now);
            }

            $this->entityManager->flush();
            $snapshots[] = $snapshot;
        }

        $this->entityManager->flush();

        return $snapshots;
    }

    /**
     * Sends the request again without every address Bright Data rejects, so one
     * bad address costs only its own profile.
     *
     * @param array<int, array{url: string, since: \DateTimeInterface, until: \DateTimeInterface, exclude?: list<string>}> $inputs profile id => input
     *
     * @throws BrightDataException
     */
    private function trigger(BrightDataSnapshot $snapshot, array $inputs, \DateTimeImmutable $now): string
    {
        for ($rejected = 0;; ++$rejected) {
            try {
                return $this->brightData->trigger($snapshot->getNetwork(), array_values($inputs));
            } catch (InvalidInputException $e) {
                $invalid = array_filter($inputs, static fn (array $input): bool => $input['url'] === $e->url);
                $remaining = array_diff_key($inputs, $invalid);

                if ($invalid === [] || $remaining === [] || $rejected >= self::MAX_REJECTED) {
                    throw $e;
                }

                foreach (array_keys($invalid) as $profileId) {
                    $profile = $this->profileRepository->find($profileId);
                    $profile === null || $this->importer->markFailed($profile, $e->getMessage(), $now);
                    $this->logger->warning(sprintf('Bright Data, Profil %d: %s', $profileId, $e->getMessage()));
                }

                $inputs = $remaining;
                $snapshot->keepProfiles(array_keys($inputs));
            }
        }
    }

    /** @return list<array<string, mixed>>|null null while the collection is not finished */
    private function loadRecords(BrightDataSnapshot $snapshot): ?array
    {
        $snapshotId = $snapshot->getSnapshotId();

        return $snapshotId !== null && $this->brightData->isReady($snapshotId)
            ? $this->brightData->download($snapshotId)
            : null;
    }

    /** @param bool $paid ordering these posts again would bill them again, see reopenNotStored() */
    private function giveUp(BrightDataSnapshot $snapshot, string $error, \DateTimeImmutable $now, bool $paid): void
    {
        $this->fail($snapshot, $error, $now);

        if ($paid) {
            $snapshot->markNotStored($error, $now);
        }
    }

    private function fail(BrightDataSnapshot $snapshot, string $error, \DateTimeImmutable $now): void
    {
        $this->logger->error(sprintf('Bright Data, Sammelabruf %s: %s', $snapshot->getSnapshotId() ?? '(ohne Nummer)', $error));
        $snapshot->markFailed($error, $now);

        foreach (array_keys($snapshot->getProfileUrls()) as $profileId) {
            $profile = $this->profileRepository->find($profileId);

            if ($profile !== null) {
                $this->importer->markFailed($profile, $error, $snapshot->getRequestedAt());
            }
        }
    }

    /** @return array<int, true> */
    private function busyProfileIds(): array
    {
        $ids = [];

        foreach ($this->snapshotRepository->findBlocking() as $snapshot) {
            $ids += array_fill_keys(array_keys($snapshot->getProfileUrls()), true);
        }

        return $ids;
    }

    private function isDefaultIntervalOver(Profile $profile, \DateTimeImmutable $now): bool
    {
        $lastAttempt = max($profile->getLastFetchSuccessDateTime(), $profile->getLastFetchFailureDateTime());

        return $lastAttempt === null || $lastAttempt <= $now->modify(sprintf(
            '-%d minutes',
            max(0, $this->brightDataMinIntervalHours * 60 - self::GRACE_MINUTES),
        ));
    }

    /**
     * Ids of the posts we already have from the requested period. The start
     * date is a plain date in an unknown time zone, so one more day is covered.
     *
     * @return list<string>
     */
    private function knownPostIds(string $network, Profile $profile, \DateTimeImmutable $since): array
    {
        $ids = [];

        foreach ($this->itemRepository->findIdentifiersSince($profile, $since->setTime(0, 0)->modify('-1 day')) as $row) {
            $id = PostConverter::knownPostId($network, $row['uniqueIdentifier'], $row['raw']);

            if ($id !== null) {
                $ids[$id] = true;
            }
        }

        return array_map(strval(...), array_slice(array_keys($ids), 0, self::MAX_EXCLUDED));
    }

    private function startDate(Profile $profile, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $lastSuccess = $profile->getLastFetchSuccessDateTime();

        if ($lastSuccess === null) {
            return $now->modify(sprintf('-%d days', self::FIRST_FETCH_DAYS));
        }

        return max(
            \DateTimeImmutable::createFromInterface($lastSuccess)->modify(sprintf('-%d days', self::OVERLAP_DAYS)),
            $now->modify(sprintf('-%d days', self::MAX_DAYS_BACK)),
        );
    }
}

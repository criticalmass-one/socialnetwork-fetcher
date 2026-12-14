<?php declare(strict_types=1);

namespace App\FeedFetcher;

use App\Entity\Profile as EntityProfile;
use App\Model\Profile as ModelProfile;
use App\Repository\ItemRepository;
use App\Settings\AppSettings;

/**
 * Decides per profile whether a scheduled run fetches it.
 *
 * The network's cron expression says when a run happens; this class says which
 * of the network's profiles take part:
 *
 * - fetchMode null:       every run (the old behaviour).
 * - fetchMode "interval": once the last attempt is fetchIntervalHours old.
 * - fetchMode "smart":    the interval follows how often the profile posted in
 *                         the last window days: window / posts, clamped to
 *                         [min, max] hours. One post a day gives 24 hours, four
 *                         a day the minimum, a quiet profile the maximum.
 *                         Window, min and max are admin settings (AppSettings).
 *
 * The last attempt counts whether it succeeded or failed, so a broken profile is
 * not asked every run either. A profile never fetched is always due.
 */
class FetchScheduler
{
    /**
     * A run's attempts spread over its duration, and the cron only fires at fixed
     * slots: without some slack a 24-hour profile fetched at 00:00:40 would miss
     * the 00:00 slot the next day and drift by one slot every day.
     */
    private const GRACE_MINUTES = 15;

    public function __construct(
        private readonly ItemRepository $itemRepository,
        private readonly AppSettings $settings,
    ) {
    }

    public function getWindowDays(): int
    {
        return $this->settings->getSmartFetchWindowDays();
    }

    /**
     * @template T of ModelProfile|EntityProfile
     * @param list<T> $profiles
     * @return list<T>
     */
    public function filterDue(array $profiles, \DateTimeImmutable $now): array
    {
        $recentCounts = $this->recentItemCounts($profiles, $now);

        return array_values(array_filter(
            $profiles,
            fn (ModelProfile|EntityProfile $profile): bool => $this->isDue($profile, $now, $recentCounts[$profile->getId()] ?? 0),
        ));
    }

    public function isDue(ModelProfile|EntityProfile $profile, \DateTimeImmutable $now, int $recentItemCount = 0): bool
    {
        $nextDue = $this->nextDue($profile, $recentItemCount);

        return $nextDue === null || $nextDue <= $now->modify(sprintf('+%d minutes', self::GRACE_MINUTES));
    }

    /**
     * When the profile is due next; null if it is due on every run (no own
     * schedule, or never attempted).
     */
    public function nextDue(ModelProfile|EntityProfile $profile, int $recentItemCount = 0): ?\DateTimeImmutable
    {
        $intervalMinutes = $this->intervalMinutes($profile, $recentItemCount);
        $lastAttempt = max($profile->getLastFetchSuccessDateTime(), $profile->getLastFetchFailureDateTime());

        if ($intervalMinutes === null || $lastAttempt === null) {
            return null;
        }

        return \DateTimeImmutable::createFromInterface($lastAttempt)->modify(sprintf('+%d minutes', $intervalMinutes));
    }

    /**
     * Minutes between two scheduled fetches; null = every run of the network.
     */
    public function intervalMinutes(ModelProfile|EntityProfile $profile, int $recentItemCount = 0): ?int
    {
        return match ($profile->getFetchMode()) {
            EntityProfile::FETCH_MODE_INTERVAL => $profile->getFetchIntervalHours() !== null
                ? max(1, $profile->getFetchIntervalHours()) * 60
                : null,
            EntityProfile::FETCH_MODE_SMART => $this->smartIntervalMinutes($recentItemCount),
            default => null,
        };
    }

    public function smartIntervalMinutes(int $recentItemCount): int
    {
        $min = $this->settings->getSmartFetchMinHours() * 60;
        $max = max($min, $this->settings->getSmartFetchMaxHours() * 60);

        if ($recentItemCount <= 0) {
            return $max;
        }

        $averageGap = intdiv($this->getWindowDays() * 24 * 60, $recentItemCount);

        return min($max, max($min, $averageGap));
    }

    public function recentItemCount(ModelProfile|EntityProfile $profile, \DateTimeImmutable $now): int
    {
        return $this->recentItemCounts([$profile], $now)[$profile->getId()] ?? 0;
    }

    /**
     * Only smart profiles need the count; one grouped query for all of them.
     *
     * @param list<ModelProfile|EntityProfile> $profiles
     * @return array<int, int>
     */
    public function recentItemCounts(array $profiles, \DateTimeImmutable $now): array
    {
        $ids = [];

        foreach ($profiles as $profile) {
            if ($profile->getFetchMode() === EntityProfile::FETCH_MODE_SMART && $profile->getId() !== null) {
                $ids[] = $profile->getId();
            }
        }

        if ($ids === []) {
            return [];
        }

        return $this->itemRepository->countByProfileIdsSince(
            $ids,
            $now->modify(sprintf('-%d days', $this->getWindowDays())),
        );
    }
}

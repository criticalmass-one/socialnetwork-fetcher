<?php declare(strict_types=1);

namespace App\ScrapeCreators;

use App\Entity\Profile;
use App\FeedFetcher\FetchScheduler;
use App\Repository\ProfileRepository;
use App\Repository\ScrapeCreatorsRequestRepository;
use App\Settings\AppSettings;

/**
 * Figures for the ScrapeCreators admin page: credits used and what they cost,
 * the live balance, and how many credits a day the current settings will use.
 */
class UsageOverview
{
    public function __construct(
        private readonly ScrapeCreatorsRequestRepository $requestRepository,
        private readonly ProfileRepository $profileRepository,
        private readonly FetchScheduler $fetchScheduler,
        private readonly ScrapeCreatorsInterface $scrapeCreators,
        private readonly AppSettings $settings,
        private readonly int $scrapeCreatorsMinIntervalHours = 24,
    ) {
    }

    public function cost(int $credits): float
    {
        return $credits * $this->settings->getScrapeCreatorsPricePer1000() / 1000;
    }

    /**
     * @return array{configured: bool, credits: ?int, error: ?string}
     */
    public function balance(): array
    {
        if (!$this->scrapeCreators->isConfigured()) {
            return ['configured' => false, 'credits' => null, 'error' => null];
        }

        try {
            return ['configured' => true, 'credits' => $this->scrapeCreators->getCreditBalance(), 'error' => null];
        } catch (ScrapeCreatorsException $e) {
            return ['configured' => true, 'credits' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return list<array{label: string, credits: int, requests: int, failed: int, cost: float}>
     */
    public function periods(\DateTimeImmutable $now): array
    {
        $periods = [
            'Heute' => $now->setTime(0, 0),
            'Letzte 7 Tage' => $now->modify('-7 days'),
            'Letzte 30 Tage' => $now->modify('-30 days'),
            'Dieser Monat' => $now->modify('first day of this month')->setTime(0, 0),
            'Gesamt (seit Aufzeichnung)' => null,
        ];

        $result = [];

        foreach ($periods as $label => $since) {
            $totals = $this->requestRepository->totalsSince($since);
            $result[] = $totals + ['label' => $label, 'cost' => $this->cost($totals['credits'])];
        }

        return $result;
    }

    /**
     * Credits per day for the last $days days, days without requests as zero.
     *
     * @return list<array{date: \DateTimeImmutable, credits: int, cost: float}>
     */
    public function daily(\DateTimeImmutable $now, int $days = 30): array
    {
        $start = $now->setTime(0, 0)->modify(sprintf('-%d days', $days - 1));
        $perDay = $this->requestRepository->creditsPerDaySince($start);
        $result = [];

        for ($day = $now->setTime(0, 0); $day >= $start; $day = $day->modify('-1 day')) {
            $credits = $perDay[$day->format('Y-m-d')] ?? 0;
            $result[] = ['date' => $day, 'credits' => $credits, 'cost' => $this->cost($credits)];
        }

        return $result;
    }

    /**
     * @return list<array{handle: ?string, credits: int, requests: int, cost: float}>
     */
    public function topHandles(\DateTimeImmutable $now): array
    {
        return array_map(
            fn (array $row): array => $row + ['cost' => $this->cost($row['credits'])],
            $this->requestRepository->topHandlesSince($now->modify('-30 days')),
        );
    }

    /**
     * Expected credits per day with the current profile settings: one request
     * per scheduled fetch (extra Instagram pages are rare and left out).
     *
     * @return array{profiles: int, byMode: array<string, array{profiles: int, creditsPerDay: float}>, creditsPerDay: float, costPerMonth: float}
     */
    public function projection(\DateTimeImmutable $now): array
    {
        $profiles = $this->profileRepository->findBy([
            'fetchProvider' => Profile::FETCH_PROVIDER_SCRAPECREATORS,
            'deleted' => false,
            'autoFetch' => true,
        ]);

        $recentCounts = $this->fetchScheduler->recentItemCounts($profiles, $now);
        $byMode = [];
        $total = 0.0;

        foreach ($profiles as $profile) {
            $intervalMinutes = $this->fetchScheduler->intervalMinutes($profile, $recentCounts[$profile->getId()] ?? 0)
                // Without an own rhythm the ScrapeCreators throttle applies; without
                // that either, every 15-minute run of the network.
                ?? ($this->scrapeCreatorsMinIntervalHours > 0 ? $this->scrapeCreatorsMinIntervalHours * 60 : 15);

            $perDay = 1440 / max(1, $intervalMinutes);
            $mode = $profile->getFetchMode() ?? 'default';
            $byMode[$mode]['profiles'] = ($byMode[$mode]['profiles'] ?? 0) + 1;
            $byMode[$mode]['creditsPerDay'] = ($byMode[$mode]['creditsPerDay'] ?? 0.0) + $perDay;
            $total += $perDay;
        }

        return [
            'profiles' => count($profiles),
            'byMode' => $byMode,
            'creditsPerDay' => $total,
            'costPerMonth' => $this->cost((int) round($total * 30)),
        ];
    }
}

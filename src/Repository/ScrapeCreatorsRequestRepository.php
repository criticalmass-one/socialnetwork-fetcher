<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\ScrapeCreatorsRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ScrapeCreatorsRequest>
 */
class ScrapeCreatorsRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScrapeCreatorsRequest::class);
    }

    /**
     * @return array{credits: int, requests: int, failed: int}
     */
    public function totalsSince(?\DateTimeImmutable $since = null): array
    {
        $qb = $this->createQueryBuilder('r')
            ->select('COALESCE(SUM(r.credits), 0) AS credits, COUNT(r.id) AS requests')
            ->addSelect('COALESCE(SUM(CASE WHEN r.credits = 0 THEN 1 ELSE 0 END), 0) AS failed');

        if ($since !== null) {
            $qb->where('r.requestedAt >= :since')->setParameter('since', $since);
        }

        $row = $qb->getQuery()->getSingleResult();

        return [
            'credits' => (int) $row['credits'],
            'requests' => (int) $row['requests'],
            'failed' => (int) $row['failed'],
        ];
    }

    /**
     * Credits per calendar day since $since, oldest first. Aggregated in PHP:
     * DQL has no portable DATE() and the row count (a few hundred a day) is small.
     *
     * @return array<string, int> 'Y-m-d' => credits
     */
    public function creditsPerDaySince(\DateTimeImmutable $since): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('r.requestedAt AS requestedAt, r.credits AS credits')
            ->where('r.requestedAt >= :since')
            ->andWhere('r.credits > 0')
            ->setParameter('since', $since)
            ->getQuery()
            ->getArrayResult();

        $perDay = [];

        foreach ($rows as $row) {
            $date = $row['requestedAt'] instanceof \DateTimeInterface
                ? $row['requestedAt']->format('Y-m-d')
                : substr((string) $row['requestedAt'], 0, 10);
            $perDay[$date] = ($perDay[$date] ?? 0) + (int) $row['credits'];
        }

        ksort($perDay);

        return $perDay;
    }

    /**
     * @return list<array{handle: ?string, credits: int, requests: int}>
     */
    public function topHandlesSince(\DateTimeImmutable $since, int $limit = 15): array
    {
        $rows = $this->createQueryBuilder('r')
            ->select('r.handle AS handle, SUM(r.credits) AS credits, COUNT(r.id) AS requests')
            ->where('r.requestedAt >= :since')
            ->setParameter('since', $since)
            ->groupBy('r.handle')
            ->orderBy('credits', 'DESC')
            ->addOrderBy('requests', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'handle' => $row['handle'],
            'credits' => (int) $row['credits'],
            'requests' => (int) $row['requests'],
        ], $rows);
    }
}

<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Group;
use App\Entity\PublicPageEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PublicPageEvent>
 */
class PublicPageEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PublicPageEvent::class);
    }

    /**
     * Count one more event on the row of the given day. Returns false when
     * there is none yet. Parallel first events may create two rows for a day;
     * later ones always go to the older one, so the sums stay right.
     */
    public function incrementSince(Group $group, string $type, ?string $url, \DateTimeImmutable $day): bool
    {
        $qb = $this->createQueryBuilder('e')
            ->select('e.id', 'e.url')
            ->andWhere('e.group = :group')
            ->andWhere('e.type = :type')
            ->andWhere('e.occurredAt >= :day')
            ->setParameter('group', $group)
            ->setParameter('type', $type)
            ->setParameter('day', $day)
            ->orderBy('e.id', 'ASC');

        if ($url === null) {
            $qb->andWhere('e.url IS NULL')->setMaxResults(1);
        } else {
            $qb->andWhere('e.url = :url')->setParameter('url', $url);
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            // MariaDB compares case-insensitively, but post links differ by case.
            if ($row['url'] !== $url) {
                continue;
            }

            return $this->getEntityManager()
                ->createQuery('UPDATE ' . PublicPageEvent::class . ' e SET e.hits = e.hits + 1 WHERE e.id = :id')
                ->setParameter('id', $row['id'])
                ->execute() > 0;
        }

        return false;
    }

    public function countByGroupAndType(Group $group, string $type, ?\DateTimeImmutable $since = null): int
    {
        $qb = $this->createQueryBuilder('e')
            ->select('SUM(e.hits)')
            ->andWhere('e.group = :group')
            ->andWhere('e.type = :type')
            ->setParameter('group', $group)
            ->setParameter('type', $type);

        if ($since !== null) {
            $qb->andWhere('e.occurredAt >= :since')->setParameter('since', $since);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<array{url: string, count: int}>
     */
    public function topClickedUrls(Group $group, int $limit = 10): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('e.url AS url', 'SUM(e.hits) AS cnt')
            ->andWhere('e.group = :group')
            ->andWhere('e.type = :type')
            ->andWhere('e.url IS NOT NULL')
            ->setParameter('group', $group)
            ->setParameter('type', PublicPageEvent::TYPE_CLICK)
            ->groupBy('e.url')
            ->orderBy('cnt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (array $row): array => ['url' => (string) $row['url'], 'count' => (int) $row['cnt']],
            $rows,
        );
    }
}

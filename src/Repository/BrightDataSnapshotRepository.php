<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\BrightDataSnapshot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BrightDataSnapshot> */
class BrightDataSnapshotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BrightDataSnapshot::class);
    }

    /** @return list<BrightDataSnapshot> */
    public function findOpen(): array
    {
        return $this->findBy(['status' => BrightDataSnapshot::OPEN_STATUSES], ['id' => 'ASC']);
    }
}

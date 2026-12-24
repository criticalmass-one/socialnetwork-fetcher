<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\BrightDataSnapshotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One collection at Bright Data: requested for many profiles of a network at
 * once, finished minutes later and then imported by a following run.
 */
#[ORM\Table(name: 'bright_data_snapshot')]
#[ORM\Index(name: 'idx_bds_status', columns: ['status'])]
#[ORM\Entity(repositoryClass: BrightDataSnapshotRepository::class)]
class BrightDataSnapshot
{
    /** Stored before the request, so a crash in between never orders twice. */
    public const STATUS_REQUESTING = 'requesting';
    public const STATUS_RUNNING = 'running';
    /** Loaded at least once, so the posts are paid for, but not stored yet. Kept in the database, a later run needs to know. */
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_IMPORTED = 'imported';
    public const STATUS_FAILED = 'failed';
    /** Given up because our side could not store it. The posts are paid for, so its profiles are not ordered again. */
    public const STATUS_NOT_STORED = 'not_stored';
    public const OPEN_STATUSES = [self::STATUS_REQUESTING, self::STATUS_RUNNING, self::STATUS_DELIVERED];
    /** While a profile is part of such a collection, it is not requested. */
    public const BLOCKING_STATUSES = [...self::OPEN_STATUSES, self::STATUS_NOT_STORED];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'snapshot_id', type: Types::STRING, length: 64, nullable: true)]
    private ?string $snapshotId = null;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::STATUS_REQUESTING;

    /** Returned rows including error rows, the closest figure to what is billed. */
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $records = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /**
     * @param array<int, string> $profileUrls profile id => requested URL
     */
    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 64)]
        private string $network,
        #[ORM\Column(name: 'profile_urls', type: Types::JSON)]
        private array $profileUrls,
        #[ORM\Column(name: 'requested_at', type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $requestedAt,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSnapshotId(): ?string
    {
        return $this->snapshotId;
    }

    public function getNetwork(): string
    {
        return $this->network;
    }

    /** @return array<int, string> */
    public function getProfileUrls(): array
    {
        return $this->profileUrls;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getRecords(): ?int
    {
        return $this->records;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function markRunning(string $snapshotId): void
    {
        $this->snapshotId = $snapshotId;
        $this->status = self::STATUS_RUNNING;
    }

    public function markDelivered(): void
    {
        $this->status = self::STATUS_DELIVERED;
    }

    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }

    public function markImported(int $records, \DateTimeImmutable $now): void
    {
        $this->records = $records;
        $this->status = self::STATUS_IMPORTED;
        $this->finishedAt = $now;
    }

    public function markFailed(string $error, \DateTimeImmutable $now): void
    {
        $this->error = $error;
        $this->status = self::STATUS_FAILED;
        $this->finishedAt = $now;
    }

    public function markNotStored(string $error, \DateTimeImmutable $now): void
    {
        $this->markFailed($error, $now);
        $this->status = self::STATUS_NOT_STORED;
    }

    /** Lets the next run load the collection again. */
    public function reopen(): void
    {
        $this->error = null;
        $this->status = self::STATUS_DELIVERED;
        $this->finishedAt = null;
    }

    /**
     * Releases all other profiles, their part of the collection is done.
     *
     * @param list<int> $profileIds
     */
    public function keepProfiles(array $profileIds): void
    {
        $this->profileUrls = array_intersect_key($this->profileUrls, array_flip($profileIds));
    }
}

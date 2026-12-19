<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\ScrapeCreatorsRequestRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One request to the ScrapeCreators API, for the usage and cost overview.
 * Written by ScrapeCreatorsUsageRecorder (plain DBAL insert, so it never mixes
 * into the fetch run's unit of work). Successful requests cost one credit,
 * failed ones (private/deleted accounts, errors) are not charged.
 */
#[ORM\Table(name: 'scrape_creators_request')]
#[ORM\Index(name: 'idx_scr_requested_at', columns: ['requested_at'])]
#[ORM\Entity(repositoryClass: ScrapeCreatorsRequestRepository::class)]
class ScrapeCreatorsRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'requested_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(type: 'string', length: 128)]
    private string $endpoint;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $handle = null;

    #[ORM\Column(name: 'http_status', type: 'integer', nullable: true)]
    private ?int $httpStatus = null;

    #[ORM\Column(type: 'integer')]
    private int $credits = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $error = null;

    public function __construct(\DateTimeImmutable $requestedAt, string $endpoint, ?string $handle, ?int $httpStatus, int $credits, ?string $error = null)
    {
        $this->requestedAt = $requestedAt;
        $this->endpoint = $endpoint;
        $this->handle = $handle;
        $this->httpStatus = $httpStatus;
        $this->credits = $credits;
        $this->error = $error;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function getHandle(): ?string
    {
        return $this->handle;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function getCredits(): int
    {
        return $this->credits;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}

<?php declare(strict_types=1);

namespace App\ScrapeCreators;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Log\LoggerInterface;

/**
 * Writes one row per ScrapeCreators request into scrape_creators_request.
 * A plain DBAL insert, so it does not depend on the state of the EntityManager
 * during a fetch run. Recording must never break a fetch: errors are logged.
 */
class ScrapeCreatorsUsageRecorder
{
    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function record(string $endpoint, ?string $handle, ?int $httpStatus, int $credits, ?string $error = null): void
    {
        try {
            $this->connection->insert('scrape_creators_request', [
                'requested_at' => new \DateTimeImmutable(),
                'endpoint' => mb_substr($endpoint, 0, 128),
                'handle' => $handle !== null ? mb_substr($handle, 0, 255) : null,
                'http_status' => $httpStatus,
                'credits' => $credits,
                'error' => $error,
            ], [
                'requested_at' => Types::DATETIME_IMMUTABLE,
                'endpoint' => Types::STRING,
                'handle' => Types::STRING,
                'http_status' => Types::INTEGER,
                'credits' => Types::INTEGER,
                'error' => Types::TEXT,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('ScrapeCreators-Verbrauch nicht gespeichert: %s', $e->getMessage()));
        }
    }
}

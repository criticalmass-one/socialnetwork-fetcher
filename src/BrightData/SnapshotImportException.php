<?php declare(strict_types=1);

namespace App\BrightData;

/** Some profiles of a collection could not be stored; the others were imported. */
class SnapshotImportException extends \RuntimeException
{
    /** @param list<int> $profileIds profiles whose posts could not be stored */
    public function __construct(
        public readonly array $profileIds,
        public readonly int $newItems,
        \Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}

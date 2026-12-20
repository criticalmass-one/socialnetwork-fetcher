<?php declare(strict_types=1);

namespace App\BrightData;

/** The collection itself failed or was cancelled; polling again is pointless. */
class BrightDataSnapshotFailedException extends BrightDataException
{
}

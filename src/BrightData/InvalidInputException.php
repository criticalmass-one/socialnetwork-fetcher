<?php declare(strict_types=1);

namespace App\BrightData;

/**
 * Bright Data rejected the whole request because of one address. Nothing was
 * ordered, so it can be sent again without it.
 */
class InvalidInputException extends BrightDataException
{
    public function __construct(
        public readonly string $url,
        string $message,
    ) {
        parent::__construct($message);
    }
}

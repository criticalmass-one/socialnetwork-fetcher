<?php declare(strict_types=1);

namespace App\MediaDownloader;

/** The message is short enough to be stored and shown; the full output is only meant for the log. */
class YtDlpException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $output,
    ) {
        parent::__construct($message);
    }
}

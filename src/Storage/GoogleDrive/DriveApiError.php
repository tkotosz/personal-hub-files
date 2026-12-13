<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

/** Google Drive answered a call with an error status; the body says why. */
final class DriveApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $body, string $message)
    {
        parent::__construct($message);
    }
}

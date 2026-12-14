<?php

declare(strict_types=1);

namespace App\Uploads;

use PersonalHub\Sdk\Purge\Purger;
use Psr\Clock\ClockInterface;

/**
 * Upload grants are forgotten 7 days after they expire, used or not: a week is enough to look
 * into an upload, and a grant holds nothing the file record does not. Runs with the daily purge,
 * but with this cutoff of its own, not the retention cutoff of deleted things.
 */
final class UploadGrantPurger implements Purger
{
    public const KEEP = 'P7D';

    public function __construct(
        private readonly UploadGrants $grants,
        private readonly ClockInterface $clock,
    ) {
    }

    public function name(): string
    {
        return 'upload-grants';
    }

    public function purge(\DateTimeImmutable $deletedBefore): int
    {
        return $this->grants->forgetExpiredBefore($this->clock->now()->sub(new \DateInterval(self::KEEP)));
    }
}

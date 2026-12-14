<?php

declare(strict_types=1);

namespace App\Uploads;

use PersonalHub\Sdk\Purge\Purger;

/** Upload grants that expired before the retention cutoff are forgotten, used or not. */
final class UploadGrantPurger implements Purger
{
    public function __construct(private readonly UploadGrants $grants)
    {
    }

    public function name(): string
    {
        return 'upload-grants';
    }

    public function purge(\DateTimeImmutable $deletedBefore): int
    {
        return $this->grants->forgetExpiredBefore($deletedBefore);
    }
}

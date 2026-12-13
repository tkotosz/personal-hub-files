<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * The files service works only with the objects it created in the hub's root folder or found
 * there by a scan. Anything else in the owner's Drive (full access lets it see all of it) is
 * never listed, read, changed or deleted: asking for it is a bug, refused before any call.
 */
final class OutsideHubFolder extends \LogicException
{
    public function __construct(string $ref)
    {
        parent::__construct(sprintf('The files service works only in its own Drive folder: "%s" is not one of its objects.', $ref));
    }
}

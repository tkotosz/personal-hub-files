<?php

declare(strict_types=1);

namespace App\Storage;

/** An object the service cannot take over: this storage has none of the owner's own, or the object has no bytes (a Google Docs file) or no checksum. */
final class CannotAdopt extends \RuntimeException
{
}

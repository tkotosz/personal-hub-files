<?php

declare(strict_types=1);

namespace App\Storage;

/** An object already in the storage that the service did not create (a file the owner picked in Drive). */
final class ForeignObject
{
    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly int $size,
        public readonly string $mediaType,
        public readonly string $sha256,
    ) {
    }
}

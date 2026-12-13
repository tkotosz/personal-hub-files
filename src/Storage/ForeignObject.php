<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * An object in the storage the service did not create: a file or folder the owner picked in
 * Drive, or one found in a granted folder. A folder has no size or checksum; a Google Docs file
 * (`application/vnd.google-apps.*`) has no bytes and cannot be kept.
 */
final class ForeignObject
{
    public const FOLDER = 'application/vnd.google-apps.folder';

    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly int $size,
        public readonly string $mediaType,
        public readonly string $sha256,
    ) {
    }

    public function isFolder(): bool
    {
        return $this->mediaType === self::FOLDER;
    }

    /** A file with bytes to keep (not a folder, not a Google Docs file, with a checksum). */
    public function isKeepable(): bool
    {
        return !str_starts_with($this->mediaType, 'application/vnd.google-apps.') && $this->sha256 !== '';
    }
}

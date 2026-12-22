<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * An object found in the hub's folder in the storage (Drive) by a scan: a folder, or a file the
 * owner may have put there by hand. A folder has no size or checksum; a Google Docs file
 * (`application/vnd.google-apps.*`) has no bytes and cannot be kept.
 */
final class StoredObject
{
    public const FOLDER = 'application/vnd.google-apps.folder';

    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly int $size,
        public readonly string $mediaType,
        public readonly string $sha256,
        /** Drive has no sha256 of some files (those a Google Takeout puts there), only this one. */
        public readonly string $md5 = '',
    ) {
    }

    public function isFolder(): bool
    {
        return $this->mediaType === self::FOLDER;
    }

    /** A file with bytes to keep (not a folder, not a Google Docs file, with a checksum). */
    public function isKeepable(): bool
    {
        return !str_starts_with($this->mediaType, 'application/vnd.google-apps.') && $this->sha256 . $this->md5 !== '';
    }
}

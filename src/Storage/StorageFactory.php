<?php

declare(strict_types=1);

namespace App\Storage;

use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\GoogleDriveStorage;
use Doctrine\DBAL\Connection;

/**
 * The storage FILES_STORAGE names: `google-drive` (with the read cache) or `local-disk`; and its
 * tree for the scan (Drive), or none (local disk).
 */
final class StorageFactory
{
    public function __construct(
        private readonly string $storageName,
        private readonly string $dataDirectory,
        private readonly string $cacheDirectory,
        private readonly int $cacheMaxBytes,
        private readonly string $driveRoot,
        private readonly DriveClient $drive,
        private readonly Connection $db,
    ) {
    }

    public function create(): Storage
    {
        return match ($this->storageName) {
            'google-drive' => new ReadCache(new GoogleDriveStorage($this->drive, $this->db, $this->driveRoot), $this->cacheDirectory . '/read', $this->cacheMaxBytes),
            'local-disk' => new LocalDiskStorage($this->dataDirectory),
            default => throw new \InvalidArgumentException(sprintf('FILES_STORAGE must be google-drive or local-disk, not "%s".', $this->storageName)),
        };
    }

    public function tree(): StorageTree
    {
        return $this->storageName === 'google-drive'
            ? new GoogleDriveStorage($this->drive, $this->db, $this->driveRoot)
            : new NoStorageTree();
    }
}

<?php

declare(strict_types=1);

namespace App\Files;

use App\Storage\Storage;
use Doctrine\DBAL\Connection;
use PersonalHub\Sdk\Purge\Purger;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Files deleted before the cutoff are removed for good: from the storage, then the record. A file
 * that left the hub's Drive folder by hand is not the hub's to delete: only its record goes.
 */
final class FilePurger implements Purger
{
    public function __construct(
        private readonly Connection $db,
        private readonly Storage $storage,
        private readonly EventRecorder $events,
    ) {
    }

    public function name(): string
    {
        return 'files';
    }

    public function purge(\DateTimeImmutable $deletedBefore): int
    {
        $rows = $this->db->fetchAllAssociative('SELECT id, path, storage_ref, left_storage_at FROM files WHERE deleted_at < ?', [$deletedBefore->format('c')]);
        foreach ($rows as $row) {
            if ($row['left_storage_at'] === null) {
                $this->storage->delete((string) $row['storage_ref']);
            }
            $this->db->transactional(function (Connection $db) use ($row): void {
                $db->executeStatement('DELETE FROM files WHERE id = ?', [$row['id']]);
                $this->events->record('files.file.purged', (string) $row['id'], ['id' => $row['id'], 'path' => $row['path']]);
            });
        }

        return count($rows);
    }
}

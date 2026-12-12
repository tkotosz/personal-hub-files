<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\Storage;
use Doctrine\DBAL\Connection;

/**
 * Objects in the owner's Google Drive, under one root folder (`personal-hub`, FILES_DRIVE_ROOT),
 * mirroring the platform's paths so the owner can browse them in Drive. The service's
 * database keeps path → Drive id for files (the `ref`) and for folders (`drive_folders`), so
 * nothing is looked up by name in Drive, which allows the same name twice in one folder.
 */
final class GoogleDriveStorage implements Storage
{
    private const FOLDER = 'application/vnd.google-apps.folder';

    public function __construct(
        private readonly DriveClient $drive,
        private readonly Connection $db,
        private readonly string $rootName,
    ) {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        if ($ref !== null) {
            return $this->drive->upload($localFile, $mediaType, ['name' => $path->name()], $ref);
        }

        return $this->drive->upload($localFile, $mediaType, ['name' => $path->name(), 'parents' => [$this->folderId($path->parent())]], null);
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        return $this->drive->download($ref, $range === null ? null : sprintf('bytes=%d-%d', $range->start, $range->end));
    }

    public function trash(string $ref): void
    {
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['trashed' => true]);
    }

    public function untrash(string $ref): void
    {
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['trashed' => false]);
    }

    public function delete(string $ref): void
    {
        $this->drive->call('DELETE', '/files/' . rawurlencode($ref));
    }

    public function move(string $ref, Path $to): string
    {
        $current = $this->drive->call('GET', '/files/' . rawurlencode($ref), null, ['fields' => 'parents']);
        $parents = is_array($current['parents'] ?? null) ? implode(',', array_filter($current['parents'], 'is_string')) : '';
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['name' => $to->name()], array_filter([
            'addParents' => $this->folderId($to->parent()),
            'removeParents' => $parents,
        ]));

        return $ref;
    }

    public function copy(string $ref, Path $to): string
    {
        $copy = $this->drive->call('POST', '/files/' . rawurlencode($ref) . '/copy', ['name' => $to->name(), 'parents' => [$this->folderId($to->parent())]], ['fields' => 'id']);
        if (!is_string($copy['id'] ?? null)) {
            throw new \RuntimeException('Google Drive: the copy gave no id.');
        }

        return $copy['id'];
    }

    public function status(): string
    {
        return $this->drive->isConnected() ? 'ok' : 'not connected';
    }

    /** The Drive id of a directory (the root folder for null), created when missing. */
    private function folderId(?Path $directory): string
    {
        $key = $directory === null ? '' : $directory->value;
        $known = $this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', [$key]);
        if (is_string($known)) {
            return $known;
        }
        $parent = $directory === null ? null : $this->folderId($directory->parent());
        $created = $this->drive->call('POST', '/files', array_filter([
            'name' => $directory === null ? $this->rootName : $directory->name(),
            'mimeType' => self::FOLDER,
            'parents' => $parent === null ? null : [$parent],
        ]), ['fields' => 'id']);
        if (!is_string($created['id'] ?? null)) {
            throw new \RuntimeException('Google Drive: creating a folder gave no id.');
        }
        $this->db->executeStatement('INSERT INTO drive_folders (path, drive_id) VALUES (?, ?) ON CONFLICT (path) DO NOTHING', [$key, $created['id']]);

        return (string) $this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', [$key]);
    }
}

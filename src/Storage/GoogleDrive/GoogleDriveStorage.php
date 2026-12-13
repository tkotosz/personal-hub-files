<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\CannotAdopt;
use App\Storage\FolderHasForeignFiles;
use App\Storage\ForeignObject;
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

    /**
     * Its folder may have been trashed with its directory meanwhile (or never mapped again
     * since): the file comes back into the folder its path has now, created when missing.
     */
    public function untrash(string $ref, Path $path): void
    {
        $folder = $this->folderId($path->parent());
        $parents = $this->parents($ref);
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['trashed' => false], in_array($folder, $parents, true) ? [] : array_filter([
            'addParents' => $folder,
            'removeParents' => implode(',', $parents),
        ]));
    }

    public function trashDirectory(Path $directory): void
    {
        $folder = $this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', [$directory->value]);
        if (!is_string($folder)) {
            return; // never created in Drive: nothing to trash
        }
        try {
            $this->drive->call('PATCH', '/files/' . rawurlencode($folder), ['trashed' => true]);
        } catch (DriveApiError $e) {
            // Drive: "The user has not granted the app … write access to the child file …"
            if ($e->status === 403 && str_contains($e->body, 'child file')) {
                throw new FolderHasForeignFiles($directory);
            }
            throw $e;
        }
        // Folders made later for these paths are new ones; the trashed ones stay with their files.
        $this->db->executeStatement('DELETE FROM drive_folders WHERE path = ? OR starts_with(path, ?)', [$directory->value, $directory->value . '/']);
    }

    private const FIELDS = 'id,name,mimeType,size,sha256Checksum,trashed';

    public function describeForeign(string $ref): ForeignObject
    {
        $file = $this->drive->call('GET', '/files/' . rawurlencode($ref), null, ['fields' => self::FIELDS]);
        if (($file['trashed'] ?? false) === true) {
            throw new CannotAdopt('It is in the Drive trash.');
        }
        $object = self::foreign($file, $ref);
        if (!$object->isFolder() && !$object->isKeepable()) {
            throw new CannotAdopt(str_starts_with($object->mediaType, 'application/vnd.google-apps.')
                ? sprintf('"%s" is a Google Docs, Sheets or other Google file: it has no file to keep (download it as a file in Drive first).', $object->name)
                : 'Google Drive gave no size or checksum for the file.');
        }

        return $object;
    }

    public function children(string $folderRef): array
    {
        $children = [];
        $page = null;
        do {
            $answer = $this->drive->call('GET', '/files', null, array_filter([
                'q' => sprintf("'%s' in parents and trashed = false", str_replace("'", "\\'", $folderRef)),
                'fields' => 'nextPageToken,files(' . self::FIELDS . ')',
                'pageSize' => '1000',
                'pageToken' => $page,
            ], static fn (?string $v): bool => $v !== null));
            foreach (is_array($answer['files'] ?? null) ? $answer['files'] : [] as $file) {
                if (is_array($file) && is_string($file['id'] ?? null)) {
                    $children[] = self::foreign($file, $file['id']);
                }
            }
            $page = is_string($answer['nextPageToken'] ?? null) ? $answer['nextPageToken'] : null;
        } while ($page !== null);

        return $children;
    }

    public function rootRef(): ?string
    {
        $root = $this->db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = ''");

        return is_string($root) ? $root : null;
    }

    public function rememberFolder(Path $directory, string $folderRef): void
    {
        $this->db->executeStatement('INSERT INTO drive_folders (path, drive_id) VALUES (?, ?) ON CONFLICT (path) DO NOTHING', [$directory->value, $folderRef]);
    }

    /** @param array<mixed> $file */
    private static function foreign(array $file, string $ref): ForeignObject
    {
        $sha256 = $file['sha256Checksum'] ?? null;
        $size = $file['size'] ?? null;

        return new ForeignObject(
            $ref,
            is_string($file['name'] ?? null) ? $file['name'] : $ref,
            is_numeric($size) ? (int) $size : 0,
            is_string($file['mimeType'] ?? null) ? $file['mimeType'] : 'application/octet-stream',
            is_string($sha256) ? $sha256 : '',
        );
    }

    public function adopt(string $ref, Path $path): string
    {
        $folder = $this->folderId($path->parent());
        $parents = $this->parents($ref);
        if (in_array($folder, $parents, true)) {
            return $ref;
        }
        try {
            $this->drive->call('PATCH', '/files/' . rawurlencode($ref), [], array_filter([
                'addParents' => $folder,
                'removeParents' => implode(',', $parents),
            ]));
        } catch (DriveApiError $e) {
            if ($e->status !== 403) {
                throw $e;
            }
            // The owner's own folder does not let the service move it: it stays where it is.
        }

        return $ref;
    }

    public function delete(string $ref): void
    {
        $this->drive->call('DELETE', '/files/' . rawurlencode($ref));
    }

    public function move(string $ref, Path $to): string
    {
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['name' => $to->name()], array_filter([
            'addParents' => $this->folderId($to->parent()),
            'removeParents' => implode(',', $this->parents($ref)),
        ]));

        return $ref;
    }

    /** @return list<string> the Drive ids of the object's parent folders */
    private function parents(string $ref): array
    {
        $current = $this->drive->call('GET', '/files/' . rawurlencode($ref), null, ['fields' => 'parents']);

        return is_array($current['parents'] ?? null) ? array_values(array_filter($current['parents'], 'is_string')) : [];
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

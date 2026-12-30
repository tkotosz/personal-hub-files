<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\FolderHasForeignFiles;
use App\Storage\ObjectWhereabouts;
use App\Storage\OutsideHubFolder;
use App\Storage\Storage;
use App\Storage\StorageTree;
use App\Storage\StoredObject;
use Doctrine\DBAL\Connection;

/**
 * Objects in the owner's Google Drive, under one root folder (`personal-hub`, FILES_DRIVE_ROOT),
 * mirroring the platform's paths so the owner can browse them in Drive. The service's database
 * keeps path → Drive id for files (the `ref`) and for folders (`drive_folders`), so nothing is
 * looked up by name in Drive, which allows the same name twice in one folder.
 *
 * The connection has full Drive access (scope `drive`), so the owner's own changes in the hub's
 * folder are visible to the scan. The service still works only inside its root folder: every
 * call on an existing object first checks that the object is one of the hub's (created by the
 * service, or found under the root by a scan: `drive_objects`, `drive_folders`), and refuses
 * anything else before calling Drive (OutsideHubFolder). The one look outside is finding the
 * root folder itself by its name in My Drive.
 */
final class GoogleDriveStorage implements Storage, StorageTree
{
    private const FOLDER = 'application/vnd.google-apps.folder';
    private const FIELDS = 'id,name,mimeType,size,sha256Checksum,md5Checksum,trashed,parents';

    public function __construct(
        private readonly DriveClient $drive,
        private readonly Connection $db,
        private readonly string $rootName,
    ) {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        if ($ref !== null) {
            $this->mustBeOurs($ref);

            return $this->drive->upload($localFile, $mediaType, ['name' => $path->name()], $ref);
        }

        return $this->own($this->drive->upload($localFile, $mediaType, ['name' => $path->name(), 'parents' => [$this->folderId($path->parent())]], null));
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        $this->mustBeOurs($ref);

        return $this->drive->download($ref, $range === null ? null : sprintf('bytes=%d-%d', $range->start, $range->end));
    }

    public function trash(string $ref): void
    {
        $this->mustBeOurs($ref);
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['trashed' => true]);
    }

    /**
     * Its folder may have been trashed with its directory meanwhile (or never mapped again
     * since): the file comes back into the folder its path has now, created when missing.
     */
    public function untrash(string $ref, Path $path): void
    {
        $this->mustBeOurs($ref);
        $folder = $this->folderId($path->parent());
        $parents = $this->parents($ref);
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['trashed' => false], in_array($folder, $parents, true) ? [] : array_filter([
            'addParents' => $folder,
            'removeParents' => implode(',', $parents),
        ]));
    }

    public function makeDirectory(Path $directory): void
    {
        $this->folderId($directory);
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

    public function delete(string $ref): void
    {
        $this->mustBeOurs($ref);
        $this->drive->call('DELETE', '/files/' . rawurlencode($ref));
        $this->db->executeStatement('DELETE FROM drive_objects WHERE drive_id = ?', [$ref]);
    }

    public function move(string $ref, Path $to): string
    {
        $this->mustBeOurs($ref);
        $this->drive->call('PATCH', '/files/' . rawurlencode($ref), ['name' => $to->name()], array_filter([
            'addParents' => $this->folderId($to->parent()),
            'removeParents' => implode(',', $this->parents($ref)),
        ]));

        return $ref;
    }

    public function copy(string $ref, Path $to): string
    {
        $this->mustBeOurs($ref);
        $copy = $this->drive->call('POST', '/files/' . rawurlencode($ref) . '/copy', ['name' => $to->name(), 'parents' => [$this->folderId($to->parent())]], ['fields' => 'id']);
        if (!is_string($copy['id'] ?? null)) {
            throw new \RuntimeException('Google Drive: the copy gave no id.');
        }

        return $this->own($copy['id']);
    }

    public function status(): string
    {
        return $this->drive->isConnected() ? 'ok' : 'not connected';
    }

    // --- The tree, for the scan

    public function root(): ?string
    {
        $known = $this->db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = ''");
        if (is_string($known)) {
            return $known;
        }
        // The one look outside the root: the root itself, by its name in My Drive (made by an
        // earlier connection, or by the owner). The oldest wins when there are several.
        $answer = $this->drive->call('GET', '/files', null, [
            'q' => sprintf("name = '%s' and 'root' in parents and mimeType = '%s' and trashed = false", str_replace("'", "\\'", $this->rootName), self::FOLDER),
            'fields' => 'files(id)',
            'orderBy' => 'createdTime',
            'pageSize' => '1',
        ]);
        $found = is_array($answer['files'] ?? null) && is_array($answer['files'][0] ?? null) ? ($answer['files'][0]['id'] ?? null) : null;
        if (!is_string($found)) {
            return null;
        }
        $this->db->executeStatement("INSERT INTO drive_folders (path, drive_id) VALUES ('', ?) ON CONFLICT (path) DO NOTHING", [$found]);

        return (string) $this->db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = ''");
    }

    public function children(string $folderRef): array
    {
        if ($this->db->fetchOne('SELECT 1 FROM drive_folders WHERE drive_id = ?', [$folderRef]) === false) {
            throw new OutsideHubFolder($folderRef);
        }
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
                    $object = self::stored($file, $file['id']);
                    if (!$object->isFolder()) {
                        $this->own($object->ref); // found under the root: the hub's from now on
                    }
                    $children[] = $object;
                }
            }
            $page = is_string($answer['nextPageToken'] ?? null) ? $answer['nextPageToken'] : null;
        } while ($page !== null);

        return $children;
    }

    public function rememberFolder(Path $directory, string $folderRef): void
    {
        $this->db->executeStatement(
            'INSERT INTO drive_folders (path, drive_id) VALUES (?, ?) ON CONFLICT (path) DO UPDATE SET drive_id = excluded.drive_id',
            [$directory->value, $folderRef],
        );
        // A folder moved or renamed by hand keeps its id: no other path may point to it.
        $this->db->executeStatement('DELETE FROM drive_folders WHERE drive_id = ? AND path <> ?', [$folderRef, $directory->value]);
    }

    public function folders(): array
    {
        return array_values(array_filter($this->db->fetchFirstColumn("SELECT drive_id FROM drive_folders WHERE path <> ''"), 'is_string'));
    }

    public function forgetFolders(array $gone): void
    {
        $this->db->executeStatement(
            "DELETE FROM drive_folders WHERE path <> '' AND drive_id = ANY(?::text[])",
            ['{' . implode(',', array_map(static fn (string $id): string => '"' . addcslashes($id, '"\\') . '"', $gone)) . '}'],
        );
    }

    public function whereIs(string $ref): ObjectWhereabouts
    {
        $this->mustBeOurs($ref);
        try {
            $file = $this->drive->call('GET', '/files/' . rawurlencode($ref), null, ['fields' => 'trashed,parents']);
        } catch (DriveApiError $e) {
            if ($e->status === 404) {
                return ObjectWhereabouts::LeftTheHub; // deleted for good in Drive
            }
            throw $e;
        }
        $parents = is_array($file['parents'] ?? null) ? array_values(array_filter($file['parents'], 'is_string')) : [];
        $inHubFolder = $parents !== [] && (int) $this->db->fetchOne('SELECT count(*) FROM drive_folders WHERE drive_id = ANY(?::text[])', ['{' . implode(',', array_map(static fn (string $id): string => '"' . addcslashes($id, '"\\') . '"', $parents)) . '}']) > 0;

        return ($file['trashed'] ?? false) === true && $inHubFolder ? ObjectWhereabouts::Trashed : ObjectWhereabouts::LeftTheHub;
    }

    // --- Inside the root only

    /** Refuses, before any call to Drive, an object the hub neither created nor found under its root. */
    private function mustBeOurs(string $ref): void
    {
        if ($this->db->fetchOne('SELECT 1 FROM drive_objects WHERE drive_id = ?', [$ref]) === false
            && $this->db->fetchOne('SELECT 1 FROM drive_folders WHERE drive_id = ?', [$ref]) === false) {
            throw new OutsideHubFolder($ref);
        }
    }

    /** Records an object as the hub's: one it created, or found under its root. */
    private function own(string $ref): string
    {
        $this->db->executeStatement('INSERT INTO drive_objects (drive_id, created_at) VALUES (?, now()) ON CONFLICT DO NOTHING', [$ref]);

        return $ref;
    }

    /** @param array<mixed> $file */
    private static function stored(array $file, string $ref): StoredObject
    {
        $sha256 = $file['sha256Checksum'] ?? null;
        $md5 = $file['md5Checksum'] ?? null;
        $size = $file['size'] ?? null;

        return new StoredObject(
            $ref,
            is_string($file['name'] ?? null) ? $file['name'] : $ref,
            is_numeric($size) ? (int) $size : 0,
            is_string($file['mimeType'] ?? null) ? $file['mimeType'] : 'application/octet-stream',
            is_string($sha256) ? $sha256 : '',
            is_string($md5) ? $md5 : '',
        );
    }

    /** @return list<string> the Drive ids of the object's parent folders */
    private function parents(string $ref): array
    {
        $current = $this->drive->call('GET', '/files/' . rawurlencode($ref), null, ['fields' => 'parents']);

        return is_array($current['parents'] ?? null) ? array_values(array_filter($current['parents'], 'is_string')) : [];
    }

    /** The Drive id of a directory (the root folder for null), created when missing. */
    private function folderId(?Path $directory): string
    {
        if ($directory === null) {
            $root = $this->root();
            if ($root !== null) {
                return $root;
            }
        }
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

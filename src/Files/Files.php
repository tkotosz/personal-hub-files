<?php

declare(strict_types=1);

namespace App\Files;

use App\Access\AccessRules;
use App\Access\Caller;
use App\Storage\FolderHasForeignFiles;
use App\Storage\GoogleDrive\DriveConnection;
use App\Storage\ObjectWhereabouts;
use App\Storage\Storage;
use App\Storage\StorageTree;
use App\Storage\StoredObject;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Write side, by path (the HTTP API) and by id (GraphQL). Bytes go to the storage first, then
 * the record and its event in one transaction; a record that cannot be written leaves a new
 * object behind for nobody, so the object is removed again.
 */
final class Files
{
    public function __construct(
        private readonly Connection $db,
        private readonly Storage $storage,
        private readonly FileRecords $records,
        private readonly AccessRules $access,
        private readonly EventRecorder $events,
        private readonly DriveConnection $drive,
        private readonly StorageTree $tree,
        private readonly SearchDocuments $search,
    ) {
    }

    /**
     * Creates or replaces the file at a path with the content of a local (spooled) file.
     *
     * @return array{file: array<string, mixed>, created: bool}
     */
    public function put(Caller $caller, Path $path, string $localFile, string $sha256, int $size, string $mediaType, bool $mustNotExist): array
    {
        $this->mayWrite($caller, $path);
        if ($this->records->directoryExists($path)) {
            throw FilesError::conflict(sprintf('"%s" is a directory.', $path->value));
        }
        $this->checkAncestors($path);
        $existing = $this->records->findByPath($path);
        if ($existing !== null && $mustNotExist) {
            throw FilesError::preconditionFailed(sprintf('"%s" exists.', $path->value));
        }
        if ($existing !== null) {
            $ref = $this->storage->put($path, $localFile, $mediaType, (string) $existing['storageRef']);
            $id = (string) $existing['id'];
            $this->db->transactional(function (Connection $db) use ($id, $ref, $size, $mediaType, $sha256, $path): void {
                $db->executeStatement('UPDATE files SET size = ?, media_type = ?, sha256 = ?, md5 = NULL, storage_ref = ?, updated_at = now() WHERE id = ?', [$size, $mediaType, $sha256, $ref, $id]);
                $this->events->record('files.file.updated', $id, ['id' => $id, 'path' => $path->value]);
                $this->search->updated($id, $path->value);
            });

            return ['file' => $this->found($id), 'created' => false];
        }
        $ref = $this->storage->put($path, $localFile, $mediaType, null);
        $id = Uuid::v7()->toRfc4122();
        try {
            $this->db->transactional(function (Connection $db) use ($id, $ref, $size, $mediaType, $sha256, $path): void {
                $db->executeStatement(
                    'INSERT INTO files (id, path, folder, size, media_type, sha256, storage_ref, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, now(), now())',
                    [$id, $path->value, $path->folder(), $size, $mediaType, $sha256, $ref],
                );
                $this->events->record('files.file.created', $id, ['id' => $id, 'path' => $path->value]);
                $this->search->updated($id, $path->value);
            });
        } catch (\Throwable $e) {
            $this->storage->delete($ref);
            throw $e;
        }

        return ['file' => $this->found($id), 'created' => true];
    }

    /** Soft delete: restorable for 30 days, then purged. */
    public function deleteByPath(Caller $caller, Path $path): void
    {
        $this->mayWrite($caller, $path);
        $file = $this->records->findByPath($path) ?? throw FilesError::notFound(sprintf('File "%s"', $path->value));
        $this->softDelete($file);
    }

    /** @return array<string, mixed> the deleted file */
    public function deleteById(Caller $caller, string $id): array
    {
        $file = $this->records->findById($id);
        if ($file === null || $file['deletedAt'] !== null) {
            throw FilesError::notFound('File');
        }
        $this->mayWrite($caller, Path::parseFile((string) $file['path']) ?? throw FilesError::invalidPath((string) $file['path']));
        $this->softDelete($file);

        return $this->found($id);
    }

    /** @return array<string, mixed> the restored file */
    public function restore(Caller $caller, string $id): array
    {
        $file = $this->records->findById($id);
        if ($file === null || $file['deletedAt'] === null) {
            throw FilesError::notFound('Deleted file');
        }
        if ($file['restorable'] !== true) {
            throw FilesError::leftStorage((string) $file['path']);
        }
        $path = Path::parseFile((string) $file['path']) ?? throw FilesError::invalidPath((string) $file['path']);
        $this->mayWrite($caller, $path);
        if ($this->records->findByPath($path) !== null) {
            throw FilesError::conflict(sprintf('Another file is at "%s" now.', $path->value));
        }
        $this->storage->untrash((string) $file['storageRef'], $path);
        $this->db->transactional(function (Connection $db) use ($id, $path): void {
            $db->executeStatement('UPDATE files SET deleted_at = NULL, updated_at = now() WHERE id = ?', [$id]);
            $this->events->record('files.file.restored', $id, ['id' => $id, 'path' => $path->value]);
            $this->search->updated($id, $path->value);
        });

        return $this->found($id);
    }

    /**
     * Moves a file (it keeps its id). With `$overwrite`, a file at the target is soft-deleted
     * first (restorable, as any deleted file); without it, an existing target is a conflict.
     *
     * @return array<string, mixed> the moved file
     */
    public function move(Caller $caller, Path $from, Path $to, bool $overwrite = false): array
    {
        $this->mayWrite($caller, $from);
        $this->mayWrite($caller, $to);
        $file = $this->records->findByPath($from) ?? throw FilesError::notFound(sprintf('File "%s"', $from->value));
        if ($from->value === $to->value) {
            return $file;
        }
        $this->makeRoom($to, $overwrite);
        $id = (string) $file['id'];
        $ref = $this->storage->move((string) $file['storageRef'], $to);
        $this->db->transactional(function (Connection $db) use ($id, $ref, $from, $to): void {
            $db->executeStatement('UPDATE files SET path = ?, folder = ?, storage_ref = ?, updated_at = now() WHERE id = ?', [$to->value, $to->folder(), $ref, $id]);
            $this->events->record('files.file.moved', $id, ['id' => $id, 'path' => $to->value, 'from' => $from->value]);
            $this->search->updated($id, $to->value);
        });

        return $this->found($id);
    }

    /**
     * Moves a file by id to a path (GraphQL's moveFile). `$overwrite` as for move.
     *
     * @return array<string, mixed> the moved file
     */
    public function moveById(Caller $caller, string $id, string $to, bool $overwrite): array
    {
        $file = $this->records->findById($id);
        if ($file === null || $file['deletedAt'] !== null) {
            throw FilesError::notFound('File');
        }
        $from = Path::parseFile((string) $file['path']) ?? throw FilesError::invalidPath((string) $file['path']);

        return $this->move($caller, $from, Path::parseFile($to) ?? throw FilesError::invalidPath($to), $overwrite);
    }

    /**
     * Copies a file (the copy gets a new id). `$overwrite` as for move.
     *
     * @return array<string, mixed> the copy
     */
    public function copy(Caller $caller, Path $from, Path $to, bool $overwrite = false): array
    {
        $this->mayRead($caller, $from);
        $this->mayWrite($caller, $to);
        $file = $this->records->findByPath($from) ?? throw FilesError::notFound(sprintf('File "%s"', $from->value));
        if ($from->value === $to->value) {
            return $file;
        }
        $this->makeRoom($to, $overwrite);
        $ref = $this->storage->copy((string) $file['storageRef'], $to);
        $id = Uuid::v7()->toRfc4122();
        try {
            $this->db->transactional(function (Connection $db) use ($id, $ref, $file, $to): void {
                $db->executeStatement(
                    "INSERT INTO files (id, path, folder, size, media_type, sha256, md5, storage_ref, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, now(), now())",
                    [$id, $to->value, $to->folder(), $file['size'], $file['mediaType'], $file['sha256'], $file['md5'], $ref],
                );
                $this->events->record('files.file.created', $id, ['id' => $id, 'path' => $to->value]);
                $this->search->updated($id, $to->value);
            });
        } catch (\Throwable $e) {
            $this->storage->delete($ref);
            throw $e;
        }

        return $this->found($id);
    }

    /** @return bool whether it was created (false: it existed) */
    public function createDirectory(Caller $caller, Path $path): bool
    {
        $this->mayWrite($caller, $path);
        if ($this->records->findByPath($path) !== null) {
            throw FilesError::conflict(sprintf('"%s" is a file.', $path->value));
        }
        if ($this->records->directoryExists($path)) {
            return false;
        }
        $this->checkAncestors($path);
        // In Drive too, so an empty directory is a folder there (and the scan keeps it).
        $this->storage->makeDirectory($path);
        foreach ([...$path->ancestors(), $path] as $directory) {
            $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$directory->value]);
        }

        return true;
    }

    /**
     * Soft-deletes every file in the directory and forgets the directory and those below it.
     * The storage's folder (Drive) goes to the trash first: when it holds files the owner added
     * by hand, Drive refuses, and nothing is deleted.
     */
    public function deleteDirectory(Caller $caller, Path $path): void
    {
        $this->mayWrite($caller, $path);
        if (!$this->records->directoryExists($path)) {
            throw FilesError::notFound(sprintf('Directory "%s"', $path->value));
        }
        try {
            $this->storage->trashDirectory($path);
        } catch (FolderHasForeignFiles $e) {
            throw FilesError::folderHasForeignFiles($e->getMessage());
        }
        $rows = $this->db->fetchAllAssociative('SELECT * FROM files WHERE deleted_at IS NULL AND starts_with(path, ?)', [$path->value . '/']);
        foreach ($rows as $row) {
            $this->softDelete(FileRecords::file($row));
        }
        $this->db->executeStatement('DELETE FROM directories WHERE path = ? OR starts_with(path, ?)', [$path->value, $path->value . '/']);
    }

    /**
     * Owner only: the scan, now (the worker runs it every hour too).
     *
     * @return array{added: list<array<string, mixed>>, moved: int, removed: int, restored: int, skipped: int}
     */
    public function scanDrive(Caller $caller, ?Path $directory = null): array
    {
        if (!$caller->isOwner()) {
            throw FilesError::forbidden('*');
        }

        return $directory === null ? $this->scan() : $this->scanDirectory($directory);
    }

    /**
     * Brings in what the owner put into one directory of the hub's folder by hand, and what is below it, in seconds
     * (the whole scan reads every folder). Only what is there counts: a file that is missing may have been moved
     * to a folder this does not read, so that is left to the whole scan.
     *
     * @return array{added: list<array<string, mixed>>, moved: int, removed: int, restored: int, skipped: int}
     */
    private function scanDirectory(Path $directory): array
    {
        $result = ['added' => [], 'moved' => 0, 'removed' => 0, 'restored' => 0, 'skipped' => 0];
        $folder = $this->tree->root();
        if ($folder === null) {
            return $result;
        }
        $known = $this->knownPaths();
        foreach ([...$directory->ancestors(), $directory] as $path) {
            $folder = $this->folderNamed($folder, $path->name()) ?? throw FilesError::notFound(sprintf('The folder "%s" in Drive', $path->value));
            $this->tree->rememberFolder($path, $folder);
            $this->rememberDirectory($path);
        }
        /** @var array<string, array{Path, StoredObject}> $seen */
        $seen = [];
        $paths = [];
        $folders = [];
        $directories = [];
        $this->walk($folder, $directory, $seen, $paths, $folders, $directories, $result['skipped']);
        foreach (array_intersect_key($seen, $known) as $ref => [$path]) {
            $row = $this->db->fetchAssociative('SELECT * FROM files WHERE deleted_at IS NULL AND storage_ref = ?', [$ref]);
            // stored, moved or deleted by the hub since the look started: left as it is
            if ($row !== false && $row['path'] === $known[$ref]) {
                $this->bringTo(FileRecords::file($row), $path, $result);
            }
        }
        $this->takeIn(array_diff_key($seen, $known), $result);

        return $result;
    }

    private function folderNamed(string $parent, string $name): ?string
    {
        foreach ($this->tree->children($parent) as $child) {
            if ($child->isFolder() && self::nameOf($child) === $name) {
                return $child->ref;
            }
        }

        return null;
    }

    private static function nameOf(StoredObject $object): string
    {
        return trim(str_replace(['/', '\\'], '-', $object->name));
    }

    /** @return array<string, string> the paths of the files, by their object in the storage */
    private function knownPaths(): array
    {
        /** @var array<string, string> */
        return $this->db->fetchAllKeyValue('SELECT storage_ref, path FROM files WHERE deleted_at IS NULL');
    }

    private function rememberDirectory(Path $path): void
    {
        $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$path->value]);
    }

    /**
     * A file the hub knows, at the path it was found at.
     *
     * @param array<string, mixed> $file
     * @param array{added: list<array<string, mixed>>, moved: int, removed: int, restored: int, skipped: int} $result
     */
    private function bringTo(array $file, Path $path, array &$result): void
    {
        if ($path->value === $file['path']) {
            return;
        }
        if ($this->records->findByPath($path) !== null) {
            $result['skipped']++;
            return;
        }
        $this->moveRecord((string) $file['id'], (string) $file['path'], $path);
        $result['moved']++;
    }

    /**
     * Files the hub does not know: new ones, and deleted ones that are back.
     *
     * @param array<string, array{Path, StoredObject}> $seen
     * @param array{added: list<array<string, mixed>>, moved: int, removed: int, restored: int, skipped: int} $result
     */
    private function takeIn(array $seen, array &$result): void
    {
        foreach ($seen as $ref => [$path, $object]) {
            if ($this->records->findByPath($path) !== null || $this->records->directoryExists($path)) {
                $result['skipped']++;
                continue;
            }
            $deleted = $this->db->fetchOne('SELECT id FROM files WHERE storage_ref = ? AND deleted_at IS NOT NULL AND left_storage_at IS NULL ORDER BY deleted_at DESC LIMIT 1', [$ref]);
            if (is_string($deleted)) {
                $this->restoreRecord($deleted, $path);
                $result['restored']++;
                continue;
            }
            $result['added'][] = $this->register($path, $object, $ref);
        }
    }

    /**
     * Brings the hub's records in line with what the owner changed by hand in the hub's folder
     * in the storage (Google Drive; nothing for the local disk):
     * - a file the hub does not know: registered at the path its folders give it (created);
     * - a known file at another path (moved or renamed in Drive): moved, unless another file
     *   holds that path (skipped);
     * - a known file not found any more: deleted. Restorable when it is in Drive's trash inside
     *   the hub's folder; when it was moved out of the folder or deleted for good, the record
     *   says so (`left_storage_at`) and it cannot be restored through the hub;
     * - a file deleted in the hub that is back in the folder (taken out of Drive's trash by
     *   hand): restored, when its path is free;
     * - Drive folders the hub does not know: its directories; folders gone: forgotten.
     * What the hub itself stores, moves or deletes while the scan reads the folders is left as it
     * is: what the scan saw of it may be from before or after.
     * Skipped: Google Docs files (no bytes), files directly in the root folder (no folder), names
     * that are not valid paths, a path another file holds.
     *
     * @return array{added: list<array<string, mixed>>, moved: int, removed: int, restored: int, skipped: int}
     */
    public function scan(): array
    {
        $result = ['added' => [], 'moved' => 0, 'removed' => 0, 'restored' => 0, 'skipped' => 0];
        $root = $this->tree->root();
        if ($root === null) {
            return $result;
        }
        // as it is before the folders are read, which takes a while
        $known = $this->knownPaths();
        $knownFolders = $this->tree->folders();
        $knownDirectories = array_filter($this->db->fetchFirstColumn('SELECT path FROM directories'), 'is_string');
        /** @var array<string, array{Path, StoredObject}> $seen */
        $seen = [];
        $folders = [$root];
        $directories = [];
        $paths = [];
        $this->walk($root, null, $seen, $paths, $folders, $directories, $result['skipped']);
        unset($paths);
        $this->tree->forgetFolders(array_values(array_diff($knownFolders, $folders)));
        // Folders deleted (or moved out) in Drive by hand: their directories go too, unless a
        // file is still recorded below them (the files are handled next, one by one).
        $this->db->executeStatement(
            <<<'SQL'
                DELETE FROM directories d
                WHERE d.path = ANY(?::text[])
                  AND NOT EXISTS (SELECT 1 FROM files f WHERE f.deleted_at IS NULL AND starts_with(f.path, d.path || '/'))
                SQL,
            ['{' . implode(',', array_map(static fn (string $p): string => '"' . addcslashes($p, '"\\') . '"', array_diff($knownDirectories, $directories))) . '}'],
        );

        foreach ($this->db->iterateAssociative('SELECT * FROM files WHERE deleted_at IS NULL') as $row) {
            $file = FileRecords::file($row);
            $ref = (string) $file['storageRef'];
            $before = $known[$ref] ?? null;
            unset($known[$ref]);
            if ($before !== $file['path']) {
                unset($seen[$ref]); // stored or moved by the hub since the scan started
                continue;
            }
            if (isset($seen[$ref])) {
                $path = $seen[$ref][0];
                unset($seen[$ref]);
                $this->bringTo($file, $path, $result);
                continue;
            }
            $this->markGone($file, $this->tree->whereIs($ref));
            $result['removed']++;
        }

        // What is left of the known files was deleted by the hub since the scan started.
        $this->takeIn(array_diff_key($seen, $known), $result);
        $this->drive->recordScan([
            'added' => count($result['added']), 'moved' => $result['moved'], 'removed' => $result['removed'],
            'restored' => $result['restored'], 'skipped' => $result['skipped'],
        ]);

        return $result;
    }

    /**
     * @param array<string, array{Path, StoredObject}> $seen
     * @param array<string, true> $paths the paths of what was seen: Drive allows a name twice in a folder
     * @param list<string> $folders
     * @param list<string> $directories the paths of the folders found
     */
    private function walk(string $folderRef, ?Path $directory, array &$seen, array &$paths, array &$folders, array &$directories, int &$skipped): void
    {
        foreach ($this->tree->children($folderRef) as $child) {
            $name = self::nameOf($child);
            if ($child->isFolder()) {
                $path = Path::parse($directory === null ? $name : $directory->value . '/' . $name);
                if ($path === null) {
                    $skipped++;
                    continue;
                }
                $this->tree->rememberFolder($path, $child->ref);
                $folders[] = $child->ref;
                $directories[] = $path->value;
                foreach ([...$path->ancestors(), $path] as $known) {
                    $this->rememberDirectory($known);
                }
                $this->walk($child->ref, $path, $seen, $paths, $folders, $directories, $skipped);
                continue;
            }
            $path = $directory === null ? null : Path::parseFile($directory->value . '/' . $name);
            if ($path === null || !$child->isKeepable() || isset($paths[$path->value])) {
                $skipped++;
                continue;
            }
            $seen[$child->ref] = [$path, $child];
            $paths[$path->value] = true;
        }
    }

    private function moveRecord(string $id, string $from, Path $to): void
    {
        foreach ($to->ancestors() as $ancestor) {
            $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$ancestor->value]);
        }
        $this->db->transactional(function (Connection $db) use ($id, $from, $to): void {
            $db->executeStatement('UPDATE files SET path = ?, folder = ?, updated_at = now() WHERE id = ?', [$to->value, $to->folder(), $id]);
            $this->events->record('files.file.moved', $id, ['id' => $id, 'path' => $to->value, 'from' => $from]);
            $this->search->updated($id, $to->value);
        });
    }

    /** @param array<string, mixed> $file */
    private function markGone(array $file, ObjectWhereabouts $where): void
    {
        $id = (string) $file['id'];
        $this->db->transactional(function (Connection $db) use ($id, $file, $where): void {
            $db->executeStatement(
                'UPDATE files SET deleted_at = now(), left_storage_at = CASE WHEN ? THEN now() END WHERE id = ?',
                [$where === ObjectWhereabouts::LeftTheHub, $id],
                [\Doctrine\DBAL\ParameterType::BOOLEAN],
            );
            $this->events->record('files.file.deleted', $id, ['id' => $id, 'path' => $file['path']]);
            $this->search->deleted($id);
        });
    }

    private function restoreRecord(string $id, Path $path): void
    {
        foreach ($path->ancestors() as $ancestor) {
            $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$ancestor->value]);
        }
        $this->db->transactional(function (Connection $db) use ($id, $path): void {
            $db->executeStatement('UPDATE files SET deleted_at = NULL, path = ?, folder = ?, updated_at = now() WHERE id = ?', [$path->value, $path->folder(), $id]);
            $this->events->record('files.file.restored', $id, ['id' => $id, 'path' => $path->value]);
            $this->search->updated($id, $path->value);
        });
    }

    /** @return array<string, mixed> */
    private function register(Path $path, StoredObject $object, string $ref): array
    {
        foreach ($path->ancestors() as $ancestor) {
            $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$ancestor->value]);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->db->transactional(function (Connection $db) use ($id, $ref, $object, $path): void {
            $db->executeStatement(
                "INSERT INTO files (id, path, folder, size, media_type, sha256, md5, storage_ref, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, now(), now())",
                [$id, $path->value, $path->folder(), $object->size, $object->mediaType, $object->sha256, $object->md5, $ref],
            );
            $this->events->record('files.file.created', $id, ['id' => $id, 'path' => $path->value]);
            $this->search->updated($id, $path->value);
        });

        return $this->found($id);
    }

    public function mayRead(Caller $caller, Path $path): void
    {
        if (!$this->access->mayRead($caller, $path->folder())) {
            throw FilesError::forbidden($path->folder());
        }
    }

    public function mayWrite(Caller $caller, Path $path): void
    {
        if (!$this->access->mayWrite($caller, $path->folder())) {
            throw FilesError::forbidden($path->folder());
        }
    }

    /** @param array<string, mixed> $file */
    private function softDelete(array $file): void
    {
        $id = (string) $file['id'];
        $this->storage->trash((string) $file['storageRef']);
        $this->db->transactional(function (Connection $db) use ($id, $file): void {
            $db->executeStatement('UPDATE files SET deleted_at = now() WHERE id = ?', [$id]);
            $this->events->record('files.file.deleted', $id, ['id' => $id, 'path' => $file['path']]);
            $this->search->deleted($id);
        });
    }

    /** The target must be free; with `$overwrite` a file there is soft-deleted to make room. */
    private function makeRoom(Path $to, bool $overwrite): void
    {
        $existing = $this->records->findByPath($to);
        if ($existing !== null && !$overwrite) {
            throw FilesError::conflict(sprintf('"%s" exists.', $to->value));
        }
        if ($this->records->directoryExists($to)) {
            throw FilesError::conflict(sprintf('"%s" is a directory.', $to->value));
        }
        $this->checkAncestors($to);
        if ($existing !== null) {
            $this->softDelete($existing);
        }
    }

    /** No file may stand where a directory of the path should be. */
    private function checkAncestors(Path $path): void
    {
        foreach ($path->ancestors() as $ancestor) {
            if ($this->records->findByPath($ancestor) !== null) {
                throw FilesError::conflict(sprintf('"%s" is a file, not a directory.', $ancestor->value));
            }
        }
    }

    /** @return array<string, mixed> */
    private function found(string $id): array
    {
        return $this->records->findById($id) ?? throw new \LogicException('A file just written is missing.');
    }
}

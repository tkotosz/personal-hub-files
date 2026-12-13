<?php

declare(strict_types=1);

namespace App\Files;

use App\Access\AccessRules;
use App\Access\Caller;
use App\Storage\CannotAdopt;
use App\Storage\FolderHasForeignFiles;
use App\Storage\ForeignObject;
use App\Storage\GoogleDrive\DriveConnection;
use App\Storage\Storage;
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
                $db->executeStatement('UPDATE files SET size = ?, media_type = ?, sha256 = ?, storage_ref = ?, updated_at = now() WHERE id = ?', [$size, $mediaType, $sha256, $ref, $id]);
                $this->events->record('files.file.updated', $id, ['id' => $id, 'path' => $path->value]);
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
        $path = Path::parseFile((string) $file['path']) ?? throw FilesError::invalidPath((string) $file['path']);
        $this->mayWrite($caller, $path);
        if ($this->records->findByPath($path) !== null) {
            throw FilesError::conflict(sprintf('Another file is at "%s" now.', $path->value));
        }
        $this->storage->untrash((string) $file['storageRef'], $path);
        $this->db->transactional(function (Connection $db) use ($id, $path): void {
            $db->executeStatement('UPDATE files SET deleted_at = NULL, updated_at = now() WHERE id = ?', [$id]);
            $this->events->record('files.file.restored', $id, ['id' => $id, 'path' => $path->value]);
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
        });

        return $this->found($id);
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
                    'INSERT INTO files (id, path, folder, size, media_type, sha256, storage_ref, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, now(), now())',
                    [$id, $to->value, $to->folder(), $file['size'], $file['mediaType'], $file['sha256'], $ref],
                );
                $this->events->record('files.file.created', $id, ['id' => $id, 'path' => $to->value]);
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
     * "Add from Drive": records what the owner picked in Google's file picker (which gave the
     * service access to it) in a directory of the hub.
     * - A file: under its Drive name, moved into the hub's folder in Drive where Drive allows.
     * - A folder: everything in it the service may see, under `<directory>/<folder name>/…`,
     *   left where it is in Drive.
     * - The hub's own root folder (`personal-hub`): the owner granted all of it; it is scanned
     *   (scanDrive) and stays granted.
     * Whatever cannot be added is reported per picked item; the rest still is.
     *
     * @param list<string> $driveIds
     * @return list<array{files: list<array<string, mixed>>, driveId: string, error: ?FilesError}>
     */
    public function addFromDrive(Caller $caller, array $driveIds, Path $directory): array
    {
        if (!$caller->isOwner()) {
            throw FilesError::forbidden($directory->folder());
        }
        $this->mayWrite($caller, $directory);
        $results = [];
        foreach ($driveIds as $driveId) {
            try {
                $results[] = ['files' => $this->addOneFromDrive($directory, $driveId), 'driveId' => $driveId, 'error' => null];
            } catch (FilesError $error) {
                $results[] = ['files' => [], 'driveId' => $driveId, 'error' => $error];
            }
        }

        return $results;
    }

    /**
     * Registers every file under the hub's root folder in Drive that the service may see and does
     * not know yet (files the owner added by hand, once the root folder is granted), at the path
     * its folders give it; Drive folders the hub does not know become its directories.
     *
     * @return array{added: list<array<string, mixed>>, skipped: int}
     */
    public function scanDrive(Caller $caller): array
    {
        if (!$caller->isOwner()) {
            throw FilesError::forbidden('*');
        }
        $root = $this->storage->rootRef() ?? throw FilesError::notSupported('There is no Google Drive folder of the hub yet (nothing has been stored in Drive).');
        $added = [];
        $skipped = 0;
        try {
            $this->scanFolder($root, null, true, $added, $skipped);
        } catch (CannotAdopt $e) {
            throw FilesError::notSupported($e->getMessage());
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    /** @return list<array<string, mixed>> */
    private function addOneFromDrive(Path $directory, string $driveId): array
    {
        try {
            $foreign = $this->storage->describeForeign($driveId);
        } catch (CannotAdopt $e) {
            throw FilesError::notSupported($e->getMessage());
        }
        if ($foreign->isFolder() && $foreign->ref === $this->storage->rootRef()) {
            $this->drive->grantRoot();

            return $this->scanDrive(Caller::owner())['added'];
        }
        if ($foreign->isFolder()) {
            $target = self::childPath($directory, $foreign->name);
            $added = [];
            $skipped = 0;
            try {
                $this->scanFolder($foreign->ref, $target, false, $added, $skipped);
            } catch (CannotAdopt $e) {
                throw FilesError::notSupported($e->getMessage());
            }

            return $added;
        }
        if ($this->knownRef($driveId)) {
            throw FilesError::conflict('This Drive file is in the hub already.');
        }
        $path = self::childPath($directory, $foreign->name);
        $this->makeRoom($path, false);

        return [$this->register($path, $foreign, $this->storage->adopt($driveId, $path))];
    }

    /**
     * Walks a Drive folder: files the hub does not know are registered under `$directory` (in
     * place in Drive); subfolders follow. `$mirror`: the folder is the hub's own tree (the root
     * scan), so its folders are remembered as the hub's directories.
     *
     * @param list<array<string, mixed>> $added
     */
    private function scanFolder(string $folderRef, ?Path $directory, bool $mirror, array &$added, int &$skipped): void
    {
        foreach ($this->storage->children($folderRef) as $child) {
            $path = $directory === null ? Path::parse($this->safeName($child->name)) : self::childPathOrNull($directory, $child->name);
            if ($path === null) {
                $skipped++;
                continue;
            }
            if ($child->isFolder()) {
                if ($mirror) {
                    $this->storage->rememberFolder($path, $child->ref);
                }
                $this->scanFolder($child->ref, $path, $mirror, $added, $skipped);
                continue;
            }
            if ($directory === null || !$child->isKeepable() || $this->knownRef($child->ref)
                || $this->records->findByPath($path) !== null || $this->records->directoryExists($path)) {
                $skipped += $this->knownRef($child->ref) ? 0 : 1;
                continue;
            }
            $added[] = $this->register($path, $child, $child->ref);
        }
    }

    /** @return array<string, mixed> */
    private function register(Path $path, ForeignObject $object, string $ref): array
    {
        foreach ($path->ancestors() as $ancestor) {
            $this->db->executeStatement('INSERT INTO directories (path, created_at) VALUES (?, now()) ON CONFLICT (path) DO NOTHING', [$ancestor->value]);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->db->transactional(function (Connection $db) use ($id, $ref, $object, $path): void {
            $db->executeStatement(
                'INSERT INTO files (id, path, folder, size, media_type, sha256, storage_ref, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, now(), now())',
                [$id, $path->value, $path->folder(), $object->size, $object->mediaType, $object->sha256, $ref],
            );
            $this->events->record('files.file.created', $id, ['id' => $id, 'path' => $path->value]);
        });

        return $this->found($id);
    }

    private function knownRef(string $ref): bool
    {
        return $this->db->fetchOne('SELECT id FROM files WHERE storage_ref = ? AND deleted_at IS NULL', [$ref]) !== false;
    }

    private function safeName(string $name): string
    {
        return trim(str_replace(['/', '\\'], '-', $name));
    }

    private static function childPathOrNull(Path $directory, string $name): ?Path
    {
        return Path::parseFile($directory->value . '/' . trim(str_replace(['/', '\\'], '-', $name)));
    }

    private static function childPath(Path $directory, string $name): Path
    {
        return self::childPathOrNull($directory, $name) ?? throw FilesError::invalidPath($directory->value . '/' . $name);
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

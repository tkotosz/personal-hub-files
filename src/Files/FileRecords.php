<?php

declare(strict_types=1);

namespace App\Files;

use Doctrine\DBAL\Connection;

/** Read side: the files table as the API shows it. Access is checked by the callers of this class. */
final class FileRecords
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return ?array<string, mixed> a file that is not deleted */
    public function findByPath(Path $path): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM files WHERE path = ? AND deleted_at IS NULL', [$path->value]);

        return $row === false ? null : self::file($row);
    }

    /** @return ?array<string, mixed> a file, deleted or not */
    public function findById(string $id): ?array
    {
        if (!self::isUuid($id)) {
            return null;
        }
        $row = $this->db->fetchAssociative('SELECT * FROM files WHERE id = ?', [$id]);

        return $row === false ? null : self::file($row);
    }

    public function directoryExists(Path $path): bool
    {
        return (bool) $this->db->fetchOne(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM directories WHERE path = :path)
                OR EXISTS (SELECT 1 FROM files WHERE deleted_at IS NULL AND starts_with(path, :prefix))
            SQL, ['path' => $path->value, 'prefix' => $path->value . '/']);
    }

    /**
     * Entries of a directory, sorted by path: its files and directories, `$deep` for every level
     * below. Paged by path (the cursor is the last path, base64url).
     *
     * @return array{items: list<array<string, mixed>>, next: ?string}
     */
    public function list(Path $directory, bool $deep, ?string $after, int $limit): array
    {
        $prefix = $directory->value . '/';
        $files = $this->db->fetchAllAssociative('SELECT * FROM files WHERE deleted_at IS NULL AND starts_with(path, ?)', [$prefix]);
        $directoryPaths = $this->db->fetchFirstColumn('SELECT path FROM directories WHERE starts_with(path, ?)', [$prefix]);
        $entries = [];
        foreach ($files as $row) {
            $path = (string) $row['path'];
            $rest = substr($path, strlen($prefix));
            $parts = explode('/', $rest);
            // Every directory between the listed one and the file.
            for ($i = 1; $i < count($parts); $i++) {
                if ($deep || $i === 1) {
                    $dir = $prefix . implode('/', array_slice($parts, 0, $i));
                    $entries[$dir] = ['type' => 'directory', 'path' => $dir];
                }
            }
            if ($deep || count($parts) === 1) {
                $entries[$path] = ['type' => 'file', ...self::file($row)];
            }
        }
        foreach ($directoryPaths as $dir) {
            $dir = (string) $dir;
            $parts = explode('/', substr($dir, strlen($prefix)));
            for ($i = 1; $i <= count($parts); $i++) {
                if ($deep || $i === 1) {
                    $path = $prefix . implode('/', array_slice($parts, 0, $i));
                    $entries[$path] ??= ['type' => 'directory', 'path' => $path];
                }
            }
        }
        ksort($entries, SORT_STRING);
        $afterPath = $after === null ? null : base64_decode(strtr($after, '-_', '+/'), true);
        $items = array_values(array_filter($entries, static fn (array $entry): bool => !is_string($afterPath) || strcmp((string) $entry['path'], $afterPath) > 0));
        $page = array_slice($items, 0, $limit);
        $next = count($items) > $limit ? rtrim(strtr(base64_encode((string) $page[count($page) - 1]['path']), '+/', '-_'), '=') : null;

        return ['items' => $page, 'next' => $next];
    }

    /**
     * Files not deleted, newest first, in the folders given (`*` for every folder).
     *
     * @param list<string> $folders
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function page(array $folders, ?string $folder, ?string $prefix, ?string $afterId, int $limitPlusOne, bool $deleted): array
    {
        [$where, $params] = self::filter($folders, $folder, $prefix, $deleted);
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM files WHERE ' . $where, $params);
        if ($afterId !== null) {
            $where .= ' AND id < :after';
            $params['after'] = $afterId;
        }
        $params['limit'] = $limitPlusOne;
        $rows = $this->db->fetchAllAssociative('SELECT * FROM files WHERE ' . $where . ' ORDER BY id DESC LIMIT :limit', $params);

        return ['rows' => array_map(self::file(...), $rows), 'total' => $total];
    }

    /**
     * Folders, with files or empty (a directory without files), and how many files and how
     * large, among those given (`*` for every folder), by name.
     *
     * @param list<string> $folders
     * @return list<array{name: string, fileCount: int, size: int}>
     */
    public function folders(array $folders): array
    {
        [$where, $params] = self::filter($folders, null, null, false);
        $found = [];
        foreach ($this->db->fetchAllAssociative('SELECT folder, count(*) AS n, coalesce(sum(size), 0) AS bytes FROM files WHERE ' . $where . ' GROUP BY folder', $params) as $row) {
            $found[(string) $row['folder']] = ['name' => (string) $row['folder'], 'fileCount' => (int) $row['n'], 'size' => (int) $row['bytes']];
        }
        foreach ($this->db->fetchFirstColumn("SELECT DISTINCT split_part(path, '/', 1) FROM directories") as $folder) {
            $folder = (string) $folder;
            if (in_array('*', $folders, true) || in_array($folder, $folders, true)) {
                $found[$folder] ??= ['name' => $folder, 'fileCount' => 0, 'size' => 0];
            }
        }
        ksort($found, SORT_STRING);

        return array_values($found);
    }

    /**
     * The directories directly in a directory, empty ones too, by name.
     *
     * @return list<array{path: string, name: string, folder: string}>
     */
    public function subdirectories(Path $directory): array
    {
        $entries = $this->list($directory, false, null, PHP_INT_MAX)['items'];

        return array_values(array_map(
            static fn (array $entry): array => self::directory((string) $entry['path']),
            array_filter($entries, static fn (array $entry): bool => $entry['type'] === 'directory'),
        ));
    }

    /**
     * The files directly in a directory (not deleted), by name, after the path given.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function filesIn(Path $directory, ?string $afterPath, int $limitPlusOne): array
    {
        $direct = "deleted_at IS NULL AND starts_with(path, :prefix) AND strpos(substr(path, length(:prefix) + 1), '/') = 0";
        $params = ['prefix' => $directory->value . '/'];
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM files WHERE ' . $direct, $params);
        $where = $direct;
        if ($afterPath !== null) {
            $where .= ' AND path COLLATE "C" > :after';
            $params['after'] = $afterPath;
        }
        $params['limit'] = $limitPlusOne;
        $rows = $this->db->fetchAllAssociative('SELECT * FROM files WHERE ' . $where . ' ORDER BY path COLLATE "C" LIMIT :limit', $params);

        return ['rows' => array_map(self::file(...), $rows), 'total' => $total];
    }

    /** @return array{path: string, name: string, folder: string} */
    public static function directory(string $path): array
    {
        $slash = strrpos($path, '/');

        return ['path' => $path, 'name' => $slash === false ? $path : substr($path, $slash + 1), 'folder' => explode('/', $path, 2)[0]];
    }

    /**
     * @param list<string> $folders
     * @return array{0: string, 1: array<string, mixed>}
     */
    private static function filter(array $folders, ?string $folder, ?string $prefix, bool $deleted): array
    {
        $where = $deleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
        $params = [];
        if (!in_array('*', $folders, true)) {
            $where .= ' AND folder = ANY(:folders)';
            $params['folders'] = '{' . implode(',', array_map(static fn (string $f): string => '"' . addcslashes($f, '"\\') . '"', $folders)) . '}';
        }
        if ($folder !== null) {
            $where .= ' AND folder = :folder';
            $params['folder'] = $folder;
        }
        if ($prefix !== null && $prefix !== '') {
            $where .= ' AND starts_with(path, :prefix)';
            $params['prefix'] = $prefix;
        }

        return [$where, $params];
    }

    public static function isUuid(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function file(array $row): array
    {
        $path = (string) $row['path'];

        return [
            'id' => (string) $row['id'],
            'path' => $path,
            'folder' => (string) $row['folder'],
            'name' => substr($path, (int) strrpos($path, '/') + 1),
            'size' => (int) $row['size'],
            'mediaType' => (string) $row['media_type'],
            // Empty when Drive knows only an MD5 of the file (md5).
            'sha256' => (string) $row['sha256'],
            'md5' => (string) $row['md5'],
            'storageRef' => (string) $row['storage_ref'],
            'createdAt' => self::time($row['created_at']),
            'updatedAt' => self::time($row['updated_at']),
            'deletedAt' => self::time($row['deleted_at']),
            // Moved out of the hub's Drive folder or deleted for good in Drive by hand: gone.
            'restorable' => ($row['left_storage_at'] ?? null) === null,
        ];
    }

    /**
     * The file as the HTTP API answers it (contract/files.md).
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public static function json(array $file): array
    {
        return [
            'id' => $file['id'], 'path' => $file['path'], 'size' => $file['size'], 'mediaType' => $file['mediaType'],
            'sha256' => $file['sha256'], 'createdAt' => $file['createdAt'], 'updatedAt' => $file['updatedAt'],
        ];
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : (new \DateTimeImmutable((string) $value))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }
}

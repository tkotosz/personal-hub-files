<?php

declare(strict_types=1);

namespace App\Uploads;

use App\Files\FileRecords;
use App\Files\FilesError;
use App\Files\Path;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * One-use upload URLs into the owner's `inbox/` folder (contract/files.md in personal-hub,
 * "Uploads"). A grant fixes the file's path when it is made; its token is random and only its
 * sha256 is kept, so the table cannot give a token away. A grant is used up when an upload starts.
 */
final class UploadGrants
{
    public const FOLDER = 'inbox';
    public const LIFETIME = 'PT15M';
    private const MAX_SUFFIX = 999;

    public function __construct(
        private readonly Connection $db,
        private readonly FileRecords $records,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Makes a grant for `inbox/<name>`, or `inbox/<stem> (2).<ext>` and so on when that path is
     * taken by a file, a directory or another open grant.
     *
     * @return array{token: string, path: string, expiresAt: \DateTimeImmutable}
     */
    public function create(string $name, ?string $mediaType): array
    {
        $path = $this->freePath(self::nameOrFail($name));
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $expiresAt = $now->add(new \DateInterval(self::LIFETIME));
        $this->db->insert('upload_grants', [
            'id' => Uuid::v7()->toRfc4122(),
            'token_hash' => hash('sha256', $token),
            'path' => $path->value,
            'media_type' => $mediaType === null || trim($mediaType) === '' ? null : trim($mediaType),
            'created_at' => $now->format('c'),
            'expires_at' => $expiresAt->format('c'),
        ]);

        return ['token' => $token, 'path' => $path->value, 'expiresAt' => $expiresAt];
    }

    /**
     * Uses up the grant of a token, if it is open (not used, not expired). One statement, so two
     * uploads with the same token cannot both get it.
     *
     * @return ?array{id: string, path: Path, mediaType: ?string}
     */
    public function claim(string $token): ?array
    {
        if ($token === '' || strlen($token) > 100) {
            return null;
        }
        $now = $this->clock->now()->format('c');
        $row = $this->db->fetchAssociative(
            'UPDATE upload_grants SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ? RETURNING id, path, media_type',
            [$now, hash('sha256', $token), $now],
        );
        if ($row === false) {
            return null;
        }
        $path = Path::parseFile((string) $row['path']) ?? throw new \LogicException('A grant with an invalid path.');

        return ['id' => (string) $row['id'], 'path' => $path, 'mediaType' => $row['media_type'] === null ? null : (string) $row['media_type']];
    }

    /** Records which file a grant's upload made. */
    public function fulfilled(string $grantId, string $fileId): void
    {
        $this->db->executeStatement('UPDATE upload_grants SET file_id = ? WHERE id = ?', [$fileId, $grantId]);
    }

    /** Removes grants that expired before the cutoff, used or not. @return int how many */
    public function forgetExpiredBefore(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->db->executeStatement('DELETE FROM upload_grants WHERE expires_at < ?', [$cutoff->format('c')]);
    }

    /** A file name: one path segment, as the path rules allow. */
    private static function nameOrFail(string $name): string
    {
        $name = trim($name);
        if (str_contains($name, '/') || Path::parseFile(self::FOLDER . '/' . $name) === null) {
            throw FilesError::invalidPath($name);
        }

        return $name;
    }

    private function freePath(string $name): Path
    {
        $dot = strrpos($name, '.');
        [$stem, $extension] = $dot === false || $dot === 0 ? [$name, ''] : [substr($name, 0, $dot), substr($name, $dot)];
        for ($n = 1; $n <= self::MAX_SUFFIX; $n++) {
            $candidate = self::FOLDER . '/' . ($n === 1 ? $name : sprintf('%s (%d)%s', $stem, $n, $extension));
            $path = Path::parseFile($candidate) ?? throw FilesError::invalidPath($name);
            if (!$this->taken($path)) {
                return $path;
            }
        }
        throw FilesError::conflict(sprintf('Too many files named "%s" in %s/.', $name, self::FOLDER));
    }

    private function taken(Path $path): bool
    {
        if ($this->records->findByPath($path) !== null || $this->records->directoryExists($path)) {
            return true;
        }

        return (bool) $this->db->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM upload_grants WHERE path = ? AND used_at IS NULL AND expires_at > ?)',
            [$path->value, $this->clock->now()->format('c')],
        );
    }
}

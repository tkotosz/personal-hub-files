<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use Doctrine\DBAL\Connection;

/**
 * The owner's Google Drive connection: the refresh token (encrypted with FILES_ENCRYPTION_KEY),
 * the account, the last error. One row; connected from the admin app (connectGoogleDrive).
 */
final class DriveConnection
{
    private readonly string $key;

    public function __construct(private readonly Connection $db, string $encryptionKey)
    {
        $key = base64_decode($encryptionKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('FILES_ENCRYPTION_KEY must be 32 bytes, base64 encoded.');
        }
        $this->key = $key;
    }

    public function save(string $refreshToken, ?string $account): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = base64_encode($nonce . sodium_crypto_secretbox($refreshToken, $nonce, $this->key));
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO drive_connection (id, refresh_token, account, connected_at, last_error)
            VALUES (1, ?, ?, now(), NULL)
            ON CONFLICT (id) DO UPDATE SET refresh_token = excluded.refresh_token, account = excluded.account,
                connected_at = excluded.connected_at, last_error = NULL
            SQL, [$sealed, $account]);
    }

    public function refreshToken(): ?string
    {
        $sealed = $this->db->fetchOne('SELECT refresh_token FROM drive_connection WHERE id = 1');
        if (!is_string($sealed)) {
            return null;
        }
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $token = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);

        return $token === false ? null : $token;
    }

    public function recordError(?string $error): void
    {
        $this->db->executeStatement('UPDATE drive_connection SET last_error = ? WHERE id = 1', [$error === null ? null : mb_substr($error, 0, 500)]);
    }

    /**
     * The last scan of the hub's Drive folder: when, and what it changed.
     *
     * @param array{added: int, moved: int, removed: int, restored: int, skipped: int} $counts
     */
    public function recordScan(array $counts): void
    {
        $this->db->executeStatement('UPDATE drive_connection SET last_scan_at = now(), last_scan = ? WHERE id = 1', [json_encode($counts, JSON_THROW_ON_ERROR)]);
    }

    /** @return array{connected: bool, account: ?string, connectedAt: ?string, lastError: ?string, lastScanAt: ?string, lastScan: ?array<string, int>} */
    public function status(): array
    {
        $row = $this->db->fetchAssociative('SELECT account, connected_at, last_error, last_scan_at, last_scan FROM drive_connection WHERE id = 1');
        if ($row === false) {
            return ['connected' => false, 'account' => null, 'connectedAt' => null, 'lastError' => null, 'lastScanAt' => null, 'lastScan' => null];
        }
        $scan = is_string($row['last_scan']) ? json_decode($row['last_scan'], true) : null;

        return [
            'connected' => true,
            'account' => is_string($row['account']) ? $row['account'] : null,
            'connectedAt' => self::time($row['connected_at']),
            'lastError' => is_string($row['last_error']) ? $row['last_error'] : null,
            'lastScanAt' => self::time($row['last_scan_at']),
            'lastScan' => is_array($scan) ? array_map('intval', $scan) : null,
        ];
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : (new \DateTimeImmutable((string) $value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    public function forget(): void
    {
        $this->db->executeStatement('DELETE FROM drive_connection');
        // A later connection (maybe another account) finds its root folder again by name.
        $this->db->executeStatement('DELETE FROM drive_folders');
    }
}

<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use Doctrine\DBAL\Connection;

/**
 * Where the owner's Google Drive connection stands, as files sees it: the account, the last error,
 * the last scan. One row. The token itself is never here: personal-hub's connections service keeps
 * it (the owner connects Drive on the Connections screen).
 */
final class DriveConnection
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * The Google account the Drive token belongs to (Drive's about), kept with the status. Another
     * account than before: the ids of the hub's Drive folders found so far belong to the old one,
     * so they are forgotten (each is found again by name). The first account is just kept.
     */
    public function useAccount(?string $account): void
    {
        $before = $this->db->fetchAssociative('SELECT account FROM drive_connection WHERE id = 1');
        if ($before !== false && $before['account'] === $account) {
            return;
        }
        if ($before !== false && $before['account'] !== null) {
            $this->db->executeStatement('DELETE FROM drive_folders');
        }
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO drive_connection (id, account, connected_at, last_error) VALUES (1, ?, now(), NULL)
            ON CONFLICT (id) DO UPDATE SET account = excluded.account, connected_at = excluded.connected_at
            SQL, [$account]);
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

    /** @return array{account: ?string, connectedAt: ?string, lastError: ?string, lastScanAt: ?string, lastScan: ?array<string, int>} */
    public function status(): array
    {
        $row = $this->db->fetchAssociative('SELECT account, connected_at, last_error, last_scan_at, last_scan FROM drive_connection WHERE id = 1');
        if ($row === false) {
            return ['account' => null, 'connectedAt' => null, 'lastError' => null, 'lastScanAt' => null, 'lastScan' => null];
        }
        $scan = is_string($row['last_scan']) ? json_decode($row['last_scan'], true) : null;

        return [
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
}

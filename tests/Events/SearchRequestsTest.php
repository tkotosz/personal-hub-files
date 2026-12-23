<?php

declare(strict_types=1);

namespace App\Tests\Events;

use App\Events\SearchRequests;
use CloudEvents\V1\CloudEvent;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;

/**
 * The search service's reindex request with the real database (in a transaction rolled back):
 * every file not deleted sends its search document again, then the answer with how many; a
 * request for other services is not ours. A file left out of search is neither sent nor counted.
 */
final class SearchRequestsTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM files');
        $this->db->executeStatement("DELETE FROM messenger_messages WHERE queue_name = 'outbox'");
        foreach ([
            ['01a27107-0000-7000-8000-000000000001', 'owner-notes/a.txt', null],
            ['01a27107-0000-7000-8000-000000000002', 'owner-notes/2026/b.txt', null],
            ['01a27107-0000-7000-8000-000000000004', 'owner-notes/2026/Ride.GPX', null],
            ['01a27107-0000-7000-8000-000000000003', 'owner-notes/gone.txt', '2026-12-13 10:00:00+00'],
        ] as [$id, $path, $deleted]) {
            $this->db->executeStatement(
                "INSERT INTO files (id, path, folder, size, media_type, sha256, storage_ref, created_at, updated_at, deleted_at) "
                . "VALUES (?, ?, 'owner-notes', 1, 'text/plain', ?, ?, now(), '2026-12-13 09:00:00+00', ?)",
                [$id, $path, str_repeat('0', 64), $id, $deleted],
            );
        }
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    public function testEveryFileNotDeletedIsSentAgainThenTheAnswer(): void
    {
        $this->handle(['reindexId' => 'r1', 'services' => null]);

        $events = $this->outbox();
        self::assertSame(
            ['files.searchDocument.updated', 'files.searchDocument.updated', 'files.searchReindex.completed'],
            array_column($events, 'type'),
        );
        self::assertSame('b.txt', $events[1]['data']['title']);
        self::assertSame('2026-12-13T09:00:00.000Z', $events[1]['data']['date']);
        self::assertSame(['reindexId' => 'r1', 'count' => 2], $events[2]['data']);
    }

    public function testARequestForOtherServicesIsNotOurs(): void
    {
        $this->handle(['reindexId' => 'r1', 'services' => ['activities']]);

        self::assertSame([], $this->outbox());
    }

    /** @param array<string, mixed> $data */
    private function handle(array $data): void
    {
        $handler = self::getContainer()->get(SearchRequests::class);
        $handler(new CloudEventMessage(new CloudEvent('e1', 'search', 'search.reindex.requested', $data)));
    }

    /** @return list<array{type: string, data: array<string, mixed>}> */
    private function outbox(): array
    {
        $events = [];
        foreach ($this->db->fetchFirstColumn("SELECT body FROM messenger_messages WHERE queue_name = 'outbox' ORDER BY id") as $body) {
            $event = json_decode((string) $body, true);
            self::assertIsArray($event);
            $events[] = ['type' => (string) $event['type'], 'data' => (array) $event['data']];
        }

        return $events;
    }
}

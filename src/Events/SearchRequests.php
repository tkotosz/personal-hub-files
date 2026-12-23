<?php

declare(strict_types=1);

namespace App\Events;

use App\Files\SearchDocuments;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Tkotosz\CloudEventsOutbox\EventRecorder;
use Tkotosz\CloudEventsOutbox\Messenger\CloudEventMessage;

/**
 * The search service's `search.reindex.requested` (personal-hub `contract/search.md`,
 * "Reindexing"), taken from the `search` transport (the `files` queue, bound to that type only):
 * when files is asked (or every service is), every file not deleted sends its search document
 * again, a page of 100 at a time and no faster than 200 a second, then
 * `files.searchReindex.completed` with how many. A request not naming files is not ours.
 */
final readonly class SearchRequests
{
    public const int PAGE = 100;
    public const int PER_SECOND = 200;

    public function __construct(
        private Connection $db,
        private SearchDocuments $search,
        private EventRecorder $events,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'search')]
    public function __invoke(CloudEventMessage $message): void
    {
        $event = $message->event;
        $data = $event->getData();
        if ($event->getType() !== 'search.reindex.requested' || !is_array($data)) {
            return;
        }
        $services = $data['services'] ?? null;
        if (is_array($services) && !in_array('files', $services, true)) {
            return;
        }
        $reindexId = is_string($data['reindexId'] ?? null) ? $data['reindexId'] : $event->getId();
        $count = $this->sendAll();
        $this->db->transactional(function () use ($reindexId, $count): void {
            $this->events->record(
                'files.searchReindex.completed',
                $reindexId,
                ['reindexId' => $reindexId, 'count' => $count],
            );
        });
        $this->logger->info('Search documents sent again for a reindex.', ['reindexId' => $reindexId, 'count' => $count]);
    }

    private function sendAll(): int
    {
        $count = 0;
        $after = '00000000-0000-0000-0000-000000000000';
        do {
            $started = microtime(true);
            $rows = $this->db->fetchAllAssociative(
                "SELECT id::text AS id, path, to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') AS at "
                . 'FROM files WHERE deleted_at IS NULL AND id > CAST(? AS uuid) ORDER BY id LIMIT ' . self::PAGE,
                [$after],
            );
            $found = array_filter($rows, fn (array $row): bool => $this->search->has((string) $row['path']));
            $this->db->transactional(function () use ($found): void {
                foreach ($found as $row) {
                    $this->search->updated((string) $row['id'], (string) $row['path'], new DateTimeImmutable((string) $row['at']));
                }
            });
            $count += count($found);
            $after = $rows === [] ? $after : (string) $rows[array_key_last($rows)]['id'];
            $wait = count($rows) / self::PER_SECOND - (microtime(true) - $started);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
        } while (count($rows) === self::PAGE);

        return $count;
    }
}

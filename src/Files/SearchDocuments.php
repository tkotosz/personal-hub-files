<?php

declare(strict_types=1);

namespace App\Files;

use DateTimeImmutable;
use DateTimeZone;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * The files as the platform's search service finds them (personal-hub `contract/search.md`): a
 * file created, replaced, moved or restored sends its search document
 * (`files.searchDocument.updated`: the file name as the title, its folders as the text, the time
 * of the change as the date, the admin app's files screen opening it as the link); a file deleted
 * sends `files.searchDocument.deleted`. Recorded with the change's own event, in its transaction.
 */
final readonly class SearchDocuments
{
    public const string TYPE = 'file';

    public function __construct(private EventRecorder $events)
    {
    }

    public function updated(string $id, string $path, ?DateTimeImmutable $at = null): void
    {
        $this->events->record('files.searchDocument.updated', $id, self::document($id, $path, $at ?? new DateTimeImmutable()));
    }

    public function deleted(string $id): void
    {
        $this->events->record('files.searchDocument.deleted', $id, ['type' => self::TYPE, 'id' => $id]);
    }

    /** @return array<string, string> */
    public static function document(string $id, string $path, DateTimeImmutable $at): array
    {
        $slash = strrpos($path, '/');
        $folder = $slash === false ? '' : substr($path, 0, $slash);

        return [
            'type' => self::TYPE,
            'id' => $id,
            'title' => $slash === false ? $path : substr($path, $slash + 1),
            // the folders' names as words (activities/2026 → "activities 2026")
            'text' => str_replace('/', ' ', $folder),
            'link' => '/browse?' . http_build_query(['path' => $folder, 'file' => $id], '', '&', PHP_QUERY_RFC3986),
            'date' => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}

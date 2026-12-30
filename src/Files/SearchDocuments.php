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
 * sends `files.searchDocument.deleted`. A file FILES_SEARCH_LEAVE_OUT leaves out by its name (a
 * recording the activity already stands for) or by its folder (thousands of photos) is not
 * findable: it sends `deleted` instead, as it may have been renamed or moved to that. Recorded with the change's own event, in its transaction.
 */
final readonly class SearchDocuments
{
    public const string TYPE = 'file';

    /**
     * @param string $searchLeaveOut patterns, comma separated, any case: of a file's name
     *                               (`*.gpx,export-*`), or with a slash of its whole path (`photos/originals/*`)
     */
    public function __construct(private EventRecorder $events, private string $searchLeaveOut)
    {
    }

    /** Whether search is told about a file with this path. */
    public function has(string $path): bool
    {
        $path = mb_strtolower($path);
        $name = self::name($path);
        foreach (explode(',', $this->searchLeaveOut) as $pattern) {
            $pattern = mb_strtolower(trim($pattern));
            // `*` stands for slashes too: a folder's pattern takes in every folder below it
            if (fnmatch($pattern, str_contains($pattern, '/') ? $path : $name)) {
                return false;
            }
        }

        return true;
    }

    public function updated(string $id, string $path, ?DateTimeImmutable $at = null): void
    {
        if (!$this->has($path)) {
            $this->deleted($id);

            return;
        }
        $this->events->record('files.searchDocument.updated', $id, self::document($id, $path, $at ?? new DateTimeImmutable()));
    }

    public function deleted(string $id): void
    {
        $this->events->record('files.searchDocument.deleted', $id, ['type' => self::TYPE, 'id' => $id]);
    }

    /** @return array<string, string> */
    public static function document(string $id, string $path, DateTimeImmutable $at): array
    {
        $name = self::name($path);
        $folder = $name === $path ? '' : substr($path, 0, -strlen($name) - 1);

        return [
            'type' => self::TYPE,
            'id' => $id,
            'title' => $name,
            // the folders' names as words (activities/2026 → "activities 2026")
            'text' => str_replace('/', ' ', $folder),
            'link' => '/browse?' . http_build_query(['path' => $folder, 'file' => $id], '', '&', PHP_QUERY_RFC3986),
            'date' => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /** The file's name: the path after its last folder. */
    private static function name(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }
}

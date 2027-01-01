<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\Storage;

/** A storage that writes down what is opened: `all`, or the range. */
final class CountingStorage implements Storage
{
    /** @var list<string> */
    public array $opened = [];

    /** Whether a whole file cannot be opened. */
    public bool $wholeFails = false;

    public function __construct(private readonly Storage $inner)
    {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        return $this->inner->put($path, $localFile, $mediaType, $ref);
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        $this->opened[] = $range === null ? 'all' : $range->start . '-' . $range->end;
        if ($range === null && $this->wholeFails) {
            throw new \RuntimeException('The storage did not answer.');
        }

        return $this->inner->open($ref, $sha256, $range);
    }

    public function trash(string $ref): void
    {
    }

    public function untrash(string $ref, Path $path): void
    {
    }

    public function makeDirectory(Path $directory): void
    {
    }

    public function trashDirectory(Path $directory): void
    {
    }

    public function delete(string $ref): void
    {
        $this->inner->delete($ref);
    }

    public function move(string $ref, Path $to): string
    {
        return $ref;
    }

    public function copy(string $ref, Path $to): string
    {
        return $this->inner->copy($ref, $to);
    }

    public function status(): string
    {
        return 'ok';
    }
}

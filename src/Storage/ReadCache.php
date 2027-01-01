<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * Keeps recently used content on the service's own disk (its cache volume), named by sha256, so
 * a file read twice is fetched from the storage once. What is written is kept too. Least
 * recently used content goes first when the cache is over its size. Anything in it may be
 * deleted at any time.
 *
 * A range of a file that is not here comes straight from the storage, so its reader waits for no
 * more than that. The file itself is brought here by `fetchWanted()`, after the answer was sent. A
 * read of the whole file brings it here first, and so does a range that is all of a small file. One
 * lock per sha256 keeps two from fetching the same file.
 *
 * A file without a sha256 is read straight from the storage each time: its content cannot be
 * checked, and these are the parts of a Google Takeout, up to 50 GB each, read once.
 */
final class ReadCache implements Storage
{
    /** A file larger than this part of the cache (1 GB of the usual 10) is not fetched because of a range. */
    private const int LARGE = 10;

    /**
     * A range that is all of a file up to this size is fetched once and then answered: as a range it would
     * come from the storage twice. All of a larger one (a player asks for `bytes=0-` first) is not:
     * a video would start only when all of it is here.
     */
    private const int SMALL = 16 << 20;

    /** The lock of the one fetch that may run after an answer. */
    private const string AFTER_ANSWER = 'after-answer';

    /** @var array{string, string}|null the reference and sha256 of the file a range was asked of */
    private ?array $wanted = null;

    public function __construct(
        private readonly Storage $storage,
        private readonly string $directory,
        private readonly int $maxBytes,
        /** How long a read of a whole file waits for another that is fetching it. */
        private readonly float $waitSeconds = 30.0,
    ) {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        $ref = $this->storage->put($path, $localFile, $mediaType, $ref);
        $sha256 = hash_file('sha256', $localFile);
        $lock = $sha256 === false ? null : $this->lock($sha256);
        if ($lock !== null) {
            $part = $this->part((string) $sha256);
            if (!@copy($localFile, $part) || !@rename($part, $this->file((string) $sha256))) {
                @unlink($part);
            }
            $lock->release();
            $this->prune();
        }

        return $ref;
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        if ($sha256 === '') {
            return $this->storage->open($ref, $sha256, $range);
        }
        $cached = $this->openCached($sha256, $range);
        if ($cached !== null) {
            return $cached;
        }
        $fetchedForARange = ($range->fileSize ?? 0) <= intdiv($this->maxBytes, self::LARGE);
        if ($range === null || ($fetchedForARange && $range->isWholeFile() && $range->length() <= self::SMALL)) {
            $this->fetchOrWait($ref, $sha256, $range === null ? $this->waitSeconds : 0.0);

            return $this->openCached($sha256, $range) ?? $this->storage->open($ref, $sha256, $range);
        }
        if ($fetchedForARange) {
            $this->wanted = [$ref, $sha256];
        }

        return $this->storage->open($ref, $sha256, $range);
    }

    /**
     * Fetches the file a range was last asked of, unless it is here already or another is fetching
     * it. To be called after the answer was sent: it takes as long as the file does. Only one such
     * fetch runs at a time, so they keep at most one thread of the server. Whatever is left out is
     * asked for again by the next range.
     */
    public function fetchWanted(): void
    {
        if ($this->wanted === null) {
            return;
        }
        [$ref, $sha256] = $this->wanted;
        $this->wanted = null;
        $turn = $this->lock(self::AFTER_ANSWER);
        try {
            $lock = $turn === null ? null : $this->lock($sha256);
            if ($lock !== null) {
                $this->fetch($ref, $sha256, $lock);
            }
        } finally {
            $turn?->release();
        }
    }

    public function trash(string $ref): void
    {
        $this->storage->trash($ref);
    }

    public function untrash(string $ref, Path $path): void
    {
        $this->storage->untrash($ref, $path);
    }

    public function makeDirectory(Path $directory): void
    {
        $this->storage->makeDirectory($directory);
    }

    public function trashDirectory(Path $directory): void
    {
        $this->storage->trashDirectory($directory);
    }

    public function delete(string $ref): void
    {
        $this->storage->delete($ref);
    }

    public function move(string $ref, Path $to): string
    {
        return $this->storage->move($ref, $to);
    }

    public function copy(string $ref, Path $to): string
    {
        return $this->storage->copy($ref, $to);
    }

    public function status(): string
    {
        return $this->storage->status();
    }

    /** @return resource|null null when it is not here */
    private function openCached(string $sha256, ?ByteRange $range)
    {
        $stream = $this->isHere($sha256) ? @fopen($this->file($sha256), 'r+b') : false;
        if ($stream === false) {
            return null;
        }
        // Marks it as just used: cutting it to the size it has changes only its time. touch() goes by
        // the name, and would make an empty file of it when another has just removed it.
        $stat = fstat($stream);
        if ($stat !== false) {
            ftruncate($stream, $stat['size']);
        }
        if ($range !== null) {
            fseek($stream, $range->start);
        }

        return $stream;
    }

    /** An empty file is not the content (earlier versions could leave one), unless the content is empty. */
    private function isHere(string $sha256): bool
    {
        $file = $this->file($sha256);
        clearstatcache(true, $file);

        return is_file($file) && (@filesize($file) > 0 || $sha256 === hash('sha256', ''));
    }

    /** When another fetches it for longer than the limit, it is not here afterwards. */
    private function fetchOrWait(string $ref, string $sha256, float $waitSeconds): void
    {
        $lock = $this->lock($sha256, $waitSeconds);
        if ($lock !== null) {
            $this->fetch($ref, $sha256, $lock);
        }
    }

    /** Downloads the whole object into the cache; checks its sha256 before keeping it. Gives the lock back. */
    private function fetch(string $ref, string $sha256, FileLock $lock): void
    {
        $file = $this->file($sha256);
        $part = $this->part($sha256);
        $source = $target = false;
        try {
            // Another may have brought it here while the lock was waited for.
            if ($this->isHere($sha256)) {
                return;
            }
            $target = @fopen($part, 'wb');
            if ($target === false) {
                return;
            }
            $source = $this->storage->open($ref, $sha256, null);
            if (self::copyAll($source, $target) === $sha256) {
                @rename($part, $file);
            }
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($target)) {
                fclose($target);
                @unlink($part);
            }
            $lock->release();
        }
        $this->prune();
    }

    /**
     * @param resource $source
     * @param resource $target
     * @return string|null the sha256 of what was written; null when it could not be written (a full disk)
     */
    private static function copyAll($source, $target): ?string
    {
        $hash = hash_init('sha256');
        while (!feof($source)) {
            $chunk = fread($source, 1 << 20);
            if ($chunk === false || ($chunk === '' && feof($source))) {
                break;
            }
            hash_update($hash, $chunk);
            if (@fwrite($target, $chunk) !== strlen($chunk)) {
                return null;
            }
        }

        return hash_final($hash);
    }

    /** Removes what is over the limit, and what a process that died left behind. */
    private function prune(): void
    {
        $files = [];
        $total = 0;
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if (str_ends_with($file, '.part') || str_ends_with($file, '.lock')) {
                $this->removeLeftover($file);
                continue;
            }
            if (!is_file($file)) {
                continue;
            }
            $size = (int) @filesize($file);
            $files[] = ['file' => $file, 'size' => $size, 'used' => (int) @filemtime($file)];
            $total += $size;
        }
        usort($files, static fn (array $a, array $b): int => $a['used'] <=> $b['used']);
        foreach ($files as $entry) {
            if ($total <= $this->maxBytes) {
                break;
            }
            @unlink($entry['file']);
            $total -= $entry['size'];
        }
    }

    /** A half file or a lock is a leftover when nobody has the lock of its name. */
    private function removeLeftover(string $file): void
    {
        $lock = $this->lock(explode('.', basename($file))[0]);
        if ($lock !== null) {
            // The file of the lock goes with the lock. Removed here, it could be another's by then.
            if (str_ends_with($file, '.part')) {
                @unlink($file);
            }
            $lock->release();
        }
    }

    private function lock(string $name, float $waitSeconds = 0.0): ?FileLock
    {
        return $this->ensureDirectory() ? FileLock::take($this->directory . '/' . preg_replace('/[^0-9a-z-]/', '', $name) . '.lock', $waitSeconds) : null;
    }

    private function file(string $sha256): string
    {
        return $this->directory . '/' . preg_replace('/[^0-9a-f]/', '', $sha256);
    }

    /** Each time another name, so two writers never share a half file. */
    private function part(string $sha256): string
    {
        return $this->file($sha256) . '.' . bin2hex(random_bytes(4)) . '.part';
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->directory) || @mkdir($this->directory, 0o770, true) || is_dir($this->directory);
    }
}

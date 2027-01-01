<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * A lock that one holder has at a time: among the threads of a server, and among the processes
 * and containers that share the disk. It is a lock on a file, so it ends with its holder, however
 * that ends. Its file is removed when it is given back.
 */
final class FileLock
{
    private const int POLL_MICROSECONDS = 50_000;

    /** @param resource $handle */
    private function __construct(private readonly string $file, private $handle)
    {
    }

    /** Null when another still has it after `$waitSeconds`, or at once when its file cannot be made. */
    public static function take(string $file, float $waitSeconds = 0.0): ?self
    {
        $until = microtime(true) + $waitSeconds;
        while (true) {
            $handle = @fopen($file, 'c');
            if ($handle === false) {
                return null;
            }
            if (flock($handle, LOCK_EX | LOCK_NB) && self::isStillThere($file, $handle)) {
                return new self($file, $handle);
            }
            fclose($handle);
            if (microtime(true) >= $until) {
                return null;
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    public function release(): void
    {
        // Removed while it is still locked: whoever opened it before finds out in isStillThere.
        @unlink($this->file);
        fclose($this->handle);
    }

    /**
     * The one before may have removed the file between our opening and locking it. Then the next one
     * makes a new file, and a lock on the old one would keep nobody out.
     *
     * @param resource $handle
     */
    private static function isStillThere(string $file, $handle): bool
    {
        clearstatcache(true, $file);
        $there = @stat($file);
        $ours = fstat($handle);

        return $there !== false && $ours !== false && $there['ino'] === $ours['ino'];
    }
}

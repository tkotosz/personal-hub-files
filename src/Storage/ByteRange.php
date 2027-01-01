<?php

declare(strict_types=1);

namespace App\Storage;

/** One byte range of a file, both ends included (as in an HTTP `Range` header). */
final class ByteRange
{
    /** @param int|null $fileSize the size of the whole file, when it is known */
    public function __construct(public readonly int $start, public readonly int $end, public readonly ?int $fileSize = null)
    {
        if ($start < 0 || $end < $start) {
            throw new \InvalidArgumentException(sprintf('Invalid byte range %d-%d.', $start, $end));
        }
    }

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }

    /** Whether it is all of a file whose size is known. */
    public function isWholeFile(): bool
    {
        return $this->start === 0 && $this->end + 1 === $this->fileSize;
    }

    /**
     * The range a `Range` header asks for in a file of `$size` bytes: null for no header or one
     * this service ignores (several ranges), false for one that cannot be satisfied.
     */
    public static function fromHeader(?string $header, int $size): self|false|null
    {
        if ($header === null || preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            // The last N bytes.
            $suffix = (int) $m[2];
            if ($suffix === 0 || $size === 0) {
                return false;
            }

            return new self(max(0, $size - $suffix), $size - 1, $size);
        }
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start >= $size || $end < $start) {
            return false;
        }

        return new self($start, $end, $size);
    }
}

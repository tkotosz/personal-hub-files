<?php

declare(strict_types=1);

namespace App\Files;

/**
 * A path in the platform's files: `<folder>/<rest>`, UTF-8, `/`-separated, no empty, `.` or `..`
 * segment, no leading or trailing `/`, at most 1024 bytes. A folder alone (one segment) is a
 * valid directory path but not a file path.
 */
final class Path
{
    public const MAX_BYTES = 1024;

    private function __construct(public readonly string $value)
    {
    }

    /** A path (of a file or a directory), or null when the text is not a valid one. */
    public static function parse(string $value): ?self
    {
        if ($value === '' || strlen($value) > self::MAX_BYTES || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return null;
        }
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return new self($value);
    }

    /** A file path: at least a folder and a name. */
    public static function parseFile(string $value): ?self
    {
        $path = self::parse($value);

        return $path !== null && str_contains($path->value, '/') ? $path : null;
    }

    public function folder(): string
    {
        return explode('/', $this->value, 2)[0];
    }

    public function name(): string
    {
        $slash = strrpos($this->value, '/');

        return $slash === false ? $this->value : substr($this->value, $slash + 1);
    }

    public function parent(): ?self
    {
        $slash = strrpos($this->value, '/');

        return $slash === false ? null : new self(substr($this->value, 0, $slash));
    }

    /** @return list<self> every directory above this path, the folder first */
    public function ancestors(): array
    {
        $segments = explode('/', $this->value);
        $ancestors = [];
        for ($i = 1; $i < count($segments); $i++) {
            $ancestors[] = new self(implode('/', array_slice($segments, 0, $i)));
        }

        return $ancestors;
    }
}

<?php

declare(strict_types=1);

namespace App\Storage;

/**
 * For a test in a process of its own: `fopen` as the classes of this namespace see it. A cached
 * file is removed right after it was opened, as when another process makes room in the cache.
 *
 * @return resource|false
 */
function fopen(string $file, string $mode)
{
    $stream = \fopen($file, $mode);
    if (preg_match('~/cache/[0-9a-f]{64}$~', $file) === 1) {
        unlink($file);
    }

    return $stream;
}

<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * Drive refuses to trash a directory's folder because a file in it may not be touched by the
 * service. With full Drive access this should not happen for the owner's own files; it still can
 * for a file someone else owns and shared into the folder. Kept as a clear error rather than a
 * generic one.
 */
final class FolderHasForeignFiles extends \RuntimeException
{
    public function __construct(public readonly Path $directory)
    {
        parent::__construct(sprintf('Google Drive refused to delete the folder "%s": it holds a file the hub may not change (for example one someone else owns); move or delete that file in Drive first.', $directory->value));
    }
}

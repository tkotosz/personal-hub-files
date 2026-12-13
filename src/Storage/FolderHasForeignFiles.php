<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * The storage cannot remove a directory's folder because the owner put files into it by hand
 * (in the Drive app): with scope drive.file the service may not touch those, and Drive refuses
 * to trash a folder whose files it may not trash.
 */
final class FolderHasForeignFiles extends \RuntimeException
{
    public function __construct(public readonly Path $directory)
    {
        parent::__construct(sprintf('The folder "%s" holds files added in Google Drive by hand, which the hub may not touch; move or delete those in Drive first.', $directory->value));
    }
}

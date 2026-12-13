<?php

declare(strict_types=1);

namespace App\Storage;

/** Where an object of the hub went that a scan did not find in the hub's tree. */
enum ObjectWhereabouts
{
    /** In the storage's trash, still inside the hub's folder: deleted, restorable. */
    case Trashed;
    /** Moved out of the hub's folder, or gone for good: deleted, not restorable through the hub. */
    case LeftTheHub;
}

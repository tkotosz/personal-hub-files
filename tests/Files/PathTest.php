<?php

declare(strict_types=1);

namespace App\Tests\Files;

use App\Files\Path;
use PHPUnit\Framework\TestCase;

final class PathTest extends TestCase
{
    public function testAValidPath(): void
    {
        $path = Path::parseFile('wornways/videos/2026-11 recap.mp4');
        self::assertNotNull($path);
        self::assertSame('wornways', $path->folder());
        self::assertSame('2026-11 recap.mp4', $path->name());
        self::assertSame('wornways/videos', $path->parent()?->value);
        self::assertSame(['wornways', 'wornways/videos'], array_map(static fn (Path $p): string => $p->value, $path->ancestors()));
    }

    public function testInvalidPaths(): void
    {
        foreach (['', '/a/b', 'a/b/', 'a//b', 'a/./b', 'a/../b', "a/b\0c", "a/\nb", "a/\xff"] as $value) {
            self::assertNull(Path::parse($value), $value);
        }
        self::assertNull(Path::parse(str_repeat('a', 1025)));
        self::assertNotNull(Path::parse(str_repeat('a', 1024)));
    }

    public function testAFolderAloneIsADirectoryButNotAFile(): void
    {
        self::assertNotNull(Path::parse('activities'));
        self::assertNull(Path::parseFile('activities'));
    }
}

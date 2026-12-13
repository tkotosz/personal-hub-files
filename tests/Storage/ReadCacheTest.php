<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\LocalDiskStorage;
use App\Storage\ReadCache;
use App\Storage\Storage;
use PHPUnit\Framework\TestCase;

final class ReadCacheTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/read-cache-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testASecondReadComesFromTheCacheAndRangesWork(): void
    {
        $inner = new CountingStorage(new LocalDiskStorage($this->root . '/objects'));
        $cache = new ReadCache($inner, $this->root . '/cache', 1_000_000);
        $local = $this->root . '/input';
        @mkdir($this->root);
        file_put_contents($local, '0123456789');
        $sha = hash('sha256', '0123456789');
        $ref = $inner->put(Path::parseFile('a/b.txt') ?? throw new \LogicException(), $local, 'text/plain', null);

        self::assertSame('0123456789', stream_get_contents($cache->open($ref, $sha, null)));
        self::assertSame('3456', fread($cache->open($ref, $sha, new ByteRange(3, 6)), 4));
        self::assertSame(1, $inner->opened, 'fetched from the storage once');
    }

    public function testOverTheLimitTheLeastRecentlyUsedGoesFirst(): void
    {
        @mkdir($this->root);
        $cache = new ReadCache(new LocalDiskStorage($this->root . '/objects'), $this->root . '/cache', 25);
        foreach (['first-----', 'second----', 'third-----'] as $i => $content) {
            file_put_contents($this->root . '/input', $content);
            $cache->put(Path::parseFile('a/f' . $i) ?? throw new \LogicException(), $this->root . '/input', 'text/plain', null);
            touch($this->root . '/cache/read', time());
            if ($i === 0) {
                touch($this->root . '/cache/' . hash('sha256', $content), time() - 100);
            }
        }
        $kept = array_map('basename', glob($this->root . '/cache/*') ?: []);
        self::assertNotContains(hash('sha256', 'first-----'), $kept);
        self::assertContains(hash('sha256', 'third-----'), $kept);
    }
}

/** A storage that counts how often content is opened. */
final class CountingStorage implements Storage
{
    public int $opened = 0;

    public function __construct(private readonly Storage $inner)
    {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        return $this->inner->put($path, $localFile, $mediaType, $ref);
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        $this->opened++;

        return $this->inner->open($ref, $sha256, $range);
    }

    public function trash(string $ref): void
    {
    }

    public function untrash(string $ref, Path $path): void
    {
    }

    public function trashDirectory(Path $directory): void
    {
    }

    public function describeForeign(string $ref): \App\Storage\ForeignObject
    {
        return $this->inner->describeForeign($ref);
    }

    public function adopt(string $ref, Path $path): string
    {
        return $this->inner->adopt($ref, $path);
    }

    public function children(string $folderRef): array
    {
        return $this->inner->children($folderRef);
    }

    public function rootRef(): ?string
    {
        return $this->inner->rootRef();
    }

    public function rememberFolder(Path $directory, string $folderRef): void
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

<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\FileLock;
use App\Storage\LocalDiskStorage;
use App\Storage\ReadCache;
use App\Tests\Support\CountingStorage;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ReadCacheTest extends TestCase
{
    private const CONTENT = '0123456789';

    private string $root;
    private CountingStorage $inner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/read-cache-test-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->inner = new CountingStorage(new LocalDiskStorage($this->root . '/objects'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function cache(int $maxBytes = 1_000_000, float $waitSeconds = 5.0): ReadCache
    {
        return new ReadCache($this->inner, $this->root . '/cache', $maxBytes, $waitSeconds);
    }

    /** Puts a file into the storage, not into the cache. Returns its reference. */
    private function stored(string $content = self::CONTENT): string
    {
        file_put_contents($this->root . '/input', $content);

        return $this->inner->put(Path::parseFile('a/clip.mp4') ?? throw new \LogicException(), $this->root . '/input', 'video/mp4', null);
    }

    private static function sha(string $content = self::CONTENT): string
    {
        return hash('sha256', $content);
    }

    /** @return list<string> the names in the cache's folder */
    private function kept(): array
    {
        return array_map('basename', glob($this->root . '/cache/*') ?: []);
    }

    private function locked(string $name): FileLock
    {
        @mkdir($this->root . '/cache');

        return FileLock::take($this->root . '/cache/' . $name . '.lock') ?? throw new \LogicException('Not locked.');
    }

    public function testASecondReadComesFromTheCacheAndRangesWork(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();

        self::assertSame(self::CONTENT, stream_get_contents($cache->open($ref, self::sha(), null)));
        self::assertSame('3456', fread($cache->open($ref, self::sha(), new ByteRange(3, 6)), 4));
        self::assertSame(['all'], $this->inner->opened, 'fetched from the storage once');
        self::assertSame([self::sha()], $this->kept());
    }

    public function testARangeOfAFileNotCachedIsReadFromTheStorageAlone(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();

        self::assertSame('3456', fread($cache->open($ref, self::sha(), new ByteRange(3, 6)), 4));
        self::assertSame(['3-6'], $this->inner->opened, 'nothing but the range');
        self::assertSame([], $this->kept());
    }

    public function testTheFileIsFetchedAfterTheAnswerAndTheNextRangeComesFromTheCache(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();
        $cache->open($ref, self::sha(), new ByteRange(0, 1));

        $cache->fetchWanted();
        $cache->fetchWanted();

        self::assertSame('3456', fread($cache->open($ref, self::sha(), new ByteRange(3, 6)), 4));
        $cache->fetchWanted();
        self::assertSame(['0-1', 'all'], $this->inner->opened);
        self::assertSame([self::sha()], $this->kept());
    }

    public function testWhileAnotherFetchesTheFileARangeIsAnsweredAndNothingIsFetchedTwice(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();
        $other = $this->locked(self::sha());

        self::assertSame('3456', fread($cache->open($ref, self::sha(), new ByteRange(3, 6)), 4));
        $cache->fetchWanted();
        self::assertSame(['3-6'], $this->inner->opened);

        $other->release();
        $cache->open($ref, self::sha(), new ByteRange(7, 8));
        $cache->fetchWanted();
        self::assertSame(['3-6', '7-8', 'all'], $this->inner->opened);
        self::assertSame([self::sha()], $this->kept());
    }

    /** Each fetch after an answer keeps a thread of the server. */
    public function testOnlyOneFileAtATimeIsFetchedAfterAnAnswer(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();
        $other = $this->locked('after-answer');

        $cache->open($ref, self::sha(), new ByteRange(3, 6));
        $cache->fetchWanted();
        self::assertSame(['3-6'], $this->inner->opened);

        self::assertSame(self::CONTENT, stream_get_contents($cache->open($ref, self::sha(), null)), 'a read of the whole file does not care');
        $other->release();
        self::assertSame([self::sha()], $this->kept());
    }

    public function testAFileOverATenthOfTheCacheIsFetchedOnlyWhenItIsReadAsAWhole(): void
    {
        $cache = $this->cache(99);
        $ref = $this->stored();

        $cache->open($ref, self::sha(), new ByteRange(3, 6, 10));
        $cache->fetchWanted();
        self::assertSame(['3-6'], $this->inner->opened);

        $cache->open($ref, self::sha(), null);
        self::assertSame(['3-6', 'all'], $this->inner->opened);
        self::assertSame([self::sha()], $this->kept());
    }

    public function testAReadOfTheWholeFileWaitsForTheOneWhoFetchesIt(): void
    {
        $ref = $this->stored();
        mkdir($this->root . '/cache');
        $cached = $this->root . '/cache/' . self::sha();
        $other = proc_open([\PHP_BINARY, '-r', <<<'PHP'
            $lock = fopen($argv[1] . '.lock', 'c');
            flock($lock, LOCK_EX);
            echo "locked\n";
            usleep(300_000);
            file_put_contents($argv[1], '0123456789');
            PHP, $cached], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($other);
        self::assertSame("locked\n", fgets($pipes[1]));

        self::assertSame(self::CONTENT, stream_get_contents($this->cache()->open($ref, self::sha(), null)));
        self::assertSame([], $this->inner->opened, 'read from what the other fetched');
        self::assertSame([self::sha()], $this->kept(), 'the lock the other left behind is gone');
        proc_close($other);
    }

    public function testAReadOfTheWholeFileDoesNotWaitForEver(): void
    {
        $ref = $this->stored();
        $other = $this->locked(self::sha());

        self::assertSame(self::CONTENT, stream_get_contents($this->cache(waitSeconds: 0.1)->open($ref, self::sha(), null)));
        self::assertSame(['all'], $this->inner->opened);
        $other->release();
        self::assertSame([], $this->kept());
    }

    public function testContentThatDoesNotMatchItsSha256IsNeverKept(): void
    {
        $cache = $this->cache();
        $ref = $this->stored('changed by hand');

        self::assertSame('ng', fread($cache->open($ref, self::sha(), new ByteRange(3, 4)), 2));
        $cache->fetchWanted();
        self::assertSame([], $this->kept());

        self::assertSame('changed by hand', stream_get_contents($cache->open($ref, self::sha(), null)));
        self::assertSame([], $this->kept());
    }

    public function testAFetchThatFailsLeavesNothingBehind(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();
        $cache->open($ref, self::sha(), new ByteRange(3, 6));
        $this->inner->delete($ref);

        try {
            $cache->fetchWanted();
            self::fail('The storage has no such object.');
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->kept());
    }

    public function testWhatAProcessThatDiedLeftBehindIsRemovedButNotWhatIsInUse(): void
    {
        $ref = $this->stored();
        $inUse = $this->locked(self::sha('in use'));
        foreach ([self::sha('in use') . '.part', self::sha('dead') . '.part', self::sha('dead') . '.lock', self::sha('older') . '.0a1b2c3d.part', self::sha() . '.part'] as $name) {
            file_put_contents($this->root . '/cache/' . $name, 'half a fi');
        }

        self::assertSame(self::CONTENT, stream_get_contents($this->cache()->open($ref, self::sha(), null)));

        self::assertEqualsCanonicalizing([self::sha(), self::sha('in use') . '.part', self::sha('in use') . '.lock'], $this->kept());
        $inUse->release();
    }

    public function testWhatIsWrittenIsKeptUnlessItIsBeingFetched(): void
    {
        file_put_contents($this->root . '/input', self::CONTENT);
        $path = Path::parseFile('a/b.txt') ?? throw new \LogicException();
        $other = $this->locked(self::sha());
        $this->cache()->put($path, $this->root . '/input', 'text/plain', null);
        $other->release();
        self::assertSame([], $this->kept());

        $this->cache()->put($path, $this->root . '/input', 'text/plain', null);
        self::assertSame([self::sha()], $this->kept());
    }

    public function testAFileWithoutAChecksumIsReadFromTheStorageEachTime(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();

        self::assertSame(self::CONTENT, stream_get_contents($cache->open($ref, '', null)));
        self::assertSame('3456', fread($cache->open($ref, '', new ByteRange(3, 6)), 4));
        $cache->fetchWanted();
        self::assertSame(['all', '3-6'], $this->inner->opened);
        self::assertSame([], $this->kept());
    }

    /** The player of a browser asks for `bytes=0-` first. */
    public function testARangeOfAWholeSmallFileIsFetchedOnce(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();

        self::assertSame(self::CONTENT, stream_get_contents($cache->open($ref, self::sha(), new ByteRange(0, 9, 10))));
        $cache->fetchWanted();
        self::assertSame(['all'], $this->inner->opened);
        self::assertSame([self::sha()], $this->kept());
    }

    public function testARangeOfAWholeSmallFileDoesNotWaitForTheOneWhoFetchesIt(): void
    {
        $ref = $this->stored();
        $other = $this->locked(self::sha());
        $start = microtime(true);

        self::assertSame(self::CONTENT, stream_get_contents($this->cache()->open($ref, self::sha(), new ByteRange(0, 9, 10))));
        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertSame(['0-9'], $this->inner->opened);
        $other->release();
    }

    public function testARangeOfAWholeLargeFileIsReadFromTheStorageAtOnce(): void
    {
        $cache = $this->cache(1_000_000_000);
        $ref = $this->stored();
        $size = (16 << 20) + 1;

        $cache->open($ref, self::sha(), new ByteRange(0, $size - 1, $size));
        self::assertSame(['0-' . ($size - 1)], $this->inner->opened);
        $cache->fetchWanted();
        self::assertSame([self::sha()], $this->kept());
    }

    public function testAnEmptyFileInTheCacheIsNotTheContent(): void
    {
        $ref = $this->stored();
        mkdir($this->root . '/cache');
        $cached = $this->root . '/cache/' . self::sha();

        touch($cached);
        $cache = $this->cache();
        self::assertSame('2345', fread($cache->open($ref, self::sha(), new ByteRange(2, 5)), 4));
        $cache->fetchWanted();
        self::assertSame(self::CONTENT, file_get_contents($cached));

        file_put_contents($cached, '');
        self::assertSame(self::CONTENT, stream_get_contents($cache->open($ref, self::sha(), null)));
        self::assertSame(self::CONTENT, file_get_contents($cached));
    }

    public function testAFileThatIsEmptyIsCachedToo(): void
    {
        $cache = $this->cache();
        $ref = $this->stored('');

        self::assertSame('', stream_get_contents($cache->open($ref, self::sha(''), null)));
        self::assertSame('', stream_get_contents($cache->open($ref, self::sha(''), null)));
        self::assertSame(['all'], $this->inner->opened);
    }

    /** Another process may make room in the cache at any moment. */
    #[RunInSeparateProcess]
    public function testAFileRemovedJustAfterItWasOpenedIsReadToTheEndAndNotMadeAnew(): void
    {
        // First of all: PHP looks up once which fopen a call means.
        require __DIR__ . '/../Support/removed-after-opening.php';
        $ref = $this->stored();
        mkdir($this->root . '/cache');
        file_put_contents($this->root . '/cache/' . self::sha(), self::CONTENT);

        self::assertSame(self::CONTENT, stream_get_contents($this->cache()->open($ref, self::sha(), null)));
        self::assertSame([], $this->inner->opened, 'read from the cache');
        self::assertSame([], $this->kept());
    }

    public function testReadingAFileMakesItTheMostRecentlyUsed(): void
    {
        $cache = $this->cache();
        $ref = $this->stored();
        $cache->open($ref, self::sha(), null);
        $cached = $this->root . '/cache/' . self::sha();
        touch($cached, time() - 1000);

        self::assertSame('3456', fread($cache->open($ref, self::sha(), new ByteRange(3, 6)), 4));
        clearstatcache();
        self::assertGreaterThan(time() - 100, filemtime($cached));
        self::assertSame(self::CONTENT, file_get_contents($cached));
    }

    public function testOverTheLimitTheLeastRecentlyUsedGoesFirst(): void
    {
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

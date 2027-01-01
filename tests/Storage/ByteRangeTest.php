<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\ByteRange;
use PHPUnit\Framework\TestCase;

final class ByteRangeTest extends TestCase
{
    public function testRangesOfATenByteFile(): void
    {
        $cases = ['bytes=0-3' => [0, 3], 'bytes=5-' => [5, 9], 'bytes=-4' => [6, 9], 'bytes=8-100' => [8, 9], 'bytes=-100' => [0, 9]];
        foreach ($cases as $header => [$start, $end]) {
            $range = ByteRange::fromHeader($header, 10);
            self::assertInstanceOf(ByteRange::class, $range, $header);
            self::assertSame([$start, $end, 10], [$range->start, $range->end, $range->fileSize], $header);
        }
    }

    public function testWhetherItIsAllOfTheFile(): void
    {
        foreach (['bytes=0-' => true, 'bytes=0-9' => true, 'bytes=-10' => true, 'bytes=0-8' => false, 'bytes=1-' => false] as $header => $whole) {
            $range = ByteRange::fromHeader($header, 10);
            self::assertInstanceOf(ByteRange::class, $range, $header);
            self::assertSame($whole, $range->isWholeFile(), $header);
        }
        self::assertFalse((new ByteRange(0, 9))->isWholeFile(), 'the size is not known');
    }

    public function testIgnoredAndUnsatisfiable(): void
    {
        self::assertNull(ByteRange::fromHeader(null, 10));
        self::assertNull(ByteRange::fromHeader('bytes=0-1,3-4', 10));
        self::assertNull(ByteRange::fromHeader('items=0-1', 10));
        self::assertFalse(ByteRange::fromHeader('bytes=10-', 10));
        self::assertFalse(ByteRange::fromHeader('bytes=5-2', 10));
        self::assertFalse(ByteRange::fromHeader('bytes=-0', 10));
    }
}

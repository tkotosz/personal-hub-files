<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Storage\GoogleDrive\ResponseStream;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class ResponseStreamTest extends TestCase
{
    /**
     * @param iterable<string> $pieces
     * @return resource
     */
    private static function stream(iterable $pieces)
    {
        $client = new MockHttpClient(new MockResponse($pieces));

        return ResponseStream::of($client, $client->request('GET', 'https://drive.test/file', ['buffer' => false]));
    }

    public function testEveryPieceComesInOrderWhateverTheSizeOfTheReads(): void
    {
        foreach ([1, 7, 1 << 20] as $size) {
            $stream = self::stream(['first,', str_repeat('x', 100_000), ',last']);
            $read = '';
            while (!feof($stream)) {
                $read .= fread($stream, $size === 1 ? 1000 : $size);
            }
            self::assertSame('first,' . str_repeat('x', 100_000) . ',last', $read);
        }
    }

    /** Asked anew for each read, the client takes in more than it gives, and the rest piles up in the memory. */
    public function testAFileIsReadWithOneRunOfTheClient(): void
    {
        $client = new class (new MockResponse(['first,', 'second,', 'last'])) extends MockHttpClient {
            public int $runs = 0;

            public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
            {
                $this->runs++;

                return parent::stream($responses, $timeout);
            }
        };
        $stream = ResponseStream::of($client, $client->request('GET', 'https://drive.test/file', ['buffer' => false]));

        self::assertSame('first,second,last', stream_get_contents($stream));
        self::assertSame(1, $client->runs);
    }

    public function testAConnectionThatBreaksIsAWarningAndTheEnd(): void
    {
        $stream = self::stream((static function (): \Generator {
            yield 'the start';
            throw new TransportException('the connection broke');
        })());
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $read = stream_get_contents($stream);
        } finally {
            restore_error_handler();
        }

        self::assertSame(['the start', ['the connection broke'], true], [$read, $warnings, feof($stream)]);
    }
}

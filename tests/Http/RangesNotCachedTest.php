<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Access\CallerTokens;
use App\Http\FetchAfterAnswer;
use App\Storage\LocalDiskStorage;
use App\Storage\ReadCache;
use App\Storage\Storage;
use App\Tests\Support\CountingStorage;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/** A video played by ranges, with the read cache in front of the storage as it is with Google Drive. */
final class RangesNotCachedTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private CountingStorage $inner;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ranges-not-cached-' . bin2hex(random_bytes(4));
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->inner = new CountingStorage(new LocalDiskStorage($this->root . '/objects'));
        self::getContainer()->set(Storage::class, new ReadCache($this->inner, $this->root . '/cache', 1_000_000));
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        ignore_user_abort(false);
        $this->db->rollBack();
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    /** @param array<string, string> $server */
    private function send(string $method, ?string $body = null, array $server = []): string
    {
        $token = self::getContainer()->get(CallerTokens::class)->tokenFor('owner');
        $this->client->request($method, '/files/trips/clips/made-up.mp4', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, ...$server], $body);

        return (string) $this->client->getInternalResponse()->getContent();
    }

    public function testTheFirstPieceComesFromTheStorageAndTheNextOnesFromTheCache(): void
    {
        $this->send('PUT', '0123456789');
        exec('rm -rf ' . escapeshellarg($this->root . '/cache'));

        self::assertSame('01', $this->send('GET', null, ['HTTP_RANGE' => 'bytes=0-1']));
        self::assertSame(206, $this->client->getResponse()->getStatusCode());
        self::assertSame('23', $this->send('GET', null, ['HTTP_RANGE' => 'bytes=2-3']));
        self::assertSame('789', $this->send('GET', null, ['HTTP_RANGE' => 'bytes=-3']));
        self::assertSame(['0-1', 'all'], $this->inner->opened);
        self::assertSame(1, ignore_user_abort(), 'the fetch runs also when the caller is gone');
    }

    public function testTheFirstRequestOfAPlayerFetchesASmallFileOnce(): void
    {
        $this->send('PUT', '0123456789');
        exec('rm -rf ' . escapeshellarg($this->root . '/cache'));

        self::assertSame('0123456789', $this->send('GET', null, ['HTTP_RANGE' => 'bytes=0-']));
        self::assertSame(206, $this->client->getResponse()->getStatusCode());
        self::assertSame('bytes 0-9/10', $this->client->getResponse()->headers->get('Content-Range'));
        self::assertSame(['all'], $this->inner->opened);
    }

    public function testAFetchThatFailsAfterTheAnswerIsOnlyLogged(): void
    {
        $this->send('PUT', '0123456789');
        exec('rm -rf ' . escapeshellarg($this->root . '/cache'));
        $this->inner->wholeFails = true;

        self::assertSame('01', $this->send('GET', null, ['HTTP_RANGE' => 'bytes=0-1']));
        self::assertSame(['0-1', 'all'], $this->inner->opened);
    }

    /** What measures the request or ends its log context must not wait for the fetch. */
    public function testTheFetchIsTheLastThingOfARequest(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listeners = $dispatcher->getListeners('kernel.terminate');
        $last = end($listeners);

        self::assertIsArray($last);
        self::assertInstanceOf(FetchAfterAnswer::class, $last[0]);
    }
}

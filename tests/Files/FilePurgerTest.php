<?php

declare(strict_types=1);

namespace App\Tests\Files;

use App\Access\Caller;
use App\Files\FilePurger;
use App\Files\Files;
use App\Files\Path;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FilePurgerTest extends KernelTestCase
{
    public function testFilesDeletedBeforeTheCutoffGoForGood(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $files = self::getContainer()->get(Files::class);
        $db->beginTransaction();
        try {
            $local = (string) tempnam(sys_get_temp_dir(), 'test');
            file_put_contents($local, 'old');
            $old = (string) $files->put(Caller::owner(), Path::parseFile('zz-purge/old.txt') ?? throw new \LogicException(), $local, hash('sha256', 'old'), 3, 'text/plain', false)['file']['id'];
            $recent = (string) $files->put(Caller::owner(), Path::parseFile('zz-purge/recent.txt') ?? throw new \LogicException(), $local, hash('sha256', 'old'), 3, 'text/plain', false)['file']['id'];
            unlink($local);
            $db->executeStatement("UPDATE files SET deleted_at = now() - interval '31 days' WHERE id = ?", [$old]);
            $db->executeStatement("UPDATE files SET deleted_at = now() - interval '1 day' WHERE id = ?", [$recent]);

            self::assertSame(1, self::getContainer()->get(FilePurger::class)->purge(new \DateTimeImmutable('-30 days')));
            self::assertFalse($db->fetchOne('SELECT 1 FROM files WHERE id = ?', [$old]));
            self::assertSame(1, $db->fetchOne('SELECT 1 FROM files WHERE id = ?', [$recent]));
            self::assertSame('files.file.purged', $db->fetchOne("SELECT body::jsonb->>'type' FROM messenger_messages WHERE body::jsonb->>'subject' = ? ORDER BY id DESC LIMIT 1", [$old]));
        } finally {
            $db->rollBack();
        }
    }
}

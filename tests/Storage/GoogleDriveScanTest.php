<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Access\AccessRules;
use App\Access\Caller;
use App\Files\FilePurger;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\SearchDocuments;
use App\Files\FilesError;
use App\Files\Path;
use App\GraphQL\FileSchema;
use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\DriveConnection;
use App\Uploads\UploadGrants;
use App\Storage\GoogleDrive\GoogleDriveStorage;
use App\Storage\OutsideHubFolder;
use App\Tests\Support\FakeDrive;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Files on Google Drive with full access (a fake Drive, the real database in a rolled-back
 * transaction): the scan brings in what the owner changed by hand in the hub's folder, and the
 * service never touches anything outside that folder.
 */
final class GoogleDriveScanTest extends KernelTestCase
{
    private Connection $db;
    private FakeDrive $drive;
    private DriveConnection $connection;
    private GoogleDriveStorage $storage;
    private Files $files;
    private FileSchema $schema;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->db = $container->get(Connection::class);
        $this->db->beginTransaction();
        $this->drive = new FakeDrive();
        $this->connection = new DriveConnection($this->db);
        $this->connection->useAccount('owner@example.com');
        $client = new DriveClient($this->drive->client(), $this->connection, $this->drive->connections());
        $this->storage = new GoogleDriveStorage($client, $this->db, 'personal-hub');
        $records = $container->get(FileRecords::class);
        $access = $container->get(AccessRules::class);
        $this->files = new Files($this->db, $this->storage, $records, $access, $container->get(EventRecorder::class), $this->connection, $this->storage, $container->get(SearchDocuments::class));
        $this->schema = new FileSchema($this->files, $records, $access, $this->connection, $client, $container->get(UploadGrants::class), new NullLogger(), self::$kernel->getProjectDir() . '/schema', 'google-drive', '');
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    private function put(string $path, string $content): string
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($local, $content);
        $file = $this->files->put(Caller::owner(), Path::parseFile($path) ?? throw new \LogicException($path), $local, hash('sha256', $content), strlen($content), 'text/plain', false);
        unlink($local);

        return (string) $file['file']['id'];
    }

    private static function path(string $path): Path
    {
        return Path::parseFile($path) ?? throw new \LogicException($path);
    }

    private function folderId(string $path): string
    {
        return (string) $this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', [$path]);
    }

    private function ref(string $id): string
    {
        return (string) $this->db->fetchOne('SELECT storage_ref FROM files WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function query(string $query, array $variables = []): array
    {
        return $this->schema->admin(Caller::owner())->execute($query, $variables);
    }

    public function testFilesAndFoldersAddedByHandAreFoundByTheScan(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $hand = $this->drive->fileByHand($this->folderId('owner-notes/trip'), 'dropped by hand.txt', 'hello');
        $folder = $this->drive->folderByHand($this->folderId('owner-notes'), 'made by hand');
        $deep = $this->drive->fileByHand($folder, 'deep.txt', 'deep');

        $scan = $this->query('mutation { scanDrive { added { path size sha256 } moved removed restored skipped userErrors { code } } }')['data']['scanDrive'];

        self::assertEqualsCanonicalizing([
            ['path' => 'owner-notes/trip/dropped by hand.txt', 'size' => 5.0, 'sha256' => hash('sha256', 'hello')],
            ['path' => 'owner-notes/made by hand/deep.txt', 'size' => 4.0, 'sha256' => hash('sha256', 'deep')],
        ], $scan['added']);
        self::assertSame([0, 0, 0, 0], [$scan['moved'], $scan['removed'], $scan['restored'], $scan['skipped']]);
        self::assertSame($hand, $this->db->fetchOne("SELECT storage_ref FROM files WHERE path = 'owner-notes/trip/dropped by hand.txt'"));
        self::assertSame($deep, $this->db->fetchOne("SELECT storage_ref FROM files WHERE path = 'owner-notes/made by hand/deep.txt'"));
        self::assertSame(['added' => 2, 'moved' => 0, 'removed' => 0, 'restored' => 0, 'skipped' => 0], $this->query('{ drive { lastScan { added moved removed restored skipped } } }')['data']['drive']['lastScan']);

        // A second scan changes nothing; a folder with hand-added files can now be deleted.
        self::assertSame([], $this->query('mutation { scanDrive { added { path } } }')['data']['scanDrive']['added']);
        $delete = $this->query('mutation { deleteDirectory(path: "owner-notes/trip") { path userErrors { code } } }');
        self::assertSame(['path' => 'owner-notes/trip', 'userErrors' => []], $delete['data']['deleteDirectory']);
    }

    public function testAFileDriveKnowsOnlyAnMd5OfIsFoundToo(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $part = $this->drive->fileOfATakeout($this->folderId('owner-notes/trip'), 'takeout-1-001.zip', 'a part');

        $scan = $this->files->scan();

        self::assertSame(['owner-notes/trip/takeout-1-001.zip'], array_column($scan['added'], 'path'));
        self::assertSame([6, ''], [$scan['added'][0]['size'], $scan['added'][0]['sha256']]);
        self::assertSame(0, $scan['skipped']);
        self::assertSame($part, $this->ref((string) $scan['added'][0]['id']));

        // Its checksum goes with a copy; new content has a sha256.
        $from = Path::parseFile('owner-notes/trip/takeout-1-001.zip') ?? throw new \LogicException();
        $copy = $this->files->copy(Caller::owner(), $from, Path::parseFile('owner-notes/trip/copy.zip') ?? throw new \LogicException());
        self::assertSame(['', md5('a part')], [$copy['sha256'], $copy['md5']]);
        $this->put('owner-notes/trip/copy.zip', 'new');
        self::assertSame([hash('sha256', 'new'), null], $this->db->fetchNumeric('SELECT sha256, md5 FROM files WHERE id = ?', [$copy['id']]));
    }

    public function testAFileMovedOrRenamedByHandInsideTheHubsFolderMovesHereToo(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $other = $this->put('owner-notes/home/b.txt', 'b');
        $this->drive->moveByHand($this->ref($id), $this->folderId('owner-notes/home'), 'renamed.txt');

        $scan = $this->files->scan();

        self::assertSame(1, $scan['moved']);
        self::assertSame('owner-notes/home/renamed.txt', $this->db->fetchOne('SELECT path FROM files WHERE id = ?', [$id]));
        self::assertSame('owner-notes/home/b.txt', $this->db->fetchOne('SELECT path FROM files WHERE id = ?', [$other]));
    }

    public function testWhatTheHubDoesWhileAScanRunsStaysAsItIs(): void
    {
        $moved = $this->put('owner-notes/trip/moved.txt', 'moved');
        $deleted = $this->put('owner-notes/trip/deleted.txt', 'deleted');
        $stored = '';
        $this->drive->afterListing[$this->folderId('owner-notes/trip')] = function () use (&$stored): void {
            $stored = $this->put('owner-notes/new/stored.txt', 'stored');
            $this->files->move(Caller::owner(), self::path('owner-notes/trip/moved.txt'), self::path('owner-notes/new/moved.txt'));
            $this->files->deleteByPath(Caller::owner(), self::path('owner-notes/trip/deleted.txt'));
        };

        $scan = $this->files->scan();

        self::assertNotSame('', $stored);
        self::assertSame([[], 0, 0, 0, 0], [$scan['added'], $scan['moved'], $scan['removed'], $scan['restored'], $scan['skipped']]);
        self::assertSame([$moved => 'owner-notes/new/moved.txt', $stored => 'owner-notes/new/stored.txt'], $this->db->fetchAllKeyValue('SELECT id, path FROM files WHERE deleted_at IS NULL AND id IN (?, ?, ?) ORDER BY path', [$moved, $deleted, $stored]));
        // the new folder is still known: the next file goes into it, not into a second one of its name
        $folder = $this->folderId('owner-notes/new');
        $this->put('owner-notes/new/next.txt', 'next');
        self::assertSame([$folder], $this->drive->files[$this->ref($stored)]['parents']);
        self::assertSame($folder, $this->folderId('owner-notes/new'));

        $next = $this->files->scan();
        self::assertSame([[], 0, 0, 0, 0], [$next['added'], $next['moved'], $next['removed'], $next['restored'], $next['skipped']]);
    }

    public function testOneDirectoryIsLookedThroughWithoutReadingTheOthers(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $this->put('owner-notes/home/b.txt', 'b');
        $moved = $this->put('owner-notes/home/moved.txt', 'moved');
        $back = $this->put('owner-notes/trip/back.txt', 'back');
        $this->files->deleteById(Caller::owner(), $back);
        $this->drive->trashByHand($this->ref($back), false);
        $day = $this->drive->folderByHand($this->folderId('owner-notes/trip'), 'day one');
        $this->drive->fileByHand($day, 'new.txt', 'new');
        $this->drive->moveByHand($this->ref($moved), $day);
        $elsewhere = $this->drive->fileByHand($this->folderId('owner-notes/home'), 'elsewhere.txt', 'elsewhere');
        $listed = [];
        foreach (['owner-notes/trip', 'owner-notes/home'] as $path) {
            $this->drive->afterListing[$this->folderId($path)] = static function () use (&$listed, $path): void {
                $listed[] = $path;
            };
        }

        $scan = $this->query('mutation { scanDrive(directory: "owner-notes/trip") { added { path } moved removed restored skipped userErrors { code } } }')['data']['scanDrive'];

        self::assertSame(['added' => [['path' => 'owner-notes/trip/day one/new.txt']], 'moved' => 1, 'removed' => 0, 'restored' => 1, 'skipped' => 0, 'userErrors' => []], $scan);
        self::assertSame(['owner-notes/trip'], $listed);
        self::assertSame('owner-notes/trip/day one/moved.txt', $this->db->fetchOne('SELECT path FROM files WHERE id = ?', [$moved]));
        self::assertNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$back]));
        self::assertFalse($this->db->fetchOne('SELECT id FROM files WHERE storage_ref = ?', [$elsewhere]));
        // it is not the look through everything that the connection shows
        self::assertNull($this->query('{ drive { lastScan { added } } }')['data']['drive']['lastScan']);

        // the whole scan has only the rest left to do
        $rest = $this->files->scan();
        self::assertSame(['owner-notes/home/elsewhere.txt'], array_column($rest['added'], 'path'));
        self::assertSame([0, 0, 0, 0], [$rest['moved'], $rest['removed'], $rest['restored'], $rest['skipped']]);
    }

    public function testAFolderOnlyMadeInDriveIsFoundByItsPath(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $folder = $this->drive->folderByHand($this->folderId('owner-notes'), 'imports');
        $day = $this->drive->folderByHand($folder, '2026-05-01');
        $this->drive->fileOfATakeout($day, 'takeout-1-001.zip', 'a part');

        $scan = $this->files->scanDrive(Caller::owner(), Path::parse('owner-notes/imports/2026-05-01'));

        self::assertSame(['owner-notes/imports/2026-05-01/takeout-1-001.zip'], array_column($scan['added'], 'path'));
        // the next file of the hub goes into the folder that is there
        $id = $this->put('owner-notes/imports/2026-05-01/next.txt', 'next');
        self::assertSame([$day], $this->drive->files[$this->ref($id)]['parents']);
    }

    public function testADirectoryDriveDoesNotHaveIsSaidAndNothingIsTakenAway(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $this->drive->trashByHand($this->ref($id));

        foreach (['owner-notes/gone' => 'NOT_FOUND', 'owner-notes//trip' => 'INVALID_PATH'] as $path => $code) {
            $scan = $this->query('mutation($path: String) { scanDrive(directory: $path) { added { path } userErrors { path code } } }', ['path' => $path])['data']['scanDrive'];
            self::assertSame(['added' => [], 'userErrors' => [['path' => ['directory'], 'code' => $code]]], $scan);
        }
        // a file that is missing is left to the whole scan
        self::assertSame(0, $this->files->scanDrive(Caller::owner(), Path::parse('owner-notes/trip'))['removed']);
        self::assertNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
    }

    public function testAFileTrashedByHandIsDeletedAndCanBeRestored(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $this->drive->trashByHand($this->ref($id));

        self::assertSame(1, $this->files->scan()['removed']);
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));

        $restored = $this->query('mutation($id: ID!) { restoreFile(id: $id) { file { path restorable } userErrors { code } } }', ['id' => $id]);
        self::assertSame(['path' => 'owner-notes/trip/a.txt', 'restorable' => true], $restored['data']['restoreFile']['file']);
        self::assertFalse($this->drive->files[$this->ref($id)]['trashed']);
    }

    public function testAFileTakenOutOfDrivesTrashByHandComesBack(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $this->files->deleteById(Caller::owner(), $id);
        $this->drive->trashByHand($this->ref($id), false);

        self::assertSame(1, $this->files->scan()['restored']);
        self::assertNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
    }

    public function testAFileMovedOutOfTheHubsFolderOrDeletedForGoodByHandIsGone(): void
    {
        $out = $this->put('owner-notes/trip/out.txt', 'o');
        $gone = $this->put('owner-notes/trip/gone.txt', 'g');
        $mine = $this->drive->folderByHand('root', 'my own things');
        $this->drive->moveByHand($this->ref($out), $mine);
        $this->drive->deleteByHand($this->ref($gone));

        self::assertSame(2, $this->files->scan()['removed']);

        foreach ([$out, $gone] as $id) {
            $deleted = $this->query('{ deletedFiles { nodes { id restorable } } }')['data']['deletedFiles']['nodes'];
            self::assertContains(['id' => $id, 'restorable' => false], $deleted);
            try {
                $this->files->restore(Caller::owner(), $id);
                self::fail('A file that left the hub cannot be restored.');
            } catch (FilesError $error) {
                self::assertSame('left_storage', $error->errorCode);
            }
        }

        // The purge removes only the records: the owner's file outside the hub stays in Drive.
        $calls = count($this->drive->calls);
        $purger = new FilePurger($this->db, $this->storage, self::getContainer()->get(EventRecorder::class));
        self::assertSame(2, $purger->purge(new \DateTimeImmutable('+1 minute')));
        self::assertArrayHasKey(array_key_last(array_filter($this->drive->files, static fn (array $f): bool => $f['parents'] === [$mine])), $this->drive->files);
        self::assertSame([], array_filter(array_slice($this->drive->calls, $calls), static fn (string $call): bool => str_starts_with($call, 'DELETE')));
    }

    public function testTheScanLeavesOutWhatItCannotKeep(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $this->drive->fileByHand($this->folderId('owner-notes/trip'), 'notes', '', 'application/vnd.google-apps.document');
        $this->drive->fileByHand($this->folderId(''), 'in the root.txt');
        $this->drive->fileByHand($this->folderId('owner-notes/trip'), 'a.txt', 'same name twice');

        $scan = $this->files->scan();

        self::assertSame([], $scan['added']);
        self::assertSame(3, $scan['skipped']);
    }

    public function testTheServiceNeverTouchesAnythingOutsideItsFolder(): void
    {
        $this->put('owner-notes/trip/a.txt', 'a');
        $elsewhere = $this->drive->fileByHand('root', 'private.pdf', 'private');
        $elsewhereFolder = $this->drive->folderByHand('root', 'Taxes');
        $before = count($this->drive->calls);

        foreach ([
            fn () => $this->storage->open($elsewhere, '', null),
            fn () => $this->storage->trash($elsewhere),
            fn () => $this->storage->delete($elsewhere),
            fn () => $this->storage->move($elsewhere, Path::parseFile('owner-notes/x.txt') ?? throw new \LogicException()),
            fn () => $this->storage->copy($elsewhere, Path::parseFile('owner-notes/x.txt') ?? throw new \LogicException()),
            fn () => $this->storage->whereIs($elsewhere),
            fn () => $this->storage->children($elsewhereFolder),
            fn () => $this->storage->children('root'),
        ] as $call) {
            try {
                $call();
                self::fail('Refused before calling Drive.');
            } catch (OutsideHubFolder) {
            }
        }
        self::assertSame($before, count($this->drive->calls), 'no Drive call was made');

        // The scan lists only the hub's tree: nothing from the rest of My Drive comes in.
        $this->files->scan();
        self::assertFalse($this->db->fetchOne("SELECT id FROM files WHERE path LIKE '%private%' OR path LIKE 'Taxes%'"));
        self::assertSame([], array_filter($this->drive->calls, static fn (string $call): bool => str_contains($call, $elsewhere) || str_contains($call, $elsewhereFolder)));
    }

    public function testAnExistingRootFolderIsFoundByItsNameAndNotMadeTwice(): void
    {
        $root = $this->drive->folderByHand('root', 'personal-hub');
        $trip = $this->drive->folderByHand($root, 'owner-notes');
        $this->drive->fileByHand($trip, 'from before.txt', 'old');

        $added = $this->files->scan()['added'];
        self::assertSame(['owner-notes/from before.txt'], array_column($added, 'path'));

        $this->put('owner-notes/new.txt', 'n');
        self::assertSame([$root], array_keys(array_filter($this->drive->files, static fn (array $f): bool => $f['name'] === 'personal-hub')));
    }

    public function testAFolderHoldingAFileSomeoneElseOwnsIsNotDeleted(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $this->drive->fileByHand($this->folderId('owner-notes/trip'), 'shared with me.txt', 's', 'text/plain', true);

        $result = $this->query('mutation { deleteDirectory(path: "owner-notes/trip") { path userErrors { path code message } } }');
        self::assertNull($result['data']['deleteDirectory']['path']);
        self::assertSame('FOLDER_HAS_FOREIGN_FILES', $result['data']['deleteDirectory']['userErrors'][0]['code']);
        self::assertStringContainsString('"owner-notes/trip"', $result['data']['deleteDirectory']['userErrors'][0]['message']);
        self::assertNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
    }

    public function testADeletedFolderGoesToTheTrashAndARestoredFileGetsAFolderAgain(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $old = $this->folderId('owner-notes/trip');

        $result = $this->query('mutation { deleteDirectory(path: "owner-notes/trip") { path userErrors { code } } }');
        self::assertSame(['path' => 'owner-notes/trip', 'userErrors' => []], $result['data']['deleteDirectory']);
        self::assertTrue($this->drive->files[$old]['trashed']);

        $this->files->restore(Caller::owner(), $id);
        $new = $this->folderId('owner-notes/trip');
        self::assertNotSame($old, $new);
        self::assertSame([$new], $this->drive->files[$this->ref($id)]['parents']);
        self::assertFalse($this->drive->files[$this->ref($id)]['trashed']);
    }

    public function testLessThanFullDriveAccessIsRefusedAndShown(): void
    {
        $this->drive->grantedScope = 'https://www.googleapis.com/auth/drive.file';
        $this->drive->accessToken = 'a-narrower-token';

        $this->query('mutation { scanDrive { skipped } }');

        $drive = $this->query('{ drive { connected lastError } }')['data']['drive'];
        self::assertTrue($drive['connected']);
        self::assertStringContainsString('without full access', (string) $drive['lastError']);
    }

    public function testAnotherGoogleAccountForgetsTheFolderIdsOfTheOldOne(): void
    {
        $this->put('owner-notes/a.txt', 'a');
        // a folder id cached for the first account only
        $this->db->executeStatement("INSERT INTO drive_folders (path, drive_id) VALUES ('old-only', 'id-of-the-old-account')");

        $this->drive->account = 'someone-else@example.com';
        $this->drive->accessToken = 'another-token';
        $this->put('owner-notes/b.txt', 'b');

        self::assertFalse($this->db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = 'old-only'"), 'the old account\'s folder ids are forgotten');
        self::assertSame('someone-else@example.com', $this->query('{ drive { account } }')['data']['drive']['account']);
    }

    public function testANewDirectoryIsAFolderInDriveAndEmptyFoldersComeAndGoWithTheScan(): void
    {
        $this->put('owner-notes/a.txt', 'a');
        $created = $this->query('mutation { createDirectory(path: "owner-notes/empty") { directory { path } userErrors { code } } }');
        self::assertSame([], $created['data']['createDirectory']['userErrors']);
        self::assertNotSame('', $this->folderId('owner-notes/empty'), 'made in Drive too');

        // An empty folder made by hand in Drive shows up; one deleted by hand goes.
        $this->drive->folderByHand($this->folderId('owner-notes'), 'by hand');
        $this->drive->deleteByHand($this->folderId('owner-notes/empty'));
        $this->query('mutation { scanDrive { skipped } }');

        $browsed = $this->query('{ directory(path: "owner-notes") { directories { path } files { totalCount } } }')['data']['directory'];
        self::assertSame(['directories' => [['path' => 'owner-notes/by hand']], 'files' => ['totalCount' => 1]], $browsed);
        self::assertNull($this->query('{ directory(path: "owner-notes/empty") { path } }')['data']['directory']);
    }
}

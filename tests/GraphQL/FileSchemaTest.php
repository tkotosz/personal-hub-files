<?php

declare(strict_types=1);

namespace App\Tests\GraphQL;

use App\Access\Caller;
use App\Files\Files;
use App\Files\Path;
use App\GraphQL\FileSchema;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The admin subgraph against the real database, in a transaction that is rolled back. */
final class FileSchemaTest extends KernelTestCase
{
    private Connection $db;
    private FileSchema $schema;
    private Files $files;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->schema = self::getContainer()->get(FileSchema::class);
        $this->files = self::getContainer()->get(Files::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function query(?Caller $caller, string $query, array $variables = []): array
    {
        return $this->schema->admin($caller)->execute($query, $variables);
    }

    private function put(Caller $caller, string $path, string $content): string
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($local, $content);
        $file = $this->files->put($caller, Path::parseFile($path) ?? throw new \LogicException($path), $local, hash('sha256', $content), strlen($content), 'text/plain', false);
        unlink($local);

        return (string) $file['file']['id'];
    }

    public function testTheOwnerListsEveryFolder(): void
    {
        $this->put(Caller::owner(), 'zz-test-a/one.txt', 'one');
        $this->put(Caller::service('wornways'), 'wornways/zz-test/two.txt', 'two!');
        $result = $this->query(Caller::owner(), '{ files(prefix: "zz-test-a/") { totalCount nodes { path name folder size mediaType } } folders { name fileCount size } }');
        self::assertSame([['path' => 'zz-test-a/one.txt', 'name' => 'one.txt', 'folder' => 'zz-test-a', 'size' => 3.0, 'mediaType' => 'text/plain']], $result['data']['files']['nodes']);
        $folders = array_column($result['data']['folders'], null, 'name');
        self::assertSame(1, $folders['zz-test-a']['fileCount']);
        self::assertArrayHasKey('wornways', $folders);
    }

    public function testAServiceSeesItsOwnAndGrantedFoldersOnly(): void
    {
        $this->put(Caller::owner(), 'secret-stuff/a.txt', 'a');
        $id = $this->put(Caller::service('activities'), 'activities/ride.fit', 'fit');
        $wornways = Caller::service('wornways');
        $folders = array_column($this->query($wornways, '{ folders { name } }')['data']['folders'], 'name');
        self::assertContains('activities', $folders);
        self::assertNotContains('secret-stuff', $folders);
        self::assertSame('activities/ride.fit', $this->query($wornways, 'query($id: ID!) { file(id: $id) { path } }', ['id' => $id])['data']['file']['path']);
        self::assertNull($this->query(Caller::service('stranger'), 'query($id: ID!) { file(id: $id) { path } }', ['id' => $id])['data']['file']);
        self::assertSame('No access to the folder "secret-stuff".', $this->query($wornways, '{ files(folder: "secret-stuff") { totalCount } }')['errors'][0]['message']);
    }

    public function testDeleteAndRestore(): void
    {
        $id = $this->put(Caller::owner(), 'zz-test-b/note.txt', 'note');
        $deleted = $this->query(Caller::owner(), 'mutation($id: ID!) { deleteFile(id: $id) { file { deletedAt } userErrors { code } } }', ['id' => $id]);
        self::assertNotNull($deleted['data']['deleteFile']['file']['deletedAt']);
        self::assertSame(1, $this->query(Caller::owner(), '{ deletedFiles { totalCount } }')['data']['deletedFiles']['totalCount'] >= 1 ? 1 : 0);

        // Someone else took the path meanwhile: the restore is refused.
        $this->put(Caller::owner(), 'zz-test-b/note.txt', 'newer');
        $refused = $this->query(Caller::owner(), 'mutation($id: ID!) { restoreFile(id: $id) { file { id } userErrors { code } } }', ['id' => $id]);
        self::assertSame([['code' => 'CONFLICT']], $refused['data']['restoreFile']['userErrors']);

        $this->db->executeStatement("UPDATE files SET path = 'zz-test-b/note-old.txt' WHERE id = ?", [$id]);
        $restored = $this->query(Caller::owner(), 'mutation($id: ID!) { restoreFile(id: $id) { file { deletedAt } userErrors { code } } }', ['id' => $id]);
        self::assertSame([], $restored['data']['restoreFile']['userErrors']);
        self::assertNull($restored['data']['restoreFile']['file']['deletedAt']);

        $wrong = $this->query(Caller::service('wornways'), 'mutation($id: ID!) { deleteFile(id: $id) { userErrors { code } } }', ['id' => $id]);
        self::assertSame([['code' => 'FORBIDDEN']], $wrong['data']['deleteFile']['userErrors']);
    }

    public function testFederationWithoutATokenGivesOnlyTheSchema(): void
    {
        $sdl = $this->query(null, '{ _service { sdl } }')['data']['_service']['sdl'];
        self::assertStringContainsString('type File @key(fields: "id")', $sdl);
        self::assertSame('Unauthenticated: no valid identity token.', $this->query(null, '{ folders { name } }')['errors'][0]['message']);
    }

    public function testAFileAsAnEntityForOtherServicesTypes(): void
    {
        $id = $this->put(Caller::service('wornways'), 'wornways/videos/v.mp4', 'video');
        $query = 'query($r: [_Any!]!) { _entities(representations: $r) { ... on File { path size } } }';
        $result = $this->query(Caller::owner(), $query, ['r' => [['__typename' => 'File', 'id' => $id]]]);
        self::assertSame([['path' => 'wornways/videos/v.mp4', 'size' => 5.0]], $result['data']['_entities']);
    }

    public function testTheDriveConnectionIsTheOwnersOnly(): void
    {
        $status = $this->query(Caller::owner(), '{ drive { storage connected account } }');
        self::assertSame(['storage' => 'local-disk', 'connected' => false, 'account' => null], $status['data']['drive']);
        self::assertSame('Only the owner sees the Drive connection.', $this->query(Caller::service('wornways'), '{ drive { connected } }')['errors'][0]['message']);
        $refused = $this->query(Caller::service('wornways'), 'mutation { connectGoogleDrive(code: "c", redirectUri: "r", codeVerifier: "v") { userErrors { code } } }');
        self::assertSame([['code' => 'FORBIDDEN']], $refused['data']['connectGoogleDrive']['userErrors']);
    }

    public function testOnTheLocalDiskTheScanFindsNothingAndOnlyTheOwnerScans(): void
    {
        $result = $this->query(Caller::owner(), 'mutation { scanDrive { added { id } moved removed restored skipped userErrors { code } } }');
        self::assertSame(['added' => [], 'moved' => 0, 'removed' => 0, 'restored' => 0, 'skipped' => 0, 'userErrors' => []], $result['data']['scanDrive']);
        $denied = $this->query(Caller::service('wornways'), 'mutation { scanDrive { added { id } userErrors { code } } }');
        self::assertSame('FORBIDDEN', $denied['data']['scanDrive']['userErrors'][0]['code']);
    }

    public function testDeletingADirectoryOnTheLocalDisk(): void
    {
        $id = $this->put(Caller::owner(), 'zz-dir/sub/one.txt', 'one');
        $result = $this->query(Caller::owner(), 'mutation { deleteDirectory(path: "zz-dir/sub") { path userErrors { code } } }');
        self::assertSame(['path' => 'zz-dir/sub', 'userErrors' => []], $result['data']['deleteDirectory']);
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
        $missing = $this->query(Caller::owner(), 'mutation { deleteDirectory(path: "zz-dir/sub") { path userErrors { code } } }');
        self::assertSame('NOT_FOUND', $missing['data']['deleteDirectory']['userErrors'][0]['code']);
    }

    public function testAnEmptyFolderIsListedAndCanBeBrowsed(): void
    {
        $created = $this->query(Caller::owner(), 'mutation { createDirectory(path: "zz-empty/2026") { directory { path name folder } userErrors { code } } }');
        self::assertSame(['directory' => ['path' => 'zz-empty/2026', 'name' => '2026', 'folder' => 'zz-empty'], 'userErrors' => []], $created['data']['createDirectory']);
        $again = $this->query(Caller::owner(), 'mutation { createDirectory(path: "zz-empty/2026") { directory { path } userErrors { code } } }');
        self::assertSame(['directory' => ['path' => 'zz-empty/2026'], 'userErrors' => []], $again['data']['createDirectory'], 'existing already is fine');

        $folders = $this->query(Caller::owner(), '{ folders { name fileCount size } }')['data']['folders'];
        self::assertContains(['name' => 'zz-empty', 'fileCount' => 0, 'size' => 0.0], $folders);

        $browsed = $this->query(Caller::owner(), '{ directory(path: "zz-empty") { path name directories { path name } files { totalCount nodes { path } } } }');
        self::assertSame([
            'path' => 'zz-empty', 'name' => 'zz-empty',
            'directories' => [['path' => 'zz-empty/2026', 'name' => '2026']],
            'files' => ['totalCount' => 0, 'nodes' => []],
        ], $browsed['data']['directory']);
        self::assertNull($this->query(Caller::owner(), '{ directory(path: "zz-empty/missing") { path } }')['data']['directory']);
    }

    public function testBrowsingShowsDirectSubdirectoriesThenFilesByNamePaged(): void
    {
        $this->put(Caller::owner(), 'zz-browse/b.txt', 'b');
        $this->put(Caller::owner(), 'zz-browse/a.txt', 'a');
        $this->put(Caller::owner(), 'zz-browse/photos/deep/c.txt', 'c');
        $this->query(Caller::owner(), 'mutation { createDirectory(path: "zz-browse/empty") { userErrors { code } } }');

        $page = $this->query(Caller::owner(), '{ directory(path: "zz-browse") { directories { path } files(first: 1) { totalCount nodes { name } pageInfo { hasNextPage endCursor } } } }')['data']['directory'];
        self::assertSame([['path' => 'zz-browse/empty'], ['path' => 'zz-browse/photos']], $page['directories']);
        self::assertSame(2, $page['files']['totalCount']);
        self::assertSame([['name' => 'a.txt']], $page['files']['nodes']);
        self::assertTrue($page['files']['pageInfo']['hasNextPage']);

        $next = $this->query(Caller::owner(), 'query($after: String) { directory(path: "zz-browse") { files(first: 1, after: $after) { nodes { name } pageInfo { hasNextPage } } } }', ['after' => $page['files']['pageInfo']['endCursor']]);
        self::assertSame(['nodes' => [['name' => 'b.txt']], 'pageInfo' => ['hasNextPage' => false]], $next['data']['directory']['files']);

        $photos = $this->query(Caller::owner(), '{ directory(path: "zz-browse/photos") { directories { name } files { totalCount } } }')['data']['directory'];
        self::assertSame(['directories' => [['name' => 'deep']], 'files' => ['totalCount' => 0]], $photos, 'a directory that only has files further down');
    }

    public function testDirectoriesFollowTheAccessRules(): void
    {
        $this->query(Caller::owner(), 'mutation { createDirectory(path: "zz-private/x") { userErrors { code } } }');
        self::assertNull($this->query(Caller::service('wornways'), '{ directory(path: "zz-private") { path } }')['data']['directory']);
        self::assertNotContains('zz-private', array_column($this->query(Caller::service('wornways'), '{ folders { name } }')['data']['folders'], 'name'));

        $refused = $this->query(Caller::service('wornways'), 'mutation { createDirectory(path: "zz-private/y") { directory { path } userErrors { code } } }');
        self::assertSame(['directory' => null, 'userErrors' => [['code' => 'FORBIDDEN']]], $refused['data']['createDirectory']);

        $own = $this->query(Caller::service('wornways'), 'mutation { createDirectory(path: "wornways/zz-new") { directory { path } userErrors { code } } }');
        self::assertSame([], $own['data']['createDirectory']['userErrors']);
        self::assertNotNull($this->query(Caller::service('wornways'), '{ directory(path: "wornways/zz-new") { path } }')['data']['directory']);
    }

    public function testADirectoryWhereAFileIsIsRefused(): void
    {
        $this->put(Caller::owner(), 'zz-clash/file', 'x');
        $refused = $this->query(Caller::owner(), 'mutation { createDirectory(path: "zz-clash/file") { directory { path } userErrors { code path } } }');
        self::assertSame(['directory' => null, 'userErrors' => [['code' => 'CONFLICT', 'path' => ['path']]]], $refused['data']['createDirectory']);
        $invalid = $this->query(Caller::owner(), 'mutation { createDirectory(path: "../x") { userErrors { code } } }');
        self::assertSame('INVALID_PATH', $invalid['data']['createDirectory']['userErrors'][0]['code']);
    }
}

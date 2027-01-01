# AGENTS.md

files is a **platform service** of personal-hub (`tkotosz/personal-hub`; its
`docs/architecture.md`, "Platform services"): the contract guarantees it to every service, and
the platform runs it. It is the
service for files: the bytes in the owner's
Google Drive (or on a local disk, the local stand-in), the list of them in its own database.
Services store and read files through its HTTP API; the owner through the gateways (GraphQL)
and the file route on the admin address. personal-hub's `contract/files.md` is the contract
(identity tokens, paths, access by label, the HTTP API, GraphQL, events); its
`docs/architecture.md` the rest of the service contract.

## Commands

- `make test` — PHPUnit against a PostgreSQL of its own (Compose project
  `personal-hub-files-dev`, no platform needed). Tests use the database in transactions that
  are rolled back, and the local-disk storage.
- `make lint` — PHPStan.
- `make test-drive` — the Google Drive adapter against the real Drive, with
  `DRIVE_TEST_ACCESS_TOKEN` in the environment (an access token with full Drive access, scope
  `drive`; it lives an hour). It
  works in a folder `personal-hub-test-k` of its own, never anywhere else, and deletes it at the
  end.
- `make serve` — the service on http://127.0.0.1:58100 (local-disk storage), for trying the HTTP
  API or for another repository's tests; tokens come from `SERVICE_TOKEN_SECRET` in
  `compose.dev.yaml` (personal-hub's `bin/service-token` with that secret makes them).
  `make serve-down` stops it and drops its data.

**This repository builds a Docker image and knows nothing of where or how it runs.** What the image accepts is
in the README ("The image"): keep it in step with the code. Which version runs, with which settings,
containers, labels and volumes, is decided in personal-hub (`services/files.yaml`), and so is running this
checkout on the local hub (there: `make dev service=files`).

**A release** is a GitHub release `vX.Y.Z` on `main` (`gh release create v1.2.3 --generate-notes`): it runs the
checks and publishes `tkotosz/personal-hub-files:X.Y.Z`, once; the tag is the only version. Its notes say
when a release needs a new setting, container or event label, which then changes in personal-hub with the version.

The files screens are in the admin app (`personal-hub-admin`; services have no UI); its tools for
Claude are `mcp-tools/admin.graphql`, served at `GET /mcp-tools/admin.graphql`
(personal-hub's `contract/mcp-tools.md`).

## Layout

- `src/Access/`: callers from identity tokens (`CallerTokens`), folder grants (`AccessRules`,
  from the platform's `var/access/files.json`).
- `src/Files/`: paths, the write side (`Files`), the read side (`FileRecords`), the purge.
- `src/Storage/`: the storage port and its adapters: `LocalDiskStorage`, `GoogleDrive/` (plain
  HTTP calls to the Drive API, full access, scope `drive`; the database keeps path → Drive id;
  also the `StorageTree` the scan walks), `ReadCache` (Drive content on the cache volume, by
  sha256; a file without one is read from Drive each time; README, "The read cache"), `FileLock`.
- `src/Scan/`: the hourly scan of the hub's Drive folder on the worker (scheduler `drive`).
- `src/Http/`: the HTTP API (`FilesController`), one-use uploads (`UploadsController`), GraphQL,
  health and metrics.
- `src/Uploads/`: upload grants (one-use URLs into `inbox/`, only the token's sha256 kept) and their purge.
- `schema/admin.graphql`: the admin subgraph (no public one).
- `mcp-tools/admin.graphql`: its tools for Claude (`McpToolsController` serves it).
- `compose.dev.yaml`: the standalone checks.

## Rules that are easy to break

- Every request names its caller with an identity token; the owner's comes only from the
  platform (login-check, the gateways). `/health`, `/metrics` and `{ _service { sdl } }` need
  none.
- A service reaches its own folder and the folders its labels grant; the owner every folder.
- `PUT /uploads/<token>` is the one request without an identity token: the token is checked and
  used up before the body is read, and the file is the owner's, in `inbox/`, never replacing one.
- Bytes never go through GraphQL; uploads and downloads stream (nothing holds a whole file in
  memory).
- A range never waits for a whole file (except a range that is all of a file of up to 16 MB): one that is not in the read cache comes from Drive alone, and the
  file is fetched after the answer (`src/Http/FetchAfterAnswer.php`, the last `kernel.terminate` listener).
  It needs `fastcgi_finish_request` (FrankenPHP has it, the command line does not) and
  `ignore_user_abort(true)`: without it PHP ends the script when the caller closes the connection.
- Another process may remove a cached file at any moment: never `touch()` one (it would make an empty
  file under a sha256 name); `ReadCache::openCached` marks it as used through the open handle.
- The storage is written first, then the record and its event in one transaction.
- Every change is an event (`files.file.*`) in the outbox, in the same transaction.
- Configuration comes from environment variables only; secrets never go into git. Real
  personal files never go into tests or fixtures.
- The Drive token comes from personal-hub's connections service (`public/connections.yaml`,
  `DriveClient`; the owner connects Drive on the admin app's Connections screen): files keeps
  no token, only the account, the last error and the last scan (`drive_connection`). A token of
  another Google account forgets the cached folder ids (`DriveConnection::useAccount`).
- Pin exact image and package versions.
- Full Drive access, but **only inside the hub's root folder** (`personal-hub`): the service
  touches a Drive object only when it created it or a scan found it under the root
  (`drive_objects`, `drive_folders`); anything else is refused before any call to Drive
  (`OutsideHubFolder`, tested). The one look outside: finding the root folder by its name in My
  Drive (after a reconnect, or one the owner made).
- What the owner changes by hand in the hub's folder (files added, moved, renamed, trashed,
  deleted, moved out; folders made or deleted) is brought in by the scan (`Files::scan`): hourly
  on the worker, and `scanDrive`. `scanDrive(directory)` reads only one directory: it adds, moves and restores, and never
  deletes, as what is missing there may be in a folder it does not read. Directories (the `directories` table) are listed empty too
  (`folders`, `directory(path)`); `createDirectory` makes the Drive folder at once, and the scan
  drops a directory whose Drive folder is gone (unless a file is still recorded below it). A file moved out of the folder or deleted for good in Drive is deleted
  here and not restorable (`left_storage_at`; the purge leaves Drive alone for it).
- `folder_has_foreign_files` stays as a clear error for the rare folder Drive will not let the
  service trash (a file someone else owns in it). Tests for Drive behavior run against
  `tests/Support/FakeDrive.php`, whose answers follow the real Drive's.

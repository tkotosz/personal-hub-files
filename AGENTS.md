# AGENTS.md

files is a **platform service** of personal-hub (`tkotosz/personal-hub`; its
`docs/architecture.md`, "Platform services"): the contract guarantees it to every service, and
the platform runs it from a pinned image of this repository (no deploy of its own). It is the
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
- `make image` — builds the release image locally, `tkotosz/personal-hub-files:<VERSION>` (the
  Makefile's `VERSION`), as the image workflow publishes it: personal-hub's `compose.yaml` pins
  that tag, so a local platform needs it built (until it is on Docker Hub).
- `make dev` — with personal-hub running beside this repository (`../personal-hub`, or
  `PLATFORM_DIR`): builds this checkout as `tkotosz/personal-hub-files:dev` and runs it in the
  platform instead of the pinned image (`compose.platform-dev.yaml`), then composes the schemas;
  personal-hub's `make e2e` then checks it. `make dev-stop` goes back to the pinned image.
- **A release:** bump `VERSION`, commit, tag `v<VERSION>`, push: the image workflow publishes
  `tkotosz/personal-hub-files:<VERSION>`; then bump the pin in personal-hub's `compose.yaml`
  (Dependabot opens that pull request). How the platform runs files (environment, labels,
  volumes, its settings in `var/platform-services/files.env`) is in personal-hub.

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
  sha256).
- `src/Scan/`: the hourly scan of the hub's Drive folder on the worker (scheduler `drive`).
- `src/Http/`: the HTTP API (`FilesController`), one-use uploads (`UploadsController`), GraphQL,
  health and metrics.
- `src/Uploads/`: upload grants (one-use URLs into `inbox/`, only the token's sha256 kept) and their purge.
- `schema/admin.graphql`: the admin subgraph (no public one).
- `mcp-tools/admin.graphql`: its tools for Claude (`McpToolsController` serves it).
- `compose.dev.yaml`: the standalone checks; `compose.platform-dev.yaml`: `make dev`'s image swap.
  The platform's own definition (environment, labels, volumes) is in personal-hub's
  `compose.yaml`.

## Rules that are easy to break

- Every request names its caller with an identity token; the owner's comes only from the
  platform (login-check, the gateways). `/health`, `/metrics` and `{ _service { sdl } }` need
  none.
- A service reaches its own folder and the folders its labels grant; the owner every folder.
- `PUT /uploads/<token>` is the one request without an identity token: the token is checked and
  used up before the body is read, and the file is the owner's, in `inbox/`, never replacing one.
- Bytes never go through GraphQL; uploads and downloads stream (nothing holds a whole file in
  memory).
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
  on the worker, and `scanDrive`. Directories (the `directories` table) are listed empty too
  (`folders`, `directory(path)`); `createDirectory` makes the Drive folder at once, and the scan
  drops a directory whose Drive folder is gone (unless a file is still recorded below it). A file moved out of the folder or deleted for good in Drive is deleted
  here and not restorable (`left_storage_at`; the purge leaves Drive alone for it).
- `folder_has_foreign_files` stays as a clear error for the rare folder Drive will not let the
  service trash (a file someone else owns in it). Tests for Drive behavior run against
  `tests/Support/FakeDrive.php`, whose answers follow the real Drive's.

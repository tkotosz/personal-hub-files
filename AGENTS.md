# AGENTS.md

files is personal-hub's (`tkotosz/personal-hub`) service for files: the bytes in the owner's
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
  `DRIVE_TEST_CLIENT_ID`, `DRIVE_TEST_CLIENT_SECRET`, `DRIVE_TEST_REFRESH_TOKEN` in the
  environment (an OAuth client and a refresh token with full Drive access, scope `drive`). It
  works in a folder `personal-hub-test-k` of its own, never anywhere else, and deletes it at the
  end.
- `make serve` — the service on http://127.0.0.1:58100 (local-disk storage), for trying the HTTP
  API or for another repository's tests; tokens come from `SERVICE_TOKEN_SECRET` in
  `compose.dev.yaml` (personal-hub's `bin/service-token` with that secret makes them).
  `make serve-down` stops it and drops its data.
- With personal-hub running beside this repository (`../personal-hub`, or `PLATFORM_DIR`):
  `make up` creates `.env` (app secret, encryption key; database, broker user and
  `SERVICE_TOKEN_SECRET` through personal-hub's `bin/add-service files .env --checks-tokens`),
  builds, starts files on the platform's network, composes the gateways' schemas.
- `make deploy` — deploys the latest `main` commit to the server once GitHub Actions has pushed
  its image (needs personal-hub's `.env.production` and the deploy key).

The files screens are in personal-hub's admin app (services have no UI).

## Layout

- `src/Access/`: callers from identity tokens (`CallerTokens`), folder grants (`AccessRules`,
  from the platform's `var/access/files.json`).
- `src/Files/`: paths, the write side (`Files`), the read side (`FileRecords`), the purge.
- `src/Storage/`: the storage port and its adapters: `LocalDiskStorage`, `GoogleDrive/` (plain
  HTTP calls to the Drive API, full access, scope `drive`; the database keeps path → Drive id;
  also the `StorageTree` the scan walks), `ReadCache` (Drive content on the cache volume, by
  sha256).
- `src/Scan/`: the hourly scan of the hub's Drive folder on the worker (scheduler `drive`).
- `src/Http/`: the HTTP API (`FilesController`), GraphQL, health and metrics.
- `schema/admin.graphql`: the admin subgraph (no public one).
- `compose.yaml`: on the platform's network, with the subgraph, metrics and file route labels;
  `compose.dev.yaml`: the standalone checks.

## Rules that are easy to break

- Every request names its caller with an identity token; the owner's comes only from the
  platform (login-check, the gateways). `/health`, `/metrics` and `{ _service { sdl } }` need
  none.
- A service reaches its own folder and the folders its labels grant; the owner every folder.
- Bytes never go through GraphQL; uploads and downloads stream (nothing holds a whole file in
  memory).
- The storage is written first, then the record and its event in one transaction.
- Every change is an event (`files.file.*`) in the outbox, in the same transaction.
- Configuration comes from environment variables only; secrets never go into git. Real
  personal files never go into tests or fixtures.
- Pin exact image and package versions.
- Full Drive access, but **only inside the hub's root folder** (`personal-hub`): the service
  touches a Drive object only when it created it or a scan found it under the root
  (`drive_objects`, `drive_folders`); anything else is refused before any call to Drive
  (`OutsideHubFolder`, tested). The one look outside: finding the root folder by its name in My
  Drive (after a reconnect, or one the owner made).
- What the owner changes by hand in the hub's folder (files added, moved, renamed, trashed,
  deleted, moved out; folders made) is brought in by the scan (`Files::scan`): hourly on the
  worker, and `scanDrive`. A file moved out of the folder or deleted for good in Drive is deleted
  here and not restorable (`left_storage_at`; the purge leaves Drive alone for it).
- `folder_has_foreign_files` stays as a clear error for the rare folder Drive will not let the
  service trash (a file someone else owns in it). Tests for Drive behavior run against
  `tests/Support/FakeDrive.php`, whose answers follow the real Drive's.

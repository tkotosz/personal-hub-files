# personal-hub-files

The files service of [personal-hub](https://github.com/tkotosz/personal-hub): the platform's
files in the owner's Google Drive (full access, scope `drive`, but working only inside one
`personal-hub` folder; changes the owner makes there by hand are found by an hourly scan), with a
local-disk stand-in for development. Services store and read files through its HTTP API with
their identity tokens; the owner through GraphQL and the admin app. See personal-hub's
`contract/files.md`.

```sh
make test    # PHPUnit, standalone (its own PostgreSQL)
make lint    # PHPStan
make serve   # the HTTP API on http://127.0.0.1:58100 (local-disk storage)
```

## The image

`tkotosz/personal-hub-files:X.Y.Z`, published by the release `vX.Y.Z`. HTTP on port 8080: the internal files API, `/graphql/admin`, `/mcp-tools/admin.graphql`, `/uploads/<token>`, `/health`, `/metrics`.

| Setting | What it is |
|---|---|
| `DATABASE_URL` | PostgreSQL, `postgresql://user:password@host:5432/database` |
| `MESSAGE_BROKER_DSN` | RabbitMQ, naming the events exchange: `amqp://user:password@host:5672/%2f/events` |
| `SERVICE_TOKEN_SECRET` | What the callers' identity tokens are checked with |
| `SERVICE_TOKEN` | Its identity towards the hub's connections service |
| `CONNECTIONS_URL` | That service, default `http://connections:8080` |
| `MESSAGE_BROKER_HOST` | The broker's host name |
| `APP_SECRET` | Symfony's secret |
| `FILES_STORAGE` | Where the bytes are: `google-drive` or `local-disk` |
| `FILES_*` | The folders, the sizes allowed and the uploads' address: `config/services.yaml` |

| Command | When |
|---|---|
| (the image's own) | The HTTP server |
| `bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration` | Once before each new version starts, with `messenger:setup-transports events` and `… search` |
| `bin/console messenger:consume outbox search scheduler_default scheduler_drive` | Always running: sends the events, answers a search reindex, runs the scheduled jobs |

It writes to `/cache`, and to `/data/files` with `local-disk`.

## The read cache

With `google-drive`, content read or written is kept in `/cache/read`, named by its sha256, up to
`FILES_CACHE_MAX_BYTES` (default 10 GB, the least recently used goes first). Of a file that is not there:

- **A range** is answered at once from Drive, with only that range. After the answer was sent, the same
  thread of the server fetches the whole file, so the following ranges come from the disk. One such
  fetch runs at a time, and a file over a tenth of the cache is left out, so this never takes more than
  one thread, nor for long. A range that comes meanwhile is answered from Drive too.
- **A range that is all of the file** (`bytes=0-`, what a browser's player asks for first) is fetched into the
  cache and then sent when the file has at most 16 MB, so it comes from Drive once. If another is fetching it,
  it is answered from Drive. A larger file is answered at once like any range, so a video starts without
  waiting for all of it; the price is that it comes from Drive a second time, for the cache, after that answer.
- **The whole file** is fetched first, then sent. Whoever asks for it meanwhile waits up to 30 seconds
  for that copy, then reads from Drive.

A lock per sha256 (`flock` on `<sha256>.lock`, shared by the server and the worker through the volume) keeps
two from fetching the same file. It ends with its process; locks and `.part` files left behind by one that died are
removed by the next fetch or upload. Content that does not match its sha256 is never kept. A file without a
sha256 is read from Drive each time.

One range from Drive is one call to connections (the token) and two to Google: `about` (whose account the
token is of) and the bytes. There is no metadata call.

## Uploads from Claude

A file attached to a claude.ai chat reaches the hub without the admin app: the `files_upload_url`
tool (GraphQL `createUploadUrl`, owner only) makes a one-use URL, valid for 15 minutes, and Claude's
code sandbox sends the file there with `curl -T`. personal-hub routes `api.<domain>/uploads/` to
`PUT /uploads/<token>` (personal-hub `contract/files.md`, "Uploads"). The file lands in `inbox/`
(`inbox/<name>`, or `<name> (2)` and so on), and `files_move` (`moveFile`) files it away.
`FILES_UPLOAD_URL` is the public base of those URLs (empty: no uploads), `FILES_UPLOAD_MAX_SIZE`
their size limit (default 200 MB). The daily purge forgets grants 7 days after they expire.

## Search

Files are findable through the platform's search service (personal-hub `contract/search.md`): a
file created, replaced, moved or restored sends its search document
(`files.searchDocument.updated`: the file name as the title, its folders as the text,
`/browse?path=<folder>&file=<id>` as the link; `src/Files/SearchDocuments.php`), a deleted file
sends `files.searchDocument.deleted`. `search.reindex.requested` is taken from the `search`
transport (the `files` queue): every file not deleted is sent again, at most 200 a second, then
`files.searchReindex.completed`. `FILES_SEARCH_LEAVE_OUT` names the files search is not told about,
by patterns, comma separated (default none): of a name (`*.gpx,export-*`: recordings whose activity
is what a search should find), or with a slash of a whole path (`photos/originals/*`: everything below
that folder).

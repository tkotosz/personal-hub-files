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
make image   # the release image (tkotosz/personal-hub-files:<VERSION>) that personal-hub pins
make dev     # this checkout in a running personal-hub, instead of the pinned image
```

A platform service: personal-hub runs it from a pinned image (no deploy of its own). A release
is a `v<VERSION>` tag (the image workflow publishes the image), then a pin bump in personal-hub.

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
`files.searchReindex.completed`. personal-hub runs it once its `compose.yaml` pins a release with
this and its worker consumes `search` too (`messenger:consume outbox search …`, and
`messenger:setup-transports search` in `files-migrate`).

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

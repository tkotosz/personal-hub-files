# personal-hub-hello

The example service of [personal-hub](https://github.com/tkotosz/personal-hub): greetings
with drafts, publishing, soft delete and restore, as a headless GraphQL subgraph (Symfony on
FrankenPHP) that announces changes as CloudEvents through an outbox. It is the template for
real services.

## Run it locally

Needs personal-hub running beside this repository (`../personal-hub`, `make up` there).

```sh
make up      # database and broker user, build, start, compose the gateways' schemas
make test    # PHPUnit
make lint    # PHPStan
make e2e     # through the platform: create, publish, public query, events, one trace
```

The greetings screens are in personal-hub's admin app at https://admin.localhost.

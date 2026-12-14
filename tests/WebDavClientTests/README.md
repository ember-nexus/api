# WebDAV client tests

End-to-end tests with real WebDAV clients: curl, rclone (WebDAV backend), gio, kioclient and recorded requests replayed
with [Hurl](hurl/README.md). The tests arrange with the element and file API, act with the client and assert with the
element and file API. They work on the folder `webdav` of the anonymous user in the reference dataset, in new folders of
their own, so they can be repeated without reloading the dataset.

```bash
docker compose -p webdav-client-tests -f tests/WebDavClientTests/docker-compose.yml up -d --wait
docker compose -p webdav-client-tests -f tests/WebDavClientTests/docker-compose.yml exec api-dev \
  sh -c 'composer install && bin/test-end-to-end-prepare'
tests/WebDavClientTests/run.sh curl
```

The images `api:dev` and `api:prod` have to exist. In CI every client is one job of the matrix `test-webdav-clients`.

## Skipped tests

Most clients need `PROPFIND` for some operations, which the server does not implement yet
([#101](https://github.com/ember-nexus/api/issues/101)). Those tests are skipped as long as `OPTIONS` does not announce
the method:

| Client    | runs without `PROPFIND`                 | skipped                        |
| --------- | --------------------------------------- | ------------------------------ |
| curl      | everything                              | -                              |
| rclone    | nothing                                 | everything                     |
| gio       | `cat`, `info`, `copy` of `http://` URLs | everything which mounts `dav:` |
| kioclient | `cat`, download, upload, overwrite      | `remove`                       |

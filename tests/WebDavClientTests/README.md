# WebDAV client tests

End-to-end tests with real WebDAV clients: curl, rclone (WebDAV backend), gio, kioclient and recorded requests replayed
with [Hurl](hurl/README.md). Additionally the compliance suite [litmus](https://github.com/notroj/litmus) runs, see
[litmus/test.sh](litmus/test.sh) for the tests which are expected to fail. The tests arrange with the element and file API, act with the client and assert with the
element and file API. They work on the folder `webdav` of the anonymous user in the reference dataset, in new folders of
their own, so they can be repeated without reloading the dataset.

```bash
docker compose -p webdav-client-tests -f tests/WebDavClientTests/docker-compose.yml up -d --wait
docker compose -p webdav-client-tests -f tests/WebDavClientTests/docker-compose.yml exec api-dev \
  sh -c 'composer install && bin/test-end-to-end-prepare'
tests/WebDavClientTests/run.sh curl
```

The images `api:dev` and `api:prod` have to exist. In CI every client is one job of the matrix `test-webdav-clients`.

## Tested operations

| Client    | Operations                                                                                 |
| --------- | ------------------------------------------------------------------------------------------ |
| curl      | `GET`, `HEAD`, `PUT`, `DELETE`, `MKCOL`, `MOVE`, `COPY`, `PROPFIND` (depths), `PROPPATCH`, `LOCK`, `UNLOCK`, `OPTIONS` |
| rclone    | `cat`, `lsf`, `lsjson`, `copyto`, `mkdir`, `moveto`, server-side `copyto`, `deletefile`, `purge`, with a bearer token or basic authentication             |
| gio       | `cat`, `info`, `copy` of `http://` URLs; mounted `dav://`: `list`, `info`, `cat`, `copy`, `mkdir`, `move`, server-side `copy`, `remove` |
| kioclient | `ls`, `cat`, `copy` (also within the server), `move`, `remove`                                                            |
| litmus    | 0.18, built from source: the suites `basic`, `copymove`, `props`, `locks` and `http`, anonymously |

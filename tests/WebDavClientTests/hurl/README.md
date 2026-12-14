# Hurl suites

[Hurl](https://hurl.dev) files which replay the requests of WebDAV clients which can't run in CI, such as DAVx5,
Windows or Apple's clients. `generic/` holds hand written requests of the implemented methods; the folders of the
clients are filled with recordings.

## Variables

`api_url` (an instance with `ANONYMOUS_USER_READONLY=false`) and `tree_id` (the folder `webdav` of the anonymous user
in the reference dataset) are passed to every file. Recordings must not contain other hosts or ids.

## Recording a client

1. Start the stack of the client tests, see [`../README.md`](../README.md), and make `api` reachable for the device.
2. Put a recording proxy between the client and the API, e.g. `mitmweb --mode reverse:http://api --listen-port 8080`,
   and point the client at `http://<host>:8080/webdav/<tree_id>/`.
3. Use the client, one action per recording (open, copy, rename, delete, ...), so that a failing file names the action.
4. Export the flow as HAR and write it down as `<client>/<action>.hurl`: keep method, path and the headers the client
   sent (`User-Agent`, `Depth`, `If`, `Content-Type`, ...), replace host and ids by the variables, and assert the status
   and everything the client depends on in the response.
5. Make every file independent: create what it needs with the element API first, in a folder with a unique name
   (`{{newUuid}}`), as in `generic/put.hurl`.

Recorded headers can contain credentials; remove `Authorization` and cookies before committing.

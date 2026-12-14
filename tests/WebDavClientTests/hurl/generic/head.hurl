# HEAD answers like GET, without a body
HEAD {{api_url}}/webdav/{{tree_id}}/head/hello.txt
HTTP 200
[Captures]
etag: header "ETag"
[Asserts]
header "Content-Length" == "29"
header "Last-Modified" exists
bytes count == 0

GET {{api_url}}/webdav/{{tree_id}}/head/hello.txt
If-None-Match: {{etag}}
HTTP 304

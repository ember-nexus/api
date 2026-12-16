# COPY creates new elements; arrange and assert with the element API
POST {{api_url}}/{{tree_id}}
{"type": "Folder", "data": {"name": "client-test-hurl-copy-{{newUuid}}"}}
HTTP 201
[Captures]
folder_id: header "Location" regex "/([^/]+)$"

MKCOL {{api_url}}/webdav/{{folder_id}}/source/
HTTP 201

MKCOL {{api_url}}/webdav/{{folder_id}}/source/child/
HTTP 201

COPY {{api_url}}/webdav/{{folder_id}}/source/
Destination: {{api_url}}/webdav/{{folder_id}}/copy/
HTTP 201
[Asserts]
header "Location" == "/webdav/{{folder_id}}/copy/"

# the destination exists
COPY {{api_url}}/webdav/{{folder_id}}/source/
Destination: /webdav/{{folder_id}}/copy/
Overwrite: F
HTTP 412

GET {{api_url}}/{{folder_id}}/children
HTTP 200
[Asserts]
jsonpath "$.nodes" count == 2

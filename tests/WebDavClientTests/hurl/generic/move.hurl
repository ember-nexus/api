# MOVE renames and moves a file; arrange and assert with the element API
POST {{api_url}}/{{tree_id}}
{"type": "Folder", "data": {"name": "client-test-hurl-move-{{newUuid}}"}}
HTTP 201
[Captures]
folder_id: header "Location" regex "/([^/]+)$"

MKCOL {{api_url}}/webdav/{{folder_id}}/source/
HTTP 201

MKCOL {{api_url}}/webdav/{{folder_id}}/target/
HTTP 201

MOVE {{api_url}}/webdav/{{folder_id}}/source/
Destination: {{api_url}}/webdav/{{folder_id}}/target/moved/
HTTP 201
[Asserts]
header "Location" == "/webdav/{{folder_id}}/target/moved/"

# the destination exists
MKCOL {{api_url}}/webdav/{{folder_id}}/other/
HTTP 201

MOVE {{api_url}}/webdav/{{folder_id}}/other/
Destination: /webdav/{{folder_id}}/target/
Overwrite: F
HTTP 412

GET {{api_url}}/{{folder_id}}/children
HTTP 200
[Asserts]
jsonpath "$.nodes" count == 2

# MKCOL creates a folder; arrange and assert with the element API
POST {{api_url}}/{{tree_id}}
{"type": "Folder", "data": {"name": "client-test-hurl-mkcol-{{newUuid}}"}}
HTTP 201
[Captures]
folder_id: header "Location" regex "/([^/]+)$"

MKCOL {{api_url}}/webdav/{{folder_id}}/hurl/
HTTP 201
[Asserts]
header "Location" == "/webdav/{{folder_id}}/hurl/"

# the folder exists now
MKCOL {{api_url}}/webdav/{{folder_id}}/hurl/
HTTP 405

# a missing parent is not created
MKCOL {{api_url}}/webdav/{{folder_id}}/missing/hurl/
HTTP 409

# a body is not supported
MKCOL {{api_url}}/webdav/{{folder_id}}/with-body/
Content-Type: application/xml
```
<D:mkcol xmlns:D="DAV:"/>
```
HTTP 415

GET {{api_url}}/{{folder_id}}/children
HTTP 200
[Asserts]
jsonpath "$.nodes" count == 1
jsonpath "$.nodes[0].type" == "Folder"
jsonpath "$.nodes[0].data.name" == "hurl"

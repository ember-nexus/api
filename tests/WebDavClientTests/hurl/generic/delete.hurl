# DELETE of a file and of a folder; arrange and assert with the element API
POST {{api_url}}/{{tree_id}}
{"type": "Folder", "data": {"name": "client-test-hurl-delete-{{newUuid}}"}}
HTTP 201
[Captures]
folder_id: header "Location" regex "/([^/]+)$"

PUT {{api_url}}/webdav/{{folder_id}}/hurl.txt
```
x
```
HTTP 201

GET {{api_url}}/{{folder_id}}/children
HTTP 200
[Captures]
file_id: jsonpath "$.nodes[0].id"

DELETE {{api_url}}/webdav/{{folder_id}}/hurl.txt
HTTP 204

GET {{api_url}}/{{file_id}}
HTTP 404

# the root of a path can't be deleted; as the client is anonymous, the refusal is a 401 which asks for credentials
DELETE {{api_url}}/webdav/{{folder_id}}/
HTTP 401

# a name which does not exist
DELETE {{api_url}}/webdav/{{tree_id}}/{{newUuid}}
HTTP 404

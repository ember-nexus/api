# PUT creates and replaces a file; arrange and assert with the element and file API
POST {{api_url}}/{{tree_id}}
{"type": "Folder", "data": {"name": "client-test-hurl-put-{{newUuid}}"}}
HTTP 201
[Captures]
folder_id: header "Location" regex "/([^/]+)$"

PUT {{api_url}}/webdav/{{folder_id}}/hurl.txt
```
first
```
HTTP 201

PUT {{api_url}}/webdav/{{folder_id}}/hurl.txt
```
second
```
HTTP 204

PUT {{api_url}}/webdav/{{folder_id}}/missing/hurl.txt
```
x
```
HTTP 409

GET {{api_url}}/{{folder_id}}/children
HTTP 200
[Captures]
file_id: jsonpath "$.nodes[0].id"
[Asserts]
jsonpath "$.nodes" count == 1
jsonpath "$.nodes[0].type" == "File"
jsonpath "$.nodes[0].data.name" == "hurl.txt"

GET {{api_url}}/{{file_id}}/file
HTTP 200
[Asserts]
body == "second\n"

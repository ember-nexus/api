# GET of explicit and implicit files and of a collection, on the tree of the anonymous user
GET {{api_url}}/webdav/{{tree_id}}/get/hello.txt
HTTP 200
[Asserts]
header "Content-Type" startsWith "text/plain"
header "Content-Length" == "29"
header "ETag" exists
header "Last-Modified" exists
body == "Hello from an explicit file.\n"

GET {{api_url}}/webdav/{{tree_id}}/get/implicit.txt
HTTP 200
[Asserts]
body == "Hello from an implicit file.\n"

GET {{api_url}}/webdav/{{tree_id}}/get/
HTTP 405
[Asserts]
header "Allow" == "DELETE, OPTIONS"

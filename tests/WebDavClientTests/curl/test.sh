#!/bin/bash
. "$(dirname "$0")/../lib.sh"
create_sandbox curl

dav() {
    curl --silent --show-error --fail --max-time 30 "$@"
}

test_get_explicit_and_implicit_files() {
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$TREE_ID/get/hello.txt")"
    assert_eq "Hello from an implicit file." "$(dav "$API_URL/webdav/$TREE_ID/get/implicit.txt")"
    assert_eq "Child of an implicit folder." "$(dav "$API_URL/webdav/$TREE_ID/get/implicit-folder/child.txt")"
    assert_eq "Grüße!" "$(dav "$API_URL/webdav/$TREE_ID/get/Gr%C3%BC%C3%9Fe%20%26%20Co%20100%25%20%231.txt")"
}

test_get_with_token() {
    assert_eq "Hello from an explicit file." "$(dav --oauth2-bearer "$READ_TOKEN" "$API_URL/webdav/$READ_ROOT_ID/hello.txt")"
}

test_head() {
    local headers
    headers=$(dav --head "$API_URL/webdav/$TREE_ID/head/hello.txt" | tr -d '\r')
    for header in Content-Type Content-Length ETag Last-Modified; do
        grep -qi "^$header: ." <<<"$headers" || fail "HEAD without $header"
    done
}

test_get_collection() {
    assert_eq 405 "$(api_status "/webdav/$TREE_ID/get/")"
}

test_download_resumes() {
    printf 'Hello' >"$WORK_DIR/resume.txt"
    dav --continue-at - --output "$WORK_DIR/resume.txt" "$API_URL/webdav/$TREE_ID/get/hello.txt"
    assert_eq "Hello from an explicit file." "$(cat "$WORK_DIR/resume.txt")"
}

test_upload_creates_and_replaces() {
    local id
    echo "first" >"$WORK_DIR/upload file.txt"
    dav --upload-file "$WORK_DIR/upload file.txt" "$SANDBOX_URL/upload%20file.txt"
    id=$(api_child_by_name "$SANDBOX_ID" "upload file.txt")
    assert_eq "first" "$(api_content "$id")"

    echo "second" >"$WORK_DIR/upload file.txt"
    assert_eq 204 "$(dav --upload-file "$WORK_DIR/upload file.txt" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/upload%20file.txt")"
    assert_eq "second" "$(api_content "$id")"
}

# chunked transfer encoding, i.e. without Content-Length
test_upload_from_stdin() {
    printf 'streamed' | dav --upload-file - "$SANDBOX_URL/stream.txt"
    assert_eq "streamed" "$(api_content "$(api_child_by_name "$SANDBOX_ID" stream.txt)")"
}

test_upload_without_parent() {
    assert_eq 409 "$(api --output /dev/null --write-out '%{http_code}' --upload-file /etc/hostname "$SANDBOX_URL/missing/file.txt")"
}

test_delete_file() {
    local id
    id=$(api_create_file "$SANDBOX_ID" delete.txt x)
    dav --request DELETE "$SANDBOX_URL/delete.txt"
    assert_eq 404 "$(api_status "/$id")"
}

test_delete_implicit_file_keeps_the_element() {
    local id
    id=$(api_create_file "$SANDBOX_ID" delete-implicit.txt x Data)
    dav --request DELETE "$SANDBOX_URL/delete-implicit.txt"
    assert_eq 200 "$(api_status "/$id")"
    assert_eq 404 "$(api_status "/$id/file")"
}

test_delete_folder_with_content() {
    local folder file
    folder=$(api_create "$SANDBOX_ID" Folder delete-folder)
    file=$(api_create_file "$folder" nested.txt x)
    keep_visible "$file"
    dav --request DELETE "$SANDBOX_URL/delete-folder/"
    assert_eq 404 "$(api_status "/$folder")"
    # the content is deleted asynchronously
    wait_for_status "/$file" 404
}

it "GET of explicit and implicit files" test_get_explicit_and_implicit_files
it "GET with a bearer token" test_get_with_token
it "HEAD" test_head
it "GET of a collection" test_get_collection
it "resumed download" test_download_resumes
it "PUT creates and replaces a file" test_upload_creates_and_replaces
it "PUT with chunked transfer encoding" test_upload_from_stdin
it "PUT without parent" test_upload_without_parent
it "DELETE of a file" test_delete_file
it "DELETE of an implicit file" test_delete_implicit_file_keeps_the_element
it "DELETE of a folder with content" test_delete_folder_with_content
finish

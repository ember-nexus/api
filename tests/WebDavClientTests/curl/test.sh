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

test_get_with_basic_authentication() {
    assert_eq "Hello from an explicit file." "$(dav --user "webdav:$READ_TOKEN" "$API_URL/webdav/$READ_ROOT_ID/hello.txt")"
    # without credentials the server challenges, a client which waits for it (--anyauth) sends them afterwards
    assert_eq "401" "$(api_status "/webdav/$READ_ROOT_ID/hello.txt")"
    assert_eq "Hello from an explicit file." "$(dav --anyauth --user "webdav:$READ_TOKEN" "$API_URL/webdav/$READ_ROOT_ID/hello.txt")"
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

test_mkcol_creates_a_folder() {
    local id
    assert_eq 201 "$(dav --request MKCOL --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/new%20folder/")"
    id=$(api_child_by_name "$SANDBOX_ID" "new folder")
    assert_eq Folder "$(api --fail "$API_URL/$id" | jq -r '.type')"
    # a second MKCOL, with and without trailing slash
    assert_eq 405 "$(dav --request MKCOL --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/new%20folder")"
    assert_eq 405 "$(dav --request MKCOL --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/new%20folder/")"
    # the new folder is a collection
    assert_eq 201 "$(dav --upload-file /etc/hostname --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/new%20folder/file.txt")"
}

test_mkcol_without_parent() {
    assert_eq 409 "$(dav --request MKCOL --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/missing/folder/")"
}

test_mkcol_with_body() {
    assert_eq 415 "$(dav --request MKCOL --data '<D:mkcol xmlns:D="DAV:"/>' --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/with-body/")"
}

test_move_renames_and_moves() {
    local id folder
    id=$(api_create_file "$SANDBOX_ID" move.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder move-target)
    assert_eq 201 "$(dav --request MOVE --header "Destination: $SANDBOX_URL/renamed.txt" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/move.txt")"
    assert_eq 201 "$(dav --request MOVE --header "Destination: $SANDBOX_URL/move-target/renamed.txt" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/renamed.txt")"
    assert_eq "$id" "$(api_child_by_name "$folder" renamed.txt)"
    assert_eq x "$(api_content "$id")"
}

test_copy() {
    local id folder copy
    id=$(api_create_file "$SANDBOX_ID" copy.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder copy-target)
    assert_eq 201 "$(dav --request COPY --header "Destination: $SANDBOX_URL/copy-target/copied.txt" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/copy.txt")"
    copy=$(api_child_by_name "$folder" copied.txt)
    assert_eq x "$(api_content "$copy")"
    assert_eq x "$(api_content "$id")"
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

propfind() {
    dav --request PROPFIND --header "Depth: $1" "${@:3}" "$2"
}

test_propfind_lists_children() {
    local body
    api_create_file "$SANDBOX_ID" listed.txt "12345" >/dev/null
    api_create "$SANDBOX_ID" Folder listed-folder >/dev/null
    body=$(propfind 1 "$SANDBOX_URL/")
    grep -q "<D:href>/webdav/$SANDBOX_ID/listed.txt</D:href>" <<<"$body" || fail "the file is not listed"
    grep -q "<D:href>/webdav/$SANDBOX_ID/listed-folder/</D:href>" <<<"$body" || fail "the folder is not listed"
    grep -q '<D:getcontentlength>5</D:getcontentlength>' <<<"$body" || fail "the size is not listed"
}

test_propfind_depth_zero_and_missing_depth() {
    local body
    body=$(propfind 0 "$SANDBOX_URL/")
    assert_eq 1 "$(grep -o '<D:response>' <<<"$body" | wc -l)"
    # a missing Depth header means infinity, which is refused with 403 (propfind-finite-depth), no matter who asks
    assert_eq 403 "$(api --output /dev/null --write-out '%{http_code}' --request PROPFIND "$SANDBOX_URL/")"
}

test_proppatch_changes_nothing() {
    local id body
    id=$(api_create_file "$SANDBOX_ID" patched.txt "12345")
    body=$(dav --request PROPPATCH --header 'Content-Type: application/xml' \
        --data '<D:propertyupdate xmlns:D="DAV:" xmlns:Z="urn:example"><D:set><D:prop><D:getlastmodified>Mon, 14 Dec 2026 10:00:00 GMT</D:getlastmodified><Z:color>blue</Z:color></D:prop></D:set></D:propertyupdate>' \
        "$SANDBOX_URL/patched.txt")
    grep -q 'cannot-modify-protected-property' <<<"$body" || fail "the protected property is not reported"
    grep -q '403 Forbidden' <<<"$body" || fail "the property is not refused"
    assert_eq 200 "$(api_status "/$id")"
}

test_lock_protects_a_file_until_unlock() {
    local id headers token
    id=$(api_create_file "$SANDBOX_ID" locked.txt "before")
    headers=$(dav --request LOCK --header 'Content-Type: application/xml' --header 'Timeout: Second-60' --dump-header - --output /dev/null \
        --data '<D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner>curl</D:owner></D:lockinfo>' \
        "$SANDBOX_URL/locked.txt" | tr -d '\r')
    token=$(sed -n 's/^[Ll]ock-[Tt]oken: <\(.*\)>$/\1/p' <<<"$headers")
    [ -n "$token" ] || fail "LOCK without Lock-Token"

    echo "after" >"$WORK_DIR/locked.txt"
    assert_eq 423 "$(api --output /dev/null --write-out '%{http_code}' --upload-file "$WORK_DIR/locked.txt" "$SANDBOX_URL/locked.txt")"
    assert_eq "before" "$(api_content "$id")"
    assert_eq 204 "$(dav --upload-file "$WORK_DIR/locked.txt" --header "If: (<$token>)" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/locked.txt")"
    assert_eq "after" "$(api_content "$id")"
    propfind 0 "$SANDBOX_URL/locked.txt" | grep -q "$token" || fail "the lock is not listed by PROPFIND"

    assert_eq 204 "$(dav --request UNLOCK --header "Lock-Token: <$token>" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/locked.txt")"
    assert_eq 204 "$(dav --upload-file "$WORK_DIR/locked.txt" --output /dev/null --write-out '%{http_code}' "$SANDBOX_URL/locked.txt")"
}

test_options_announces_webdav() {
    local headers
    headers=$(dav --request OPTIONS --dump-header - --output /dev/null "$SANDBOX_URL/" | tr -d '\r')
    grep -qi '^dav: 1' <<<"$headers" || fail "OPTIONS without DAV header"
    grep -i '^allow:' <<<"$headers" | grep -q PROPFIND || fail "OPTIONS without PROPFIND"
    grep -i '^allow:' <<<"$headers" | grep -q PROPPATCH || fail "OPTIONS without PROPPATCH"
    grep -i '^allow:' <<<"$headers" | grep -q MKCOL || fail "OPTIONS without MKCOL"
    grep -i '^allow:' <<<"$headers" | grep -q MOVE || fail "OPTIONS without MOVE"
    grep -i '^allow:' <<<"$headers" | grep -q COPY || fail "OPTIONS without COPY"
    grep -qi '^dav: 1, 2' <<<"$headers" || fail "OPTIONS without locking (class 2)"
    grep -i '^allow:' <<<"$headers" | grep -q UNLOCK || fail "OPTIONS without UNLOCK"
}

it "GET of explicit and implicit files" test_get_explicit_and_implicit_files
it "GET with a bearer token" test_get_with_token
it "GET with basic authentication" test_get_with_basic_authentication
it "PROPFIND lists children" test_propfind_lists_children
it "PROPFIND needs a finite depth" test_propfind_depth_zero_and_missing_depth
it "PROPPATCH changes nothing" test_proppatch_changes_nothing
it "OPTIONS announces WebDAV" test_options_announces_webdav
it "LOCK protects a file until UNLOCK" test_lock_protects_a_file_until_unlock
it "HEAD" test_head
it "GET of a collection" test_get_collection
it "resumed download" test_download_resumes
it "PUT creates and replaces a file" test_upload_creates_and_replaces
it "PUT with chunked transfer encoding" test_upload_from_stdin
it "PUT without parent" test_upload_without_parent
it "MKCOL creates a folder" test_mkcol_creates_a_folder
it "MKCOL without parent" test_mkcol_without_parent
it "MKCOL with a body" test_mkcol_with_body
it "MOVE renames and moves" test_move_renames_and_moves
it "COPY of a file" test_copy
it "DELETE of a file" test_delete_file
it "DELETE of an implicit file" test_delete_implicit_file_keeps_the_element
it "DELETE of a folder with content" test_delete_folder_with_content
finish

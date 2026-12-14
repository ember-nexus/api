#!/bin/bash
. "$(dirname "$0")/../lib.sh"
create_sandbox rclone

export RCLONE_CONFIG=/dev/null RCLONE_WEBDAV_VENDOR=other

# rclone with the WebDAV tree below <url> as remote `:webdav:`
dav() {
    local url="$1"
    shift
    rclone --retries 1 --low-level-retries 1 --contimeout 10s --timeout 30s --webdav-url "$url" "$@"
}

test_cat() {
    needs_propfind
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$TREE_ID/" cat :webdav:get/hello.txt)"
    assert_eq "Hello from an implicit file." "$(dav "$API_URL/webdav/$TREE_ID/" cat :webdav:get/implicit.txt)"
}

test_cat_with_token() {
    needs_propfind
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$READ_ROOT_ID/" --webdav-bearer-token "$READ_TOKEN" cat :webdav:hello.txt)"
}

test_upload_creates_and_replaces() {
    local id
    needs_propfind
    echo "first" >"$WORK_DIR/rclone.txt"
    dav "$SANDBOX_URL/" copyto "$WORK_DIR/rclone.txt" :webdav:rclone.txt
    id=$(api_child_by_name "$SANDBOX_ID" rclone.txt)
    assert_eq "first" "$(api_content "$id")"

    echo "second, longer" >"$WORK_DIR/rclone.txt"
    dav "$SANDBOX_URL/" copyto "$WORK_DIR/rclone.txt" :webdav:rclone.txt
    assert_eq "second, longer" "$(api_content "$id")"
}

test_delete_file() {
    local id
    needs_propfind
    id=$(api_create_file "$SANDBOX_ID" delete.txt x)
    dav "$SANDBOX_URL/" deletefile :webdav:delete.txt
    assert_eq 404 "$(api_status "/$id")"
}

test_delete_folder_with_content() {
    local folder file
    needs_propfind
    folder=$(api_create "$SANDBOX_ID" Folder delete-folder)
    file=$(api_create_file "$folder" nested.txt x)
    keep_visible "$file"
    dav "$SANDBOX_URL/" purge :webdav:delete-folder
    assert_eq 404 "$(api_status "/$folder")"
    wait_for_status "/$file" 404
}

it "cat of explicit and implicit files" test_cat
it "cat with a bearer token" test_cat_with_token
it "copyto creates and replaces a file" test_upload_creates_and_replaces
it "deletefile" test_delete_file
it "purge of a folder" test_delete_folder_with_content
finish

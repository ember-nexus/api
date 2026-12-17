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
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$TREE_ID/" cat :webdav:get/hello.txt)"
    assert_eq "Hello from an implicit file." "$(dav "$API_URL/webdav/$TREE_ID/" cat :webdav:get/implicit.txt)"
}

test_cat_with_token() {
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$READ_ROOT_ID/" --webdav-bearer-token "$READ_TOKEN" cat :webdav:hello.txt)"
}

test_cat_with_basic_authentication() {
    # the token is the password, the username is ignored; rclone wants the password obscured
    assert_eq "Hello from an explicit file." "$(dav "$API_URL/webdav/$READ_ROOT_ID/" --webdav-user webdav --webdav-pass "$(rclone obscure "$READ_TOKEN")" cat :webdav:hello.txt)"
}

test_upload_creates_and_replaces() {
    local id
    echo "first" >"$WORK_DIR/rclone.txt"
    dav "$SANDBOX_URL/" copyto "$WORK_DIR/rclone.txt" :webdav:rclone.txt
    id=$(api_child_by_name "$SANDBOX_ID" rclone.txt)
    assert_eq "first" "$(api_content "$id")"

    echo "second, longer" >"$WORK_DIR/rclone.txt"
    dav "$SANDBOX_URL/" copyto "$WORK_DIR/rclone.txt" :webdav:rclone.txt
    assert_eq "second, longer" "$(api_content "$id")"
}

test_mkdir() {
    local id
    dav "$SANDBOX_URL/" mkdir :webdav:rclone-folder
    id=$(api_child_by_name "$SANDBOX_ID" rclone-folder)
    assert_eq Folder "$(api --fail "$API_URL/$id" | jq -r '.type')"
    # an existing folder is not an error for rclone
    dav "$SANDBOX_URL/" mkdir :webdav:rclone-folder
    dav "$SANDBOX_URL/" mkdir :webdav:rclone-folder/nested
    assert_eq 1 "$(api_children "$id" | wc -l)"
}

test_move() {
    local id folder
    id=$(api_create_file "$SANDBOX_ID" move.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder move-target)
    dav "$SANDBOX_URL/" moveto :webdav:move.txt :webdav:move-target/moved.txt
    assert_eq "$id" "$(api_child_by_name "$folder" moved.txt)"
}

test_copy_within_server() {
    local id folder
    id=$(api_create_file "$SANDBOX_ID" copy.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder copy-target)
    dav "$SANDBOX_URL/" copyto :webdav:copy.txt :webdav:copy-target/copied.txt
    assert_eq x "$(api_content "$(api_child_by_name "$folder" copied.txt)")"
    assert_eq x "$(api_content "$id")"
}

test_delete_file() {
    local id
    id=$(api_create_file "$SANDBOX_ID" delete.txt x)
    dav "$SANDBOX_URL/" deletefile :webdav:delete.txt
    assert_eq 404 "$(api_status "/$id")"
}

test_delete_folder_with_content() {
    local folder file
    folder=$(api_create "$SANDBOX_ID" Folder delete-folder)
    file=$(api_create_file "$folder" nested.txt x)
    keep_visible "$file"
    dav "$SANDBOX_URL/" purge :webdav:delete-folder
    assert_eq 404 "$(api_status "/$folder")"
    wait_for_status "/$file" 404
}

test_list() {
    local folder
    folder=$(api_create "$SANDBOX_ID" Folder list-folder)
    api_create_file "$folder" a.txt "12345" >/dev/null
    api_create "$folder" Folder sub >/dev/null
    assert_eq "a.txt
sub/" "$(dav "$SANDBOX_URL/list-folder/" lsf :webdav: | sort)"
    assert_eq "5" "$(dav "$SANDBOX_URL/list-folder/" lsjson :webdav: | jq -r '.[] | select(.Name == "a.txt") | .Size')"
}

it "cat of explicit and implicit files" test_cat
it "lsf and lsjson list a folder" test_list
it "cat with a bearer token" test_cat_with_token
it "cat with basic authentication" test_cat_with_basic_authentication
it "copyto creates and replaces a file" test_upload_creates_and_replaces
it "mkdir creates folders" test_mkdir
it "moveto renames and moves" test_move
it "copyto within the server" test_copy_within_server
it "deletefile" test_delete_file
it "purge of a folder" test_delete_folder_with_content
finish

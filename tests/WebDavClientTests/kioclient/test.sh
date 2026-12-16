#!/bin/bash
if [ -z "${DBUS_SESSION_BUS_ADDRESS:-}" ]; then
    export XDG_RUNTIME_DIR=/tmp/runtime
    mkdir -p -m 700 "$XDG_RUNTIME_DIR"
    exec dbus-run-session -- bash "$0" "$@"
fi
. "$(dirname "$0")/../lib.sh"
create_sandbox kioclient

dav() {
    timeout 60 kioclient --noninteractive "$@"
}

WEBDAV="webdav://${API_URL#http://}/webdav"

test_cat() {
    assert_eq "Hello from an explicit file." "$(dav cat "$WEBDAV/$TREE_ID/get/hello.txt")"
    assert_eq "Hello from an implicit file." "$(dav cat "$WEBDAV/$TREE_ID/get/implicit.txt")"
}

test_list() {
    local listing
    api_create_file "$SANDBOX_ID" listed.txt "12345" >/dev/null
    api_create "$SANDBOX_ID" Folder listed-folder >/dev/null
    listing=$(dav ls "$WEBDAV/$SANDBOX_ID/")
    grep -qx 'listed.txt' <<<"$listing" || fail "the file is not listed: $listing"
    grep -qx 'listed-folder' <<<"$listing" || fail "the folder is not listed: $listing"
}

test_download() {
    dav copy "$WEBDAV/$TREE_ID/get/hello.txt" "file://$WORK_DIR/hello.txt"
    assert_eq "Hello from an explicit file." "$(cat "$WORK_DIR/hello.txt")"
}

test_upload_creates_and_replaces() {
    local id
    echo "first" >"$WORK_DIR/kio.txt"
    dav copy "file://$WORK_DIR/kio.txt" "$WEBDAV/$SANDBOX_ID/kio.txt"
    id=$(api_child_by_name "$SANDBOX_ID" kio.txt)
    assert_eq "first" "$(api_content "$id")"

    echo "second" >"$WORK_DIR/kio.txt"
    dav --overwrite copy "file://$WORK_DIR/kio.txt" "$WEBDAV/$SANDBOX_ID/kio.txt"
    assert_eq "second" "$(api_content "$id")"
}

test_move() {
    local id folder
    id=$(api_create_file "$SANDBOX_ID" move.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder move-target)
    dav move "$WEBDAV/$SANDBOX_ID/move.txt" "$WEBDAV/$SANDBOX_ID/move-target/moved.txt"
    assert_eq "$id" "$(api_child_by_name "$folder" moved.txt)"
}

test_copy_within_server() {
    local id folder
    id=$(api_create_file "$SANDBOX_ID" copy.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder copy-target)
    dav copy "$WEBDAV/$SANDBOX_ID/copy.txt" "$WEBDAV/$SANDBOX_ID/copy-target/copied.txt"
    assert_eq x "$(api_content "$(api_child_by_name "$folder" copied.txt)")"
    assert_eq x "$(api_content "$id")"
}

# kioclient asks for the properties of a file before it removes it
test_delete_file() {
    local id
    id=$(api_create_file "$SANDBOX_ID" delete.txt x)
    dav remove "$WEBDAV/$SANDBOX_ID/delete.txt"
    assert_eq 404 "$(api_status "/$id")"
}

test_delete_folder_with_content() {
    local folder file
    folder=$(api_create "$SANDBOX_ID" Folder delete-folder)
    file=$(api_create_file "$folder" nested.txt x)
    keep_visible "$file"
    dav remove "$WEBDAV/$SANDBOX_ID/delete-folder"
    assert_eq 404 "$(api_status "/$folder")"
    wait_for_status "/$file" 404
}

it "cat of explicit and implicit files" test_cat
it "ls of a folder" test_list
it "copy to the local file system" test_download
it "copy creates and replaces a file" test_upload_creates_and_replaces
it "move renames and moves" test_move
it "copy within the server" test_copy_within_server
it "remove of a file" test_delete_file
it "remove of a folder" test_delete_folder_with_content
finish

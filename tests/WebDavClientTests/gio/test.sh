#!/bin/bash
# gio talks to the daemons of gvfs through a D-Bus session
if [ -z "${DBUS_SESSION_BUS_ADDRESS:-}" ]; then
    export XDG_RUNTIME_DIR=/tmp/runtime
    mkdir -p -m 700 "$XDG_RUNTIME_DIR"
    exec dbus-run-session -- bash "$0" "$@"
fi
. "$(dirname "$0")/../lib.sh"
create_sandbox gio

# warnings of gvfs about services which don't exist in a container are not of interest
dav() {
    timeout 60 gio "$@" 2> >(grep -v -e '^$' -e 'GVFS-' -e 'dbus-daemon' >&2)
}

# gio only mounts `dav://` if the server announces a WebDAV compliance class and answers PROPFIND
# all tests share the D-Bus session of the script, so the sandbox may be mounted by an earlier test already
mount_sandbox() {
    local output
    DAV_URL="dav://${SANDBOX_URL#http://}"
    output=$(dav mount "$DAV_URL/" </dev/null 2>&1) || grep -q 'already mounted' <<<"$output" || fail "could not mount $DAV_URL: $output"
}

# `http://` locations are read with GET and HEAD only, without mounting
test_cat_http() {
    assert_eq "Hello from an explicit file." "$(dav cat "$API_URL/webdav/$TREE_ID/get/hello.txt")"
    assert_eq "Hello from an implicit file." "$(dav cat "$API_URL/webdav/$TREE_ID/get/implicit.txt")"
}

test_info_http() {
    dav info "$API_URL/webdav/$TREE_ID/head/hello.txt" | grep -q 'size: *29' || fail "unexpected size"
}

test_copy_from_http() {
    dav copy "$API_URL/webdav/$TREE_ID/get/hello.txt" "$WORK_DIR/hello.txt"
    assert_eq "Hello from an explicit file." "$(cat "$WORK_DIR/hello.txt")"
}

test_cat_mounted() {
    mount_sandbox
    api_create_file "$SANDBOX_ID" cat.txt "mounted" >/dev/null
    assert_eq "mounted" "$(dav cat "$DAV_URL/cat.txt")"
}

test_list_mounted() {
    local listing
    mount_sandbox
    api_create_file "$SANDBOX_ID" listed.txt "12345" >/dev/null
    api_create "$SANDBOX_ID" Folder listed-folder >/dev/null
    listing=$(dav list "$DAV_URL/")
    grep -qx 'listed.txt' <<<"$listing" || fail "the file is not listed: $listing"
    grep -qx 'listed-folder' <<<"$listing" || fail "the folder is not listed: $listing"
    dav info "$DAV_URL/listed.txt" | grep -q 'size: *5' || fail "unexpected size"
}

test_upload_creates_and_replaces() {
    local id
    mount_sandbox
    echo "first" >"$WORK_DIR/gio.txt"
    dav copy "$WORK_DIR/gio.txt" "$DAV_URL/gio.txt"
    id=$(api_child_by_name "$SANDBOX_ID" gio.txt)
    assert_eq "first" "$(api_content "$id")"

    echo "second" >"$WORK_DIR/gio.txt"
    dav copy "$WORK_DIR/gio.txt" "$DAV_URL/gio.txt"
    assert_eq "second" "$(api_content "$id")"
}

test_mkdir() {
    local id
    mount_sandbox
    dav mkdir "$DAV_URL/gio-folder"
    id=$(api_child_by_name "$SANDBOX_ID" gio-folder)
    assert_eq Folder "$(api --fail "$API_URL/$id" | jq -r '.type')"
}

test_move() {
    local id folder
    mount_sandbox
    id=$(api_create_file "$SANDBOX_ID" move.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder move-target)
    dav move "$DAV_URL/move.txt" "$DAV_URL/move-target/moved.txt"
    assert_eq "$id" "$(api_child_by_name "$folder" moved.txt)"
}

test_copy_within_server() {
    local id folder
    mount_sandbox
    id=$(api_create_file "$SANDBOX_ID" copy.txt x)
    folder=$(api_create "$SANDBOX_ID" Folder copy-target)
    dav copy "$DAV_URL/copy.txt" "$DAV_URL/copy-target/copied.txt"
    assert_eq x "$(api_content "$(api_child_by_name "$folder" copied.txt)")"
    assert_eq x "$(api_content "$id")"
}

test_delete_file() {
    local id
    mount_sandbox
    id=$(api_create_file "$SANDBOX_ID" delete.txt x)
    dav remove "$DAV_URL/delete.txt"
    assert_eq 404 "$(api_status "/$id")"
}

it "cat of explicit and implicit files (http)" test_cat_http
it "info (http)" test_info_http
it "copy to the local file system (http)" test_copy_from_http
it "cat of a mounted file (dav)" test_cat_mounted
it "list and info (dav)" test_list_mounted
it "copy creates and replaces a file (dav)" test_upload_creates_and_replaces
it "mkdir (dav)" test_mkdir
it "move (dav)" test_move
it "copy within the server (dav)" test_copy_within_server
it "remove (dav)" test_delete_file
finish

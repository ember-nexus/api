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
mount_sandbox() {
    needs_propfind
    DAV_URL="dav://${SANDBOX_URL#http://}"
    dav mount "$DAV_URL/" </dev/null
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
it "copy creates and replaces a file (dav)" test_upload_creates_and_replaces
it "remove (dav)" test_delete_file
finish

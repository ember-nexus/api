# Shared helpers of the WebDAV client tests: arrange with the element and file API, act with the client, assert with
# the element and file API. Sourced by every <client>/test.sh, which runs inside the image of its client.
#
# Environment:
#   API_URL   API instance under test, anonymous users have to be allowed to write (ANONYMOUS_USER_READONLY=false)
#   TREE_ID   folder `webdav` of the anonymous user in the reference dataset, scenario general.anonymousUser

set -uo pipefail
export LANG=C.UTF-8 LC_ALL=C.UTF-8

API_URL="${API_URL:-http://api}"
TREE_ID="${TREE_ID:-02IiNr0FNRCky9I53sSBiBgOKbDlNP4zWuVQY}"
# token of the scenario endpoint.webdav.get, for the clients which can send one
READ_TOKEN="${READ_TOKEN:-secret-token:WebDavGetScenarioAaaaa}"
READ_ROOT_ID="${READ_ROOT_ID:-02IiNr0FNRCkxSjnvFl7jAKs44BjVKXVi0PHh}"

ANONYMOUS_ID="${ANONYMOUS_ID:-02IiNr0GOoKiPMLSxpKrArvUWmaEqZ5h7Uybr}"

WORK_DIR=$(mktemp -d)
PASSED=0
FAILED=0
SKIPPED=0

fail() {
    echo "    $*" >&2
    exit 1
}

assert_eq() {
    [ "$1" = "$2" ] || fail "${3:-assertion failed}: expected '$1', got '$2'"
}

api() {
    curl --silent --show-error --max-time 30 "$@"
}

# status code of GET <path>
api_status() {
    api --output /dev/null --write-out '%{http_code}' "$API_URL$1"
}

api_content() {
    api --fail "$API_URL/$1/file"
}

# creates an element below <parent id> and prints its id: api_create <parent id> <type> <name>
api_create() {
    local location
    location=$(api --fail --dump-header - --output /dev/null \
        --header 'Content-Type: application/json' \
        --data "$(jq -cn --arg type "$2" --arg name "$3" '{type: $type, data: {name: $name}}')" \
        "$API_URL/$1" | tr -d '\r' | sed -n 's/^[Ll]ocation: //p')
    [ -n "$location" ] || fail "could not create element '$3' below $1"
    echo "${location##*/}"
}

# creates a file element below <parent id> and prints its id: api_create_file <parent id> <name> <content> [type]
api_create_file() {
    local id
    id=$(api_create "$1" "${4:-File}" "$2") || exit 1
    printf '%s' "$3" | api --fail --header 'Content-Type: application/octet-stream' --data-binary @- "$API_URL/$id/file" >/dev/null \
        || fail "could not upload the file of $id"
    echo "$id"
}

# ids of the children of <id>, one per line
api_children() {
    api --fail "$API_URL/$1/children?pageSize=100" | jq -r '.nodes[].id'
}

# id of the child of <parent id> with the name <name>, empty if there is none
api_child_by_name() {
    api --fail "$API_URL/$1/children?pageSize=100" | jq -r --arg name "$2" '.nodes[] | select(.data.name == $name) | .id'
}

# An element which lost its only owner can't be read anymore, whether it was deleted or not. Tests which check that the
# content of a folder is really deleted give the anonymous user read access to it beforehand, which is no ownership:
# keep_visible <id>
keep_visible() {
    api --fail --output /dev/null --header 'Content-Type: application/json' \
        --data "$(jq -cn --arg start "$ANONYMOUS_ID" --arg end "$1" '{type: "HAS_READ_ACCESS", start: $start, end: $end, data: {}}')" \
        "$API_URL/" || fail "could not grant read access to $1"
}

# the content of deleted folders is removed by cron:delete-descendants, which the scheduler starts every 3 minutes
wait_for_status() {
    local path="$1" status="$2" deadline=$((SECONDS + ${3:-240}))
    while [ "$(api_status "$path")" != "$status" ]; do
        [ "$SECONDS" -lt "$deadline" ] || fail "GET $path did not answer $status in time"
        sleep 2
    done
}

# Most clients need PROPFIND for some or all operations. The server does not implement it yet
# (https://github.com/ember-nexus/api/issues/101); the tests run as soon as it announces the method.
needs_propfind() {
    api --dump-header - --output /dev/null --request OPTIONS "$API_URL/webdav/$TREE_ID/" \
        | tr -d '\r' | grep -i '^allow:' | grep -q 'PROPFIND' && return
    echo "    needs PROPFIND, which the server does not implement yet" >&2
    exit 77
}

# runs a test function in its own shell, which may end with fail or needs_propfind
it() {
    local description="$1" function="$2" status
    (
        set -e
        "$function"
    )
    status=$?
    case "$status" in
        0) PASSED=$((PASSED + 1)); echo "PASS $description" ;;
        77) SKIPPED=$((SKIPPED + 1)); echo "SKIP $description" ;;
        *) FAILED=$((FAILED + 1)); echo "FAIL $description" ;;
    esac
}

# creates the folder in which the tests of this client arrange their elements, so that they can be run repeatedly
create_sandbox() {
    SANDBOX_ID=$(api_create "$TREE_ID" Folder "client-test-$1-$(date +%s)-$RANDOM") || {
        echo "Could not create the sandbox folder, is $API_URL running with ANONYMOUS_USER_READONLY=false and the reference dataset loaded?" >&2
        exit 1
    }
    SANDBOX_URL="$API_URL/webdav/$SANDBOX_ID"
}

finish() {
    echo
    echo "$PASSED passed, $FAILED failed, $SKIPPED skipped"
    [ "$FAILED" -eq 0 ]
}

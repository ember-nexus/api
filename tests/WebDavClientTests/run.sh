#!/bin/bash
# Builds the image of a client and runs its tests against a running API.
#
# Usage: tests/WebDavClientTests/run.sh <curl|rclone|gio|kioclient|hurl>
#
# Environment: NETWORK, the docker network of the API (default: the one of docker-compose.yml next to this script),
# and API_URL, TREE_ID, READ_TOKEN, READ_ROOT_ID, see lib.sh.

set -euo pipefail

CLIENT="${1:?usage: run.sh <curl|rclone|gio|kioclient|hurl>}"
DIRECTORY=$(cd "$(dirname "$0")" && pwd)
NETWORK="${NETWORK:-webdav-client-tests_default}"
SCRIPT="$CLIENT/test.sh"
[ "$CLIENT" = "hurl" ] && SCRIPT="hurl/run.sh"
[ -f "$DIRECTORY/$SCRIPT" ] || { echo "unknown client '$CLIENT'" >&2; exit 2; }

docker build --quiet --target "$CLIENT" --tag "webdav-client:$CLIENT" "$DIRECTORY" >/dev/null

environment=()
for name in API_URL TREE_ID READ_TOKEN READ_ROOT_ID; do
    [ -n "${!name:-}" ] && environment+=(--env "$name=${!name}")
done

exec docker run --rm --network "$NETWORK" "${environment[@]}" --volume "$DIRECTORY:/tests:ro" \
    "webdav-client:$CLIENT" bash "/tests/$SCRIPT"

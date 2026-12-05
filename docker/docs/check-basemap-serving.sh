#!/bin/sh
# Checks that the built docs (docs/dist by default) contain the basemap of the maps and that the Caddy of the docs
# image serves its PMTiles file the way the maps need it: range requests answered with 206 Partial Content, not
# re-compressed, cached as immutable. Runs the same Caddy image and Caddyfile as docker/docs/Dockerfile(.ci).
set -eu

cd "$(dirname "$0")/../.."
dist="${1:-docs/dist}"
image="caddy:2.11.9-alpine"
name="docs-basemap-check-$$"
port="${PORT:-18080}"

metadata="$dist/basemap/basemap.json"
if [ ! -f "$metadata" ]; then
    echo "$metadata is missing" >&2
    exit 1
fi
# the build minifies the JSON, so no assumptions about whitespace
file="$(grep -o '"file": *"basemap-z[^"]*\.pmtiles"' "$metadata" | sed 's/.*"\(basemap-z[^"]*\)"/\1/')"
if [ -z "$file" ] || [ ! -f "$dist/basemap/$file" ]; then
    echo "the PMTiles file named in $metadata is missing" >&2
    exit 1
fi

docker run -d --rm --name "$name" -p "127.0.0.1:$port:80" \
    -v "$(pwd)/$dist":/srv:ro -v "$(pwd)/docker/docs/Caddyfile":/etc/caddy/Caddyfile:ro "$image" >/dev/null
trap 'docker rm -f "$name" >/dev/null 2>&1 || true' EXIT

for i in $(seq 1 30); do
    curl -sf -o /dev/null "http://127.0.0.1:$port/basemap/basemap.json" && break
    sleep 1
done

headers="$(curl -s -o /dev/null -D - -H 'Range: bytes=0-16383' -H 'Accept-Encoding: gzip, br, zstd' \
    "http://127.0.0.1:$port/basemap/$file" | tr -d '\r')"
echo "$headers"

fail() {
    echo "basemap check failed: $1" >&2
    exit 1
}
echo "$headers" | head -n 1 | grep -q ' 206' || fail "no 206 Partial Content for a range request"
echo "$headers" | grep -qi '^content-range: bytes 0-16383/' || fail "no Content-Range"
echo "$headers" | grep -qi '^content-encoding:' && fail "the PMTiles file is compressed on the fly"
echo "$headers" | grep -qi '^cache-control: public, max-age=31536000, immutable' || fail "not cached as immutable"
echo "$headers" | grep -qi '^content-type: application/vnd.pmtiles' || fail "wrong Content-Type"
echo "basemap check ok: $file"

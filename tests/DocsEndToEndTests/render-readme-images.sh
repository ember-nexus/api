#!/bin/sh
# Renders the images of the READMEs: the `docs` container builds the pages with Astro, the `e2e` (Chromium) container
# takes the screenshots. See `task docs:readme-images:generate` in taskfile.yml.
set -e

cd "$(dirname "$0")"
DOCS_COMPOSE="docker compose -f ../../tools/docker-compose.yml"
E2E_COMPOSE="docker compose -f ./docker-compose.yml"

echo "==> building the image pages"
$DOCS_COMPOSE exec -T --user astro docs sh -c "cd /docs && pnpm run readme-images:build"

echo "==> starting e2e (Chromium) container"
$E2E_COMPOSE up -d e2e

# The node_modules of the docs are installed for Alpine, the native part of sharp therefore does not load in this
# container: install the same version of sharp outside of the bind mount.
echo "==> rendering"
$E2E_COMPOSE exec -T --user 1000:1000 -e HOME=/tmp e2e sh -c '
    version="$(node -p "require(\"/docs/node_modules/sharp/package.json\").version")"
    npm install --silent --no-audit --no-fund --prefix /tmp/sharp "sharp@$version"
    SHARP_MODULE=/tmp/sharp/node_modules/sharp/dist/index.mjs npm run --silent readme-images:render
'

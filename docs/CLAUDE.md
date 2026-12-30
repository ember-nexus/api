# CLAUDE.md

## Stack

Astro (static output) + MDX content collections, built with `pnpm` inside a Docker Compose
container, orchestrated via the repo's root `taskfile.yml` (`docs:*` tasks). App root is `docs/`
itself; the container-facing tooling (Dockerfile, Caddyfile) lives in `docker/docs/` at the repo
root, one level up. The `docs` service itself is defined in the repo's single dev compose file,
`tools/docker-compose.yml`, alongside the `api` service and the backing databases.

## Running commands

The `docs` container is normally already up (`task dev:up`). Run project commands inside it via
`docker compose -f tools/docker-compose.yml exec`.

The development image runs as `astro` (uid and gid 1000, set up in `docker/docs/Dockerfile`), which owns the host bind
mount (`../docs:/docs`). Don't run `pnpm` with `--user root`: it writes root-owned files into `node_modules/.vite`,
`.astro`, `dist` and similar, the next run as `astro` then fails with `EACCES`.

```bash
docker compose -f tools/docker-compose.yml exec docs sh -c "cd /docs && pnpm run build"
```

`task docs:dev:cli` opens an interactive shell in the container already as `--user astro` — prefer
that for anything interactive.

If root-owned files already leaked in (symptom: `EACCES ... unlink` on `pnpm run dev`), fix with:

```bash
docker compose -f tools/docker-compose.yml exec --user root docs sh -c "chown -R astro:astro /docs"
```

## Taskfile shortcuts

- `task dev:build` / `task dev:up` / `task dev:down` — build/start/stop the whole dev stack (api,
  docs, databases, ...); there's no docs-only variant, the `docs` service just rides along
- `task docs:dev:cli` — shell into the `docs` container as `astro`
- `task docs:check:all` — build, test, lint, spellcheck, e2e, in dependency order
- `task docs:prod:build` / `task docs:prod:run` — build/run the production image (Caddy serving `dist/`)
- `task docs:swagger:generate` — regenerate `docs/src/data/swagger.json` from `docs/src/data/swagger/**/*.json`
  (runs `docs/scripts/generate-swagger.mjs` in the dev container). Fragments can embed an
  `x-ember-nexus-recording` marker (a path relative to `tests/Recordings/`) instead of a literal
  example value/HAR body; the script injects that file's real, current content, so examples track
  the actual recorded HTTP traffic instead of a hand-copied duplicate. CI
  (`docs-swagger-up-to-date` in `ci-test.yml`) regenerates and hashes the output to fail if
  someone edited a fragment, or a recording changed, without regenerating.

## Maps and their basemap

`<en-geo-map>` (`src/component/Lit/GeoMap/`, usage page `src/data/pages/geo-map.mdx`, hidden at `/geo-map`) shows
GeoJSON on a VersaTiles "muted" basemap; `SearchResponseCard` uses it for its map tab (`mapProperty`). Tiles come from
`tiles.versatiles.org`; when that is unreachable, the maps fall back to zoom levels 0-5 (in Germany 0-8) in
`public/basemap/` (gitignored), together with the glyphs and sprites of the style.

- `scripts/build-basemap.mjs` builds `public/basemap/`: it downloads the pinned `versatiles` CLI, cuts zoom levels 0-5
  out of the newest `osm-vector` release on download.versatiles.org plus zoom levels 6-8 for Germany through a stacked VersaTiles pipeline (about 25 MB, gzip compressed, because the
  pmtiles library of the browser can not decompress brotli), extracts the glyphs and sprites from pinned release
  assets, and writes `basemap.json` (source, build date, versions, sha256). `pnpm run build` runs it and fails if the
  files can not be built; `pnpm run dev` only warns. Nothing is rebuilt while the files are complete and match the
  pinned versions.
- Force a rebuild locally:
  `docker compose -f tools/docker-compose.yml exec --user astro docs sh -c "cd /docs && pnpm run basemap:build --force"`.
- CI (`.github/actions/prepare-docs-basemap`) keeps the folder in the Actions cache under
  `docs-basemap-v1-<hash of the script>-<YYYY-MM>` and restores the newest entry. Regular builds never rebuild because
  of age, only when the cache has nothing; release builds rebuild the PMTiles file when it is older than 30 days, so the
  map data is refreshed about monthly. Changing a pinned version in the script changes the key.
- `docker/docs/check-basemap-serving.sh` checks that Caddy answers range requests for the PMTiles file with 206 and
  does not compress it (runs in CI after every docs build).
- Playwright resolves no external host, so `tests/e2e/geo-map.spec.ts` mocks tiles.versatiles.org where a test needs
  it "online".

## Content model

Every page is authored once as `.mdx` under `docs/src/data/{pages,endpoints,commands}` and rendered
twice: as HTML (`src/pages/**/*.astro`) and as CommonMark/GFM markdown (`src/pages/**/*.md.ts`, one
route per HTML route) via a custom mdast JSX runtime (`src/mdmx/`). Every component used inside MDX
needs **two** implementations kept in sync — an `.astro` component (`src/component/`) and a
markdown-node function (`src/mdmx/registry/` or `src/mdmx/cards/`) — this is the most common place
for the two render targets to silently drift, so check both when touching content components.

`llms.txt` (`src/pages/llms.txt.ts`) indexes every markdown page; every page's markdown twin ends
with a footer nav (Home / site map / prev / next) for LLM crawling.

### Linking to an endpoint

Every in-content link to an endpoint page follows one schema: link text is the method and URL
template in backticks, `` `METHOD /path` `` (e.g. `` [`PATCH /upload/<uuid>`](/api/patch-upload) ``),
never the bare method name alone (`` [`PATCH`](...) ``) or the bare path. The link target is
`/api/<endpoint>`, where `<endpoint>` is that page's `endpoint:` frontmatter value. Keep this even
when two links to different endpoints sit right next to each other (e.g. "`POST`/`PUT`" listing both
verbs for the same path) — write out both full links rather than collapsing to one bare method.

## Before considering a change done

- `pnpm run build` — must succeed; check `dist/**/*.md` as well as `dist/**/*.html` for anything
  content-related, not just the HTML.
- `pnpm run test` — vitest quality suite (swagger status codes, curl formatting, markdown
  validity/no leaked `html` mdast nodes, external link whitelist).
- Browser tests: run only the pages you touched, the whole suite (`task docs:check:e2e`, about 4 minutes) is for
  changes of layouts, shared components or the sidebar. Build first, then e.g.
  `task docs:check:e2e -- -g 'page health — /(getting-started/installation)?$'` (the start page and one other page).
- `pnpm run cs` — eslint + prettier. The repo currently has pre-existing lint noise (missing
  `.ts` import extensions, some `any` usage) — don't chase those down, just don't add new ones.

## Build time

- The Open Graph images (`src/util/openGraph.ts`, over 200 per build) are cached in `node_modules/.cache/og-images` by
  a hash of their content and of the files which draw them; CI keeps the folder (`.github/actions/cache-docs-og-images`).
  Delete the folder to render them again.
- `DOCS_FAST_BUILD=1 pnpm run build` skips the compression of the built files (`@playform/compress`), which takes as long
  as rendering the pages and a lot of memory. CI uses it for the builds which only test the site; the release build
  never sets it.

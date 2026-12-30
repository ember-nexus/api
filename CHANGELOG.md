# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

## 0.3.3 - 2026-12-30
### Changed
- Documentation: the page "First API requests" tells one example, from the account to the first search, with graphs.
- Documentation: graphs and maps have the same buttons (reset, full screen, and zoom) and gestures. Scrolling over a graph
  scrolls the page, zooming needs Ctrl/Cmd or two fingers. Graphs have a frame with dots and corners.
- Documentation: Cypher and Expr are highlighted inside of JSON as well, and Expr has a language of its own (`expr`).
- Documentation: the Expr examples and the Expr playground highlight expressions and JSON.
- Documentation: pointing at code shows more: long queries in lines, the meaning of status codes, and the endpoint of a
  `curl` command. A click on a node of a graph outlines it on the whole page, in graphs and in code.

## 0.3.2 - 2026-12-29
### Added
- New README and docs start page with pictures of an example. The pictures are rendered with
  `task docs:readme-images:generate`.
- **Bulk requests** ([#618](https://github.com/ember-nexus/api/issues/618)): `POST /` and `POST /<uuid>` with the
  content type `application/x-ndjson` create, change and delete up to 10000 elements with one request. The response
  `207 Multi-Status` counts the successful and failed lines and contains one result per line,
  `Prefer: orphans=reject` refuses deletions which would leave elements without an owner.
- **External identifiers** ([#619](https://github.com/ember-nexus/api/issues/619)): elements can be created with the key
  which they have in another system, `"externalId": {"collection": "<uuid>", "key": ["42", "DE"]}`, so clients which
  import data do not have to store element ids.
  - The new built-in type `ExternalCollection` represents one external data set, usually a table. Its property
    `elementType` defines the type of its elements, and it owns all nodes which are created with its external ids.
    Existing nodes with this label have to follow the built-in schema from now on when they are written.
  - The external id `<collectionUuid>-<hash>` can be used instead of the UUID in the URLs of elements, their files and
    renditions, and in `start` and `end` of new relations. Responses contain it in the field `externalId`.
  - Bulk requests accept `externalId` in all methods. `PUT` and `PATCH` never create elements, an external id which is in
    use already is answered with `409 Conflict`, whose field `externalIdStatus` tells existing elements (`exists`) from
    ones which are being created (`pending`).
  - A key can have at most 16 parts and 2048 bytes.
- **Idempotency keys** ([#591](https://github.com/ember-nexus/api/issues/591)): writing endpoints accept the header
  `Idempotency-Key`. A repeated request is executed once and gets the stored response, marked with
  `Idempotent-Replayed`. Responses are stored in the system bucket for at least 24 hours (`IDEMPOTENCY_KEY_TTL`), and
  deleted by the new command `cron:delete-idempotency-responses`. Server errors (5xx) are stored as well, as the change
  may have been written partly: clients which retry them have to check the current state and use a new key.
- **Workers and jobs** ([#587](https://github.com/ember-nexus/api/issues/587)): workers react to created, changed and
  deleted elements. They fetch jobs with `POST /worker/<id|name>/next` and work on them with short-lived Ed25519 job
  tokens. Signing them needs an Ed25519 key, see the installation page for the new setup script.
- **Renditions** ([#588](https://github.com/ember-nexus/api/issues/588)): thumbnails, previews and other derived
  versions of files. New endpoints under `/rendition` and `/<id>/rendition`, the worker property `renditions` (names of the renditions a worker produces), the
  capabilities `rendition.write` and `rendition.write.<name>` and the commands `rendition:check`,
  `rendition:regenerate` and `rendition:delete`. `backup:create` and `backup:load` include renditions unless
  `--no-renditions` is given.

### Changed
- **Redis 8 or newer is required**, it was 7.4 before.
- **RabbitMQ 4.4 or newer is required.** Upgrade RabbitMQ before the API, and follow the upgrade path of RabbitMQ when
  coming from 3.x.
- **A fourth S3 bucket is required**, `api-renditions` by default (`file.S3RenditionBucket`). Create it before the
  upgrade, otherwise the health check fails.
- **Docker Compose examples:** secrets and passwords are read from `.env`, which the new `setup.sh` writes, database
  ports are no longer published and MinIO uses the `pgsty` images. When you take over the new file for an existing
  installation, write your current passwords into `.env` first.

## 0.3.1 - 2026-12-17
### Added
- **Basic authentication** ([#605](https://github.com/ember-nexus/api/issues/605)) on all endpoints, next to bearer
  tokens: `Authorization: Basic base64(<username>:<token>)`, the password is the token and the username is ignored, so
  that WebDAV clients which can't send bearer tokens work. On `/webdav/…` a `401` carries
  `WWW-Authenticate: Basic`, and anonymous requests which are denied (the root of the path can't be read, or `403`)
  are answered with `401` instead, so that clients ask for credentials.
- **WebDAV** on `/webdav/…` paths, announced as compliance class 3 (`DAV: 1, 2, 3`) and tested with curl, rclone, gio,
  kioclient, Hurl suites for recorded requests and the compliance suite litmus (CI job `WebDAV Client Test`). The
  documentation lists the supported clients.
  - `GET`, `HEAD`, `PUT`, `DELETE` ([#594](https://github.com/ember-nexus/api/issues/594)): explicit and implicit files
    can be downloaded, created, replaced and deleted. The setting `webdav.implicitElements` (`binaryOnly`, the default,
    or `readOnly`) decides what clients may do with implicit elements.
  - `PROPFIND` ([#101](https://github.com/ember-nexus/api/issues/101)): `Depth` 0 and 1, `allprop`, `propname` and
    `prop`, the live properties of files and folders. Anonymous users with `ANONYMOUS_USER_READONLY` may use it.
  - `PROPPATCH` ([#102](https://github.com/ember-nexus/api/issues/102)): nothing can be changed, as properties are
    derived from the element. The request is answered with a `207 Multi-Status` which lists every property, protected
    ones as `403` with the precondition `cannot-modify-protected-property`, so that clients which e.g. set modification
    dates after an upload get a response they understand.
  - `MKCOL` ([#99](https://github.com/ember-nexus/api/issues/99)): creates a `Folder` in an existing folder. Answers
    `201`, `405` if the path exists, `409` if the parent is missing and `415` for a body (new problem type
    `/error/415/unsupported-media-type`).
  - `MOVE` ([#100](https://github.com/ember-nexus/api/issues/100)): renames and moves files and folders by replacing
    the `OWNS` relation of the folder in the source path. A `File` which replaces a `File` takes over its relations and
    custom properties. Moves which would create a cycle of `OWNS` relations are refused and unfinished uploads to moved
    elements are stopped. New problem type `502 bad gateway` for destinations on another server.
  - `COPY` ([#96](https://github.com/ember-nexus/api/issues/96)): copies the files and folders which the user sees over
    WebDAV; copies onto an existing file replace only its content. Large copies are answered with `202` and finished by
    the new command `cron:copy-descendants`, the limits are configured with `webdav.copy`.
  - `MOVE` and `COPY` with `Overwrite: T` replace folders, and folders replace files. A destination with other owners
    is only removed from that folder.
  - `LOCK` and `UNLOCK` ([#98](https://github.com/ember-nexus/api/issues/98)): exclusive and shared write locks,
    depth `infinity` by default (the lock covers everything below the folder, and locks below a folder count when it
    is deleted or moved), timeout of at most one hour, stored in Redis. Changing a locked element needs its token in the
    header `If`, otherwise `423 Locked` is returned; the element and file endpoints refuse every change of a locked
    element too. `LOCK` on a new path creates an empty file. `PROPFIND` shows `supportedlock` and `lockdiscovery`,
    also for locks which a member gets through another folder. A request may submit at most 10 lock tokens. New
    capability `lock.unlock`, which lets users remove locks of other users (`*` includes it).
  - `OPTIONS` ([#601](https://github.com/ember-nexus/api/issues/601)) is its own, documented endpoint, also answered
    for `/webdav` and `/webdav/` (`Allow: OPTIONS`; other methods there are answered with `405` instead of `404`).
    Preflight requests of browsers don't carry the `DAV` header anymore.
- Backups can be stored as NDJSON, grouped by type with up to 500 elements or 512 MiB per file
  ([#212](https://github.com/ember-nexus/api/issues/212)). `backup:load` reads `.ndjson` and `.json`, the new option
  `--format` of `backup:create` and `backup:convert` chooses the format.
- Command `cron:delete-descendants`, which every API instance schedules, deletes the content of deleted elements.
- Preference `Prefer: orphans=reject` for `DELETE /<uuid>` rejects a deletion with `409 Conflict` if it would leave
  other elements without an owner.

### Changed
- **Redis 7.4 or newer is required.** Element locks are found through expiring indexes, so that the cost of finding
  them no longer grows with the number of locks on the server.
- **`backup:create` writes NDJSON by default**, `--format=json` writes one file per element as before; `--pretty`
  requires `--format=json`. Older API versions can not load NDJSON backups: they load none of their nodes and
  relations.
- **`DELETE /<uuid>` also deletes everything which no user or group owns anymore afterwards**, asynchronously, instead
  of leaving it behind without an owner. This includes deleting the last `OWNS` relation to a node. Elements which
  have children need delete access without any condition. **This affects groups too:** deleting a group deletes what
  only the group owned.
- **Authorization headers with an unknown scheme are rejected** with `401`; before, any scheme was accepted as long as
  the value was a token.
- Strings which are written to elements and the text of schema definitions (e.g. enum values) are converted from
  decomposed Unicode (NFD) to composed Unicode (NFC) by default.
- Files are answered with `Content-Disposition: inline` instead of `attachment`, so browsers show them instead of
  downloading them, and with `Content-Security-Policy: sandbox`, so that uploaded files can't run scripts on the origin
  of the API. Downloads carry `Last-Modified`, and the download name does not get the extension a second time if the
  `name` of the element already ends with it.
- `backup:load` is many times faster, as it writes elements in batches; `backup:create` is faster as well. Both
  `database:drop` and `backup:load` wait up to five minutes for a running type index build or index creation instead
  of failing right away.
- The production image reports healthy as soon as it answers, instead of after 30 seconds at the earliest.
- The reference dataset is updated from 0.2.2 to 0.2.3, which adds the WebDAV scenarios.

## 0.3.0 - 2026-12-06
### Added
- Geo functions for Expr ([#577](https://github.com/ember-nexus/api/issues/577)), in schema rules, sources of
  embeddings and search expressions: `geoPoint`, `geoFromWkt`, `geoToWkt`, `geoType`, `geoLon`, `geoLat`, `geoAlt`,
  `geoBbox`, `geoCentroid`, `geoIsValid`, `geoDistance`, `geoWithinDistance`, `geoLength`, `geoArea`,
  `geoIntersects`, `geoDisjoint`, `geoContains` and `geoWithin`. Geometries are GeoJSON; predicates are planar,
  measurements geodesic in meters. Invalid geometries fail the expression, one call reads at most
  `expression.maxGeoPositions` positions (default 1,000). Types of arguments are checked when a rule is saved.
  Measurements fail for polygons with an edge of 180 degrees of longitude or more, which the planar predicates and the
  sphere would read differently.
- Expr Lang playground in the documentation: Expr compiled to WebAssembly from `lib/Expr`, with the same version and
  functions as the API, running in a web worker which is stopped after 3 seconds. Elements and JSON files can be pasted
  or loaded; every documented example opens in it.
- The documentation lists every builtin, function and operator of Expr from a generated inventory
  (`docs/src/data/expr/inventory.json`); tests fail when it is outdated, when a function is not documented, and when a
  documented example does not return its documented result.
- Maps in the documentation: GeoJSON on a VersaTiles basemap which follows the light or dark mode, with tiles from
  tiles.versatiles.org and, when that can not be reached, zoom levels 0-5 (in Germany 0-8) bundled with the docs. The recorded geo
  searches show their results on a map, the search position highlighted and distances in the popups. Search result
  tables show the metadata of each result (e.g. `metadata.sort`) in columns of their own.
- The Elasticsearch step accepts the sort `_geo_distance` (one geo field and the options `order`, `unit`, `mode`,
  `distance_type`, `ignore_unmapped`), e.g. to return the nearest points first.
- AI search with vector embeddings ([#110](https://github.com/ember-nexus/api/issues/110)): embedding providers
  (`embedding.providers`, any API with the format of OpenAI's `POST /v1/embeddings`, hosted or local, with optional
  batching, timeout, API key from environment variables or Symfony secrets and custom CA file) can be referenced by
  vector properties with `embedding: {provider, source}`. The vector is calculated from the text which the Expr
  expression `source` returns from the element itself; it gets the dimensions of the provider and can not be written by
  requests. Changed texts are queued and calculated by the new background job `cron:calculate-embeddings`, every 5
  minutes; the vector changes `updatedAt`, but not `updatedBy`. Requests to different providers run at the same time
  (`concurrency` requests per provider), a provider which rate limits only pauses its own elements until the next run.
- Search step `text-embedding`, which turns a text into a vector with an embedding provider, e.g. for kNN queries of
  the Elasticsearch step. It requires the new capability `embedding.create`.
- The Elasticsearch step returns the scores of named queries (`_name`) in `metadata.matchedQueries` of each element.
  kNN queries without a name are named after their field, so their similarity is always visible next to the score of
  the whole query.
- `GET /schema/<type>/plan` returns a `_MigrationPlan` with the names of a migration (`schemaName`, `kind`,
  `schemaVersion`, `steps`); every step has its `statement` and `blocking`. The statements of MongoDB and Elasticsearch
  steps are JSON objects instead of encoded strings. Backups contain no migration statements, `backup:load` plans
  pending and failed migrations again.
- Globally defined schemas: every node label and relation type has a `Schema` (`auto`, `partial` or `strict`) with typed
  properties, file settings and Expr rules, managed by the new `/schema` and `/migration` endpoints and commands; see the
  reference page "Schemas". New types must be UpperCamelCase (nodes) or SCREAMING_SNAKE_CASE (relations), which breaks
  clients creating types like `some_type`.
- Property types (incl. `elementId`, `vector`, the GeoJSON types `point` to `multipolygon` and string `enum`s) with index
  intents (`exact`, `fulltext`, `vector`, `geo`, also for nested properties) and raw Elasticsearch and Neo4j indices,
  created by migrations in the database which stores the value.
- Configurable placement of properties in Neo4j or MongoDB; Elasticsearch only holds the search copy. The placement of
  an existing schema can be changed as long as no stored value has to move; strings with `storage: graph` are limited
  to 1024 characters.
- One Go module for Expr (`lib/Expr`): the rule engine, the `EmberNexus\Expr` extension and `expr-cli` share one
  version of Expr and the same handling of expressions. Integers in search expressions stay integers (e.g. `x % 2`
  works), and `nil` parameters can be guarded (`file == nil || file.size > 1`) like in rules.
- Capabilities `user.manage` and `group.manage`: read and search access to all `User` and `Group` nodes, the explicit
  exception to "capabilities never grant access to elements". Read only, tokens and owned data are not covered; with
  both, the memberships (`IS_IN_GROUP`) become readable.
- Error `423 Locked`: writes of elements of a type, and changes of its schema, are refused while the databases of the
  type are prepared for its schema (schema save, running migration).
- `Prefer: geometry=wkt` returns geo values as WKT, with `Preference-Applied`, `Vary: Prefer` and a `-wkt` ETag variant.
- Queued schema migrations are announced in RabbitMQ and run right away by the background job `migration:listen`;
  `migration:run` sweeps every 15 minutes for migrations which were not announced.
- Property setting `visibility` (`public`, `hidden`): hidden properties, e.g. vectors by default, stay searchable but
  are left out of element responses.
- The built-in schemas of `Token`, `Upload` and `Migration` declare the properties which the API writes itself (except
  `_` properties); the hash of a token and the machine state of an upload are `internal` and never part of responses.
- Schema writes support `If-Match`; `GET /schema`, `GET /schema/<type>/revisions` and `GET /migration` have ETags, and
  reduced schema views get the ETag suffix `-min` with `Vary: Authorization`.
- Schema caching via a local file per cache generation; `healthcheck` shows the generation and its build time.
- Configuration option `register.defaultRoles`: roles which `POST /register` assigns to new users (issuer `register`),
  once, on creation; `user:create` does not apply them. Every listed role must be defined in `roles`, otherwise the API
  refuses to start; `cache:warmup` warns if a default role contains `*` or `role.assign`.
- User roles and capabilities. Roles are named sets of capabilities (`role.assign`, `user.manage`, `group.manage`,
  `index.manage`, `schema.manage`, wildcard `*`), defined by the new `roles` instance configuration; by default only `admin` (`*`)
  exists. Roles are assigned to users (internal property `_roles`, recorded with issuer and time), tokens carry a
  write-once `capabilities` list (empty by default), and the effective capabilities of a request are the intersection
  of both, evaluated on every request. New endpoints `GET`/`POST /user/<uuid>/roles` and
  `DELETE /user/<uuid>/roles/<role>` (capability `role.assign`; actors can only hand out or take away roles whose
  capabilities they hold; `GET` also returns the resulting `capabilities`), `GET /me` additionally returns `roles`
  and `capabilities`, `POST /token` accepts `capabilities`, tokens always return `capabilities` (`[]` if none). New commands `user:role:add`, `user:role:remove`, `user:role:list`, options `user:create --role` and
  `token:create --capability`. `backup:load` warns if the anonymous user holds roles. See the new reference page
  "Roles and capabilities".
- Saved searches. New reserved node type `SavedSearch`: the search pipeline (`steps` and optional default `parameters`)
  is stored in `data.query`, every other property is free user data. Saved searches are managed through the existing
  element endpoints and access model; the query is validated on every write to `query` and again before each run, and
  is not indexed in Elasticsearch. New endpoint
  [`POST /search/<uuid>`](https://ember-nexus.github.io/api/api/post-saved-search) runs a saved search as the caller,
  with their permissions and access filter. It accepts only `parameters` (override the stored defaults, parameters of a
  step stay fixed) and `debug`, and answers like `POST /search`. Callers without read access get `404`/`403` as
  described in the endpoint documentation, no `debug` data and no failure details, as they would reveal the query. See
  the new guide "Saved searches".
- New access operation `HAS_EXECUTE_ACCESS`: the permission to run executable elements, currently saved searches. It is
  independent of read access, inherited and conditional like the other `HAS_<ACCESS>_ACCESS` relations, included in
  `OWNS` (group membership alone does not give it), only checked by execution endpoints and not part of the search
  index. `GET /<uuid>/access` lists it as the new access type `execute`.
- New configuration `cors.allowedOrigins`: a single origin, a list of origins or `"*"`. If it is not set, the origin of
  each request is sent back in `Access-Control-Allow-Origin` (together with `Vary: Origin`), so every origin keeps
  working. Origins which are not listed get no `Access-Control-Allow-Origin` header.

### Changed
- **Breaking:** expressions can not be disabled anymore, Expr Lang is always available for search queries, rules and the
  sources of embeddings. The configuration key `expression.enabled` is removed, configurations which still set it are
  rejected; `GET /instance-configuration` no longer returns `expression.enabled`.
- kNN queries of the Elasticsearch step get the access filter as their own `filter`, so the nearest accessible elements
  are found instead of filtering the nearest elements afterwards.
- **Breaking:** the access conditions of the Elasticsearch step are applied in filter context instead of being part of
  the scored query. `metadata.score` and `maxScore` are the scores of the query alone: they are lower than before, the
  same for every user, and equal the similarity for a single kNN query. Adjust `minScore` values which were tuned to
  the previous scores.
- **Breaking:** the type of role assignments is `_RoleAssignment` instead of `RoleAssignment`, in the request body of
  `POST /user/<uuid>/roles`, like the other types which are not elements. `POST /user/<uuid>/roles` answers with
  `201 Created` and `Location` (the roles of the user) without body, like the other writes.
- `healthcheck` shows the runtime (Alpine, Caddy, FrankenPHP, PHP) and the caches and indices (type index, schema
  cache) in two sections, instead of one section "internal services".
- **Breaking:** the properties `created` and `updated` of all elements are renamed to `createdAt` and `updatedAt`
  (`createdBy` and `updatedBy` keep their names). Clients, queries (search, sorting, Cypher) and schemas which use the old
  names have to be changed; existing databases are not migrated. `backup:load` renames the properties of backups which
  still use the old names.
- In responses, `createdAt`, `createdBy`, `updatedAt` and `updatedBy` are located together at the end of `data`.
- **Breaking:** the indices on `id` which `index:ensure` creates are named `eni_<type>_<hash>` instead of
  `ember_nexus_<kind>_id_<type>_<hash>`, with the same name rules as the indices of schemas (`ens_`). `index:ensure`
  replaces indices with the old names, `database:drop` removes both.
- The `Vary` response header is sent as one line with comma separated values, e.g. `Vary: Authorization, Prefer`.
- CORS headers no longer use the wildcard `*`, which browsers do not accept for `Authorization` (so requests with a
  bearer token failed in browsers). `Access-Control-Allow-Headers` and `Access-Control-Expose-Headers` list the headers
  which the requested endpoint really reads and sends, e.g. `Range` and `Content-Range` for file downloads, the
  `Upload-*` headers for resumable uploads and `ETag`, `If-Match` and `If-None-Match` for endpoints with ETag support.
  Previously exposed headers which were not sent by the endpoint, like `Location` on `GET` requests, are no longer
  listed. Preflight requests (`OPTIONS`) are now answered by the application per endpoint and carry
  `Access-Control-Max-Age`.
- Updated the entity manager libraries: `syndesi/cypher-entity-manager` 0.3.0, `syndesi/mongo-entity-manager` 0.3.0 and
  `syndesi/elastic-entity-manager` 0.3.0, including their data structure libraries. All require PHP 8.3 or newer.
- Elasticsearch must allow inline painless scripts (the default), as removing properties from the search index is done
  with a scripted update, see the installation guide.
- The completing `PATCH` of a resumable upload no longer waits for the chunks to be merged into the file, which takes
  long for big files. It answers `202 Accepted` right after the size and digest checks; the new background task
  [`cron:finalize-uploads`](https://ember-nexus.github.io/api/command/cron-finalize-uploads) merges the chunks, picking
  uploads up immediately while it runs (scheduled every 3 minutes, running for 2 minutes and 45 seconds each time; it
  stops when the S3 storage is unreachable, so that the next run continues). The new response header
  `Upload-Finalization-State` (`finalizing`, `completed`, `failed`, plus `Upload-Finalization-Error`) of
  `HEAD`/`PATCH /upload/<uuid>` reports the progress; the record of a finished upload is kept for the new setting
  `file.finishedUploadRetentionInSeconds` (default three hours) before its URL answers `404`. A finalizing upload can
  not be appended to or deleted (`409`) and is not removed by the cleanup of expired uploads. Failed merges are retried
  up to three times, then the upload is marked as failed. Breaking for clients which expect the file to exist, or the
  upload to be gone, after the completing `PATCH`.
- The Elasticsearch step rejects `query_vector_builder` of kNN queries (vectors come from the step `text-embedding`),
  inference models of Elasticsearch (`inference_id`, `text_expansion`, `weighted_tokens`) and query rules (`ruleset_ids`
  of `rule` queries), as they are configured in Elasticsearch instead of the API.
- **Breaking:** Elasticsearch 8.12 or newer is required (previously 8.8), as kNN queries inside of search queries need
  it. The end-to-end tests run with 8.12.2 and with 9.5.7.
- Update the reference dataset from 0.2.0 to 0.2.1, which adds the scenario `endpoint.search.embedding` (type
  `KnowledgeArticle` with precomputed vectors, a user with the role `search` and tokens with and without the capability
  `embedding.create`).

### Fixed
- `backup:fetch` extracts the `schema` folder of backups, which was left out, so fetched backups lost their schemas.
- Status requests (`HEAD /upload/<uuid>`) no longer delete a zero-byte upload while it is finalized: an empty chunk with
  the offset 0 was taken for an inconsistent upload, which made such uploads fail at random.
- OpenAPI spec: `POST /{uuid}` declares its path parameter, `PartialCollection` uses `$ref` and an enum list, the
  `Problem` schema cites RFC 9457 without an OpenAPI 3.0 `$schema`, `pageSize` states its default limits (5 to 100),
  the element id description matches UUIDsv2a7 (27 bytes), all id path parameters are named `uuid`, and the error
  pages need no authentication.
- Empty JSON objects in element properties are returned as `{}` instead of `[]`, on every nesting level.
- Updating a property so that it moves between Neo4j (short scalars) and MongoDB (strings longer than 1024 bytes, arrays,
  objects) left the old value behind in the store it came from. A short string replaced by a long one kept being
  returned in its old form, as the stale Neo4j value took precedence over the new MongoDB one; a long string replaced
  by a short one or a number stayed in MongoDB. The old value is now cleared on `PUT` and `PATCH` (#478).
- Properties which are removed or set to `null` stayed behind as explicit `null` values in MongoDB documents and in
  Elasticsearch's `_source`. They are now removed from both stores. The API output was not affected, as `null` values
  are not shown.

## 0.2.2 - 2026-11-29
### Added
- New endpoint [`GET /<uuid>/access`](https://ember-nexus.github.io/api/api/get-element-access): lists which users and
  groups may read, search, create, update, delete, govern and execute an element (node or relation), as a short list in which
  groups cover their members. Only users and groups which the caller can read are shown. With `?principal=<id>` or
  `?principal=me` the answer is limited to a single user or group. New configuration `elementAccess.maxPrincipals`
  (default 50) cuts the list and sets `truncated`. For relations, at most 50 group members per access type and node are
  considered when combining the access of both nodes; if there are more, `truncated` is set (#524).

### Fixed
- Groups were listed as holders of update, delete and govern access to their own node, although their members do not
  get these through membership. Only affects the internal calculation of direct holders, the search access is unchanged
  (#524).

## 0.2.1 - 2026-11-29
### Added
- New access operation `HAS_GOVERN_ACCESS`: the permission to hand out, change and revoke access to an element. `OWNS`
  implies it, group membership alone does not. See the new guide "Sharing access and managing groups" and the
  distinction between pointer relations and grant relations in the access model.
- `mphf:build` is run every five minutes by the scheduler, but only builds if the next scheduled build time has
  passed, if more than `mphf.overlayThresholdInElements` (default 100000) elements were created since the last build,
  or if the new option `--force` is used. After each build the next build time is set to
  `now + mphf.intervalInSeconds + mphf.varianceIntervalInSeconds * random(-1..1)`, so instances which run side by side
  do not build at the same time. Builds are skipped if another build holds the lock or the last build finished less
  than two seconds ago. The settings are part of the bundle configuration (`ember_nexus.yaml`), see the
  [configuration reference](https://ember-nexus.github.io/api/reference/configuration): `intervalInSeconds` (default
  24 hours, at most 7 days), `varianceIntervalInSeconds` (default 3 hours, at most the interval) and
  `overlayThresholdInElements`.

### Changed
- **BREAKING CHANGE**: Creating `OWNS`, `IS_IN_GROUP` and `HAS_<ACCESS>_ACCESS` relations (grant relations) now requires
  `HAS_GOVERN_ACCESS` (or ownership) to the end node, in addition to holding the granted access without conditions.
  Before, holding the access was enough, e.g. everybody with read access could pass on read access. Users who share
  elements through `HAS_*_ACCESS` relations need `HAS_GOVERN_ACCESS` granted first.
- Grant relations only need read access to the recipient (the start node) instead of create access, except `OWNS`.
  This also applies to adding users to groups with `IS_IN_GROUP`.
- Changing grant relations (`PATCH`, `PUT`) requires `HAS_GOVERN_ACCESS` and the granted access, so recipients can no
  longer edit their own grants or the grants of groups they own. Deleting grant relations is additionally allowed for
  users who hold `HAS_GOVERN_ACCESS` to the end node and can see the relation; recipients can still delete their own.
- Bugfix: `onParentLabel` compared the label with the element itself, as `onLabel` does, instead of with the nodes which own the element directly. It now matches the owners' labels, as documented. Access relations with `onParentLabel` may grant different elements than before.
- `HAS_SEARCH_ACCESS` and `HAS_GOVERN_ACCESS` relations can not carry the conditions `onLabel`, `onParentLabel`,
  `onState` and `onCreatedByUser` anymore, requests which set them are answered with `400`.
- **BREAKING CHANGE**: `PATCH`, `PUT`, `DELETE`, the file endpoints and the creating endpoints (`POST /`, `POST /<uuid>`) answer with `403 Forbidden` instead of `404 Not Found` if the element
  is an element which the user can see (nodes: read access, relations: read access to both nodes) but may not change or
  delete. Elements which the user can not see are still answered with `404`.
- The lookup files created by `mphf:build` are named with seconds, `<yyyymmdd-hhiiss>.mphf`, so builds within the same
  minute do not collide.
- All cron commands, including `mphf:build` and `index:ensure`, are skipped while a backup load or a database reset
  is running, and `mphf:build` and `index:ensure` honour `DISABLE_CRON` like the other cron commands. Before, only the
  lookup table build and the index creation checked for a running backup load, and the other cron commands could
  run against a half-loaded database.

### Security
- Creating or changing `OWNS`, `IS_IN_GROUP` and `HAS_<ACCESS>_ACCESS` relations requires the access on the target
  without conditions (`onLabel`, `onParentLabel`, `onState`, `onCreatedByUser`) on the path. Before, a user with
  conditional access could remove the conditions of their own grants with `PATCH`/`PUT`, or create an unconditional
  grant for an element they only reach through a conditional one.
- `HAS_STATE` relations require update access to their start element, as they change which conditional grants apply.
- `OWNS` relations pointing to a `Token` are refused with `403`, tokens are owned by their user only.
- Properties whose name starts with `_` are internal and can not be written, they are refused with `400`.
- Tokens can not be created for the anonymous user, `POST /token` answers with `403`.
- Cypher path searches have to bind the variable `path` with `MATCH path=(...)`, and `UNWIND ... AS path` is refused,
  so the paths a query returns are the ones the access filter checks.

## 0.2.0 - 2026-11-23
### Added
- Large performance gains: up to 90x faster `GET` endpoints, up to 40x faster `POST /` and `POST /<uuid>`, and file
  endpoints reaching about 260 MiB/s for uploads and over 1 GiB/s for downloads.
- Elements are now looked up by id with typed queries and id indices, which is the main reason for the gains above.
  The new commands `mphf:build` (daily) and `index:ensure` (every ten minutes) maintain the required lookup table and
  indices on their own. This needs a third S3 bucket (`S3_SYSTEM_BUCKET`) and Redis with
  `maxmemory-policy noeviction`; without a lookup table the API keeps working, only slower. Closes [#531].
- **BREAKING CHANGE**: UUIDv4 is replaced by the new UUID sv2a7 format. It is similar to UUIDv7 with more random bits,
  encoded as base62sort, and keeps ids sortable and cheap to index. Existing backups have to be converted with
  `backup:convert` before loading. Closes [#532].
- **BREAKING CHANGE**: The `CREATED` relation is replaced by the server-managed properties `createdBy` and `updatedBy`,
  which hold the id of the acting user. Clients can not set them, and `onCreatedByUser` conditions use `createdBy`.
  `backup:convert` migrates old backups; elements created before this change have no `createdBy` and no longer match
  `onCreatedByUser`.
- `backup:load` refuses backups created before 0.2.0 and points to `backup:convert`.
- The `summary.json` of backups is described by a JSON Schema, which `backup:create` is tested against.
- Tokens expire: expired tokens no longer authenticate, are marked `EXPIRED` and are deleted after
  `token.tokenDeleteExpiredTokensAutomaticallyInSeconds` by the new job `cron:expire-tokens`.
- The Elasticsearch search step supports a long query definition: an object with `query` (the Elasticsearch query, as
  in the short form) and the optional properties `highlight` and `sort` (closes [#456], #412). Highlights and sorting on
  internal fields are rejected.
- Search steps can add metadata to elements. The Elasticsearch step adds `score`, `highlight` and `sort`; the element
  hydration step returns the merged metadata of all previous steps as `metadata`, and it is kept across steps which
  do not know about it, like Cypher path searches.

### Changed
- **BREAKING CHANGE**: The container crashes on startup if the file `/well-known-security.txt` is missing, as announced
  in 0.1.1. Mount a `security.txt` file to this path, e.g. `./well-known-security.txt:/well-known-security.txt:ro`, see
  the [installation guide](https://ember-nexus.github.io/api/getting-started/installation). One-off commands like
  `docker run <image> php bin/console ...` are not affected. Closes [#225].
- Failed search steps are explained instead of resulting in a generic server error (#453). The problem JSON contains
  the debug data of the previous steps (`debug`) and the failed step (`failedStep`) with allowlisted database
  diagnostics; raw database messages are never forwarded. Bad queries result in `400` instead of `500`. The new option
  `search.explainFailures` (default `true`) reduces such responses to a short `400`.
- Requests which wrapped their Elasticsearch query in a single `query` property and received an error are now valid,
  as that is the long query definition.
- User passwords are hashed with Argon 2 id instead of Argon 2 i; older hashes are updated on the next hash, closes
  [#547].
- The default of `FRANKENPHP_NUM_THREADS` is the number of CPU cores instead of twice that number; set the variable
  to change it. `FRANKENPHP_MAX_THREADS` allows up to 8 threads per core under load.
- `backup:convert` sets the `version` of the converted backup to `0.2.0` (the original is kept as
  `convertedFromVersion`), so `backup:load` accepts it.
- **BREAKING CHANGE**: The production image no longer contains a default `.env` file with a publicly known `APP_SECRET`
  and a default `ANONYMOUS_USER_UUID`. Both environment variables have to be set; the example Docker Compose files
  set them.
- Mutant tests are no longer part of the CI; `composer test:mutant` still runs them locally.
- Replace usages of SHA-1 with SHA-256, closes [#555].

### Fixed
- `cron:expire-tokens` no longer fetches the same page of old tokens again and again if some of them can't be loaded.
- `GET /` and its Etag honour the conditions `onLabel`, `onParentLabel`, `onState` and `onCreatedByUser` of
  `HAS_READ_ACCESS` relations, like `GET /<uuid>`.

### Security
- Relations which grant access (`OWNS`, `IS_IN_GROUP`, `HAS_<ACCESS>_ACCESS`) can only be created by users who hold
  that access on the target themselves, otherwise the API answers with `403`. Before, read access was enough to become
  the owner of an element.
- Node labels and relation types have to match `^[A-Za-z][A-Za-z0-9_]{0,127}$`, as other types broke `mphf:build`.
- The token properties `hash`, `state` and `expirationDate` can not be written through the element endpoints.
- `PATCH`/`PUT`/`DELETE /{id}` take the element lock only after the access check, so callers without access can
  neither block edits nor learn from a `409` that an element exists.
- The Cypher path subset rejects the token property `hash` only for nodes which can be tokens (label `Token`, or no or
  a wildcard label); other nodes and relations can use properties named `hash`.
- Cypher path subset queries using internal properties, dynamic property access or a parameter as property map are
  rejected with `400`, are aborted by Neo4j after 30 seconds, and no longer reveal whether paths were removed due to
  missing access rights.
- Password and token hashes are no longer indexed into Elasticsearch.
- Logging in with an unknown user takes as long as with a known one, so response times do not reveal registered e-mail
  addresses.

## 0.1.36 - 2026-11-19
### Changed
- Update PHP from 8.5.12 to 8.5.13, closes [#548].

## 0.1.35 - 2026-11-16
### Added
- End-to-end tests covering the access to relations for all combinations of `OWNS` and `HAS_x_ACCESS` on the start and
  end node (directly, through a path and through a group), based on the new reference dataset scenario
  `security.relationAccessMatrix`, related to [#230].
- Document the access requirements of relations per operation in the access model.
- New test suite `tests/MetaTests` (`composer test:meta`) for tests which inspect the repository itself and need no
  running services, and a CI job `Meta Test` which has to pass before the unit test dependent jobs (end-to-end tests,
  example generation, server tests) start. It guards the generated relation access matrix tests (classes, test methods,
  data providers and tested pairs) and contains the check of the recordings' status codes, which was moved there from
  the end-to-end tests.

### Changed
- Update the reference dataset from 0.0.36 to 0.0.37, which adds the scenario `security.relationAccessMatrix`, related to
  [#230].
- `backup:load` is considerably faster for bigger backups: ETag cache invalidation is skipped while a backup is loaded
  (the cache is flushed at the end anyway), relations are no longer looked up again in the after-backup tasks, and
  the search access of relations is calculated starting from their start and end nodes. Loading a backup with about
  8.900 relations went from 9m37s to 3m47s.
- `backup:load` no longer aborts when a single relation file is broken (e.g. invalid JSON or an invalid id); the error is
  logged and printed, the relation is skipped and the import continues.
- The end-to-end tests which need a separate API instance (`anonymous-readonly-true`, `anonymous-readonly-false`) are
  now excluded by default in `tests/phpunit.end-to-end.xml.dist`, like the `command` group.
- Updated PHP, PNPM (docs), Go (ExprCli) and Dockerfile dependencies, closes [#540].
- Optimized Dockerfile, removed unused options, closes [#543].

### Fixed
- Updating (`PATCH`, `PUT`) or deleting a relation required update/delete access to both its start and its end node.
  It now requires update/delete access to the start node and only read access to the end node, which mirrors creating
  a relation, closes [#230].

## 0.1.34 - 2026-10-21
### Added
- Document recommended S3 lifecycle policy for the upload bucket, as a backstop for `cron:delete-expired-uploads`,
  closes [#480].

### Changed
- The anonymous user is now restricted to read-only (`GET`/`HEAD`) endpoints by default, plus a handful of
  endpoints that do not require authentication by design (`POST /token`, `POST /register`, `POST /search`); set
  the new `ANONYMOUS_USER_READONLY` environment variable to `false` to restore full anonymous write access, closes
  [#231].
- Update PHP from 8.5.11 to 8.5.12, closes [#526].
- Update PHP dependencies, related to [#526].

### Fixed
- Fix the published `docker-compose.yml` / `docker-compose.traefik.yml` (in the docs and on the installation page)
  using `../volumes/...` bind mounts instead of `./volumes/...`, closes [#521].
- Fix the release manifest's filename, which misspelled "in-toto" as "intoto" and omitted the repository name.
- The OpenAPI spec's `info.version` was a static value in its `root.json` fragment, never updated by a release;
  the release workflow now bumps it alongside the other version references, closes [#520].

## 0.1.33 - 2026-10-16
### Added
- Add a new documentation site, replacing the previous one, closes [#495]. Built with Astro, containerized with its own
  Docker image, and covered by its own CI pipeline (build, lint, spellcheck, Playwright e2e tests) and test suite.
- Every documentation page is now also available as plain Markdown (append `.md` to any page's URL), and the full
  site is indexed at `/llms.txt`, making the documentation directly consumable by LLMs and AI coding assistants.
- Add an OpenAPI / Swagger specification at `/swagger.json` (and per-schema pages under `/openapi-schema/`),
  generated from fragments and kept in sync with the actual recorded HTTP traffic. Each GitHub release now also
  attaches this spec as a standalone, versioned asset (`openapi-ember-nexus-api-<version>.json`).
- Integrate [BA Stamp](https://bastamp.com) blockchain timestamping into the release pipeline, closes [#515]. Each
  release now gets an in-toto attestation (`release-manifest-<version>.intoto.json`) covering the hashes of all
  other release assets, including the GitHub-generated source archives; its hash is submitted to BA Stamp as an
  optional, non-blocking step. A new scheduled workflow later attaches the anchored forensic packet (certificate,
  Merkle proof, and verification instructions) to the release once BA Stamp has processed it.
- Add configurable timeout for expression (Go Expr Lang) execution via `expression.timeoutInMilliseconds` (default
  5000ms), so a slow or runaway expression can no longer block a request indefinitely, closes [#482].
- Add dedicated `audit` log channel, always flushed regardless of request errors, logging `Group` node writes
  (`PUT`/`PATCH`/`DELETE`), access-denied requests, and calls to user/token endpoints, closes [#347].
- Log a notice when an element being deleted or updated is missing its MongoDB or Elasticsearch document, or (on
  delete) its S3 file.
- The `register.uniqueIdentifierRegex` configuration is now actually enforced on `POST /register`; it defaults to a
  loose email-shaped pattern, closes [#283].

### Changed
- Update the Go Expr Lang dependency and other Go dependencies used by the `expr-cli` binary, related to [#482].
- Update reference dataset to version 0.0.36.

### Fixed
- Bugfix: `POST /<uuid>` now answers `400` (not `404`) when the referenced parent is a relation the user has
  `CREATE` access to; `404` is reserved for a parent the user has no access to at all, including because it does not
  exist.
- Being a direct member of a `Group` (via `IS_IN_GROUP`) now also grants `CREATE` access to the group node itself,
  not just `READ`/`SEARCH` access, closes [#238].
- Deleting an element whose Elasticsearch document was already missing no longer fails with a 500 error.
- `backup:create` no longer fails entirely when an element's file is missing from S3; the file is now skipped and
  logged instead.

### Security
- `UPDATE`/`DELETE` access to a `Group` node now requires an explicit `OWNS` or `HAS_UPDATE_ACCESS`/
  `HAS_DELETE_ACCESS` relation to that group node; group membership alone no longer grants it, preventing any member
  from deleting or modifying the group.

## 0.1.32 - 2026-10-13
### Added
- Add file endpoints `GET`/`POST`/`PUT`/`DELETE /<uuid>/file` and resumable, chunked upload endpoints
  `POST`/`PATCH`/`DELETE`/`HEAD /<uuid>/upload`, backed by S3 / object storage, closes [#119].
- Add `ETag`, `If-Match`, `If-None-Match` and `If-Range` support to file endpoints, related to [#119].
- Add byte-range (`Range`/`Content-Range`) support to `GET /<uuid>/file`, related to [#119].
- Add `cron:update-ownership` command, recalculating direct group/user access after `OWNS`, `HAS_SEARCH_ACCESS` and
  `IS_IN_GROUP` relations change, closes [#438].
- Add taskfile.dev development environment into the API repository itself, closes [#461].
- Add S3 status check to healthcheck command, closes [#200]. Updated to display the S3 server variant as well, closes
  [#492].
- Add support to delete files in S3 / object storage through the `php bin/console database:drop` command, closes [#309].
- Add support to back up files in S3 / object storage through the `php bin/console backup:create` command, closes [#308].
- Verify file contents against the stored `file.hash.sha256` values during `php bin/console backup:load`; files with
  mismatching or missing hashes are skipped with a warning. Verification can be disabled with `--skip-verify`, related
  to [#119].
- Add support for `Content-Disposition` HTTP header, including transliteration of non-latin-characters, closes [#447].
- Store value `true` as placeholder for non-scalar properties in Neo4j. Does not change API responses, but is available
  for Neo4j based queries, e.g. to check whether a non-scalar property exists on the element.
- Add mimetype detection for multipart / chunked uploads.

### Changed
- Upgrade FrankenPHP to 1.12.1, related to [#457] and [#461].
- Upgrade PHP to 8.5.4, related to [#457] and [#461].
- Upgrade PHP dependencies, related to [#457] and [#461].
- Increase max post limit from 2 MB (PHP default) to 101 MiB, related to [#119].
- Change header `Access-Control-Allow-Headers` to `*`, due to growing number of supported headers.
- Change unsupported HTTP methods on existing routes to answer `405 Method Not Allowed` instead of `500`, and add a
  per-endpoint `Allow` header (including on `405` responses), related to [#119].
- Add `instance` (`urn:uuid:<request id>`) to every `problem+json` response, matching the request id used in logs and
  the Caddy `request_id`, related to [#119].
- Reduce CLI command log output: only printed when attached to a real terminal, notice level and up by default
  (`-v` for more).
- Remove the version string from CLI output in development mode.
- Rework the production Docker image so the compiled Symfony cache is no longer baked in at build time; it is
  regenerated from whatever configuration is mounted at container start, fixing stale configuration when
  `config/packages/ember_nexus.yaml` is overridden (`api-different-configuration`).
- Pin MinIO Docker images used in CI and local development instead of tracking `latest`.
- Pass required environment variables directly to unmounted API instances in CI / example-generation Docker Compose
  files, instead of relying on a mounted `.env` file.

### Removed
- **Breaking change**: Remove `POST /token`, `POST /register` and `POST /change-password` v1 request-body compatibility
  support. Only the current request body introduced in 2024 is accepted now.
- Remove queue `REBUILD_SEARCH_DOCUMENT`, replaced by the durable, dead-letter-backed `ELASTICSEARCH_UPDATE_OWNERSHIP`
  queue, related to [#438].

### Fixed
- Fix bug with deserialization of MongoDB documents.
- Fix priority race condition between the `If-Match` and `If-None-Match` event listeners: `If-Match` is now evaluated
  before `If-None-Match` when both are sent together (RFC 9110 Section 13.2.2). A failing `If-Match` combined with a
  matching `If-None-Match` used to incorrectly answer `304`/`412` from `If-None-Match` instead of the `412` that
  `If-Match` should give, related to [#119].
- Fix the `onCreatedByUser` access restriction (and the equivalent implicit rule used by `GET .../children`,
  `.../parents` and `.../related`) never actually matching, because the checked relation type (`CREATED_BY`) did not
  match the one actually created on element creation (`CREATED`).
- Fix the exception log line always missing its `detail` (e.g. the received/announced byte counts of a `408` request
  timeout), since it logged the always-empty `Exception::getMessage()` instead.
- Fix `Content-Type: text/html` being sent on `201 Created` responses, which have no body, closes [#475].
- Fix FrankenPHP worker threads only getting a 512 KiB stack instead of the system default 8 MiB, which could crash
  deeply recursive PHP code (e.g. `cache:clear` triggered over HTTP) with a stack overflow.

## 0.1.31 - 2026-02-10
### Changed
- Upgrade PHP to 8.5.2, closes [#448].

### Fixed
- Fix bad release 0.1.30, by fixing the CI, see [#454].

## 0.1.30 - 2026-02-03
### Changed
- Update dependencies, closes [#449].
- Change GitHub runners from buildjet to native - necessary due to outdated immages, related to [#353].

## 0.1.29 - 2025-12-31
### Added
- Add support for executing cron jobs in a plug-n-play ready fashion, closes [#433].

### Changed
- Get me endpoint returns status code 403 instead of 500, if anonymous user is missing. Related to [#415].

### Fixed
- Implement behavior in which the data payload of user registration endpoint is correctly normalized, fixes [#282].
- Specifying node and relation types which do not exist no longer crash the API, fixes [#416].
- Index endpoint no longer creates new nodes if the anonymous user is missing, fixes [#415].

## 0.1.28 - 2025-12-21
### Changed
- Optimize Docker image from 206 MB down to ~54MB, closes [#425].
- Upgrade to Symfony 7.4, closes [#421].
- Upgrade ExprCli to version 1.17.7, closes [#428].

## 0.1.27 - 2025-12-20
### Added
- Add favicon files.

### Changed
- Replace NGINX Unit with FrankenPHP, closes [#422].
- Upgrade PHP to 8.5.1, closes [#419] and [#423].
- Upgrade to Alpine 3.23, closes [#420].
- Command `backup:list` sorts backups by creation date, desc.

### Fixed
- Redis cache is cleared after backup load, closes [#339].

## 0.1.26 - 2025-11-17
### Changed
- Upgrade PHP to 8.4.14, closes [#414].

## 0.1.25 - 2025-09-27
### Added
- Add feature test case to validate post element behavior, closes [#403].

### Changed
- Upgrade PHP to 8.4.13, skipping 8.4.12, closes [#405].
- Refactored event listener configuration from YAML files to PHP attributes, closes [#406].

### Fixed
- Fix issue with deserializing array data from MongoDB which lead to exceptions.
- Created and updated properties in Elasticsearch now use correct datetime type and no longer plain text, closes [#408].

## 0.1.24 - 2025-09-20
### Added
- Add new polyglot search endpoint, closes [#109].
- Add support for parsing Cypher queries via ANTLR grammars, enabling advanced security checks without manual
  verification.
- Add support for expressions in Elasticsearch Query DSL and Element Hydration search steps using the library
  [Expr library](https://github.com/expr-lang/expr).
- Add `GET /graph-structure` endpoint.
- Increase general test coverage to 28.2% (lines) and 54.1% (classes), increase mutant score indicator for covered code
  to 91%, closes [#364]. Feature tests do not count towards code coverage.

### Changed
- Improve documentation.
- Upgrade Symfony and other PHP dependencies.

### Removed
- Removed old search endpoint logic. Existing search queries need to be adapted for the new search endpoint.

## 0.1.23 - 2025-08-16
### Changed
- Upgrade to Alpine 3.22, closes [#389].
- Upgrade PHP to 8.4.11, closes [#395].

### Fixed
- Post token endpoint returns status code 201 instead of 200, closes [#392].

## 0.1.22 - 2025-05-21
### Changed
- Upgrade PHP to 8.4.7, closes [#383].
- Upgrade PHP to 8.4.6, closes [#380].
- Fixed pecl mongodb to version 1.21.0 due to breaking changes in version 2.x.

### Fixed
- Fix bug in CI check upstream dependency NGINX Unit, closes [#384].

## 0.1.21 - 2025-03-22
### Added
- Add `CODEOWNERS` file, closes [#331].

### Changed
- Upgrade PHP to 8.4.5, closes [#377].

### Fixed
- Fix post release task regarding Originstamp certificates, closes [#373]

## 0.1.20 - 2025-03-05
### Added
- Increase general test coverage to 28.2% (lines) and 54.1% (classes), increase mutant score indicator for covered code
  to 91%, closes [#364]. Feature tests do not count towards code coverage.
- Add Docker build cache to CI/CD, closes [#352].
- Docker images used in CI/CD are getting rebuilt weekly, closes [#369].

### Changed
- Health state of production tests are getting printed in CI/CD, closes [#362].
- Mutant tests are now being executed on `buildjet-4vcpu-ubuntu-2204` to increase CI/CD speed.
- Enable Originstamp support, closes [#328].
- Upgrade upstream dependency NGINX Unit to 1.34.2, closes [#371].
- Update dependencies, related to [#371].

## 0.1.19 - 2025-02-22
### Changed
- Upgrade upstream dependency NGINX Unit to 1.34.1, closes [#356].
- Change method declaration from `self` to `static`, general improvement.

### Fixed
- Fix bad release 0.1.18 by upgrading `neo4j-php/Bolt` to version 7.2.3, closes [#361].

## 0.1.18 - 2025-02-16
### Changed
- Upgrade PHP to 8.4.4, closes [#348].
- Update dependencies, related to [#348].
- Update code style, related to [#348].
- Remove dev dependencies `roave/no-leaks` and `boesing/psalm-plugin-stringf` due to conflict with newer PHP versions,
  related to [#348].

## 0.1.17 - 2024-12-10
### Changed
- Upgrade to Alpine 3.21, closes [#350].

## 0.1.16 - 2024-11-06
### Added
- Improve error handling when request contains malformed JSON, closes [#343].

### Changed
- Upgrade PHP to 8.3.13, closes [#341].
- Change license from AGPL 3 to Source First License 1.1, closes [#345].

## 0.1.15 - 2024-10-12
### Changed
- Increase reference dataset version to 0.0.25.

### Fixed
- Fix pagination bug with the get index endpoint, where the total number of nodes was limited to the page size, and
  therefore always showed zero additional pages. Node count is now calculated correctly, closes [#338].

## 0.1.14 - 2024-10-07
### Added
- Add HTTP header `Access-Control-Expose-Headers`, closes [#336].

## 0.1.13 - 2024-10-02
### Changed
- Upgrade PHP to 8.3.12, skipping 8.3.11, closes [#332].
- Upgrade upstream dependency NGINX Unit to 1.33.0, closes [#333].

## 0.1.12 - 2024-08-04
### Changed
- Update versions of Neo4j used inside the CI, closes [#326].
- Upgrade PHP to 8.3.10, closes [#329].

## 0.1.11 - 2024-07-08
### Changed
- Upgrade PHP to 8.3.9, closes [#324].
- Upgrade Xdebug to 3.3.2.
- Remove deprecated php stan configuration.

## 0.1.10 - 2024-06-23
### Changed
- Upgrade Symfony and other PHP dependencies, closes [#322].

## 0.1.9 - 2024-06-09
### Changed
- Rework README.md, add shield labels.
- Fix LICENSE file.
- Upgrade PHP to 8.3.8, closes [#321].

## 0.1.8 - 2024-05-25
### Changed
- Upgrade to Alpine 3.20, closes [#315].
- Fix GetInstanceConfigurationTest and documentation for GetInstanceConfigurationController.
- Fix labels used in automatic GitHub issues, closes [#314].
- Fix CI version replace command, closes [#318].

## 0.1.7 - 2024-05-17
### Added
- Add `requestId` property to all logs to enable finding all logs made during a single request, closes [#306].

### Changed
- Change naming of internal variables to replace `Uuid` with `Id`, because the variables are already type hinted and
  `Id` emerged as a better convention in the ecosystem. Closes [#292].
- Server exceptions with the HTTP status code 500 will now always log their message.
- Upgrade PHP to 8.3.7, closes [#310].
- Update PHP dependencies, related to [#310].
- Feature tests use production docker build in CI, closes [#297].

### Fixed
- Fix wrong license identifier in Dockerfile, closes [#302].

## 0.1.6 - 2024-04-22
### Added
- Introduce simpler request bodies for endpoints `POST /change-password`, `POST /token` and `POST /register`. Old
  behavior can be disabled with the feature flag `featureFlag.280_OldUniqueUserIdentifierDisabled`. Closes [#280].
- Add first unit tests for controller, related to [#280].
- Enable PHP's strict type, closes [#284].
- Enable PHP Opcache extension, closes [#294].
- Add `brianium/paratest` as a parallel PHP Unit runtime, closes [#63].

### Changed
- In the case of server errors during requests in production environments, i.e. HTTP status code 500, the error message
  will be printed to the log.
- Update PHP dependencies.
- Upgrade remaining GitHub actions, required due to deprecation of Node 16, closes [#240].
- Upgrade PHP Unit to major version 10, related to [#63].

### Deprecated
- Original request body scheme of endpoints `POST /change-password`, `POST /token` and `POST /register` is deprecated,
  will be removed in version 0.2.0, part of [#280].

### Removed
- Remove leak test due to incompatibility with PHP Unit 10+, related to [#63].

## 0.1.5 - 2024-04-12
### Changed
- Upgrade upstream dependency NGINX Unit to 1.32.1, closes [#274].
- Upgrade PHP to 8.3.6, closes [#278] and [#272].

## 0.1.4 - 2024-03-10
### Added
- Add support for the `If-Match`-header, closes [#232].
- Add support for the `If-None-Match`-header, closes [#233].
- Add links in error endpoints to http.dev explaining the current error status code, closes [#267].
- Add documentation for the GET `error/500/internal-server-error` endpoint, closes [#251].

### Changed
- Increase reference dataset version to 0.0.24.
- Refactor parts of the Etag generation in order to make implementation of [#232] and [#233] easier.

### Fixed
- Fix controller example tests for put element and patch element endpoints, uncovered in [#233].

## 0.1.3 - 2024-03-04
### Changed
- Update NGINX Unit build steps in Dockerfile, replace Mercurial repo with new GitHub repo. Closes [#261].
- Streamline documentation, closes [#263].

### Removed
- Remove supervisord and its dependencies like Python. Logs are directly sent to stderr. Closes [#244].

## 0.1.2 - 2024-02-28
### Changed
- Upgrade most GitHub actions, required due to deprecation of Node 16, relates to [#240].
- Increase feature test timeout from 10 to 15 minutes.
- Upgrade PHP to 8.3.3, closes [#253].
- Upgrade upstream dependency NGINX Unit to 1.32.0, closes [#254].
- Upgrade dependencies, closes [#257].
- Add environment variable `COMPOSER_ALLOW_SUPERUSER=1` in release action to fix image build, fixes [#259].

## 0.1.1 - 2024-01-27
### Added
- Add `/.well-known/security.txt` endpoint, documentation for it and (disabled) file check on container startup which
  will crash the container intentionally if the file is missing. Check will be enabled with the release of version
  0.2.0, see also [#225]. Closes issue [#131].
- Add HTTP header `Etag` to GET responses of element and collection endpoints, closes [#88].
- Add `beste/psr-testlogger` for creating easier unit tests, related to [#88].

### Changed
- Constants are changed to contain type declarations, closes [#211].
- Remove timeout from PHP-tasks, closes [#220]. CI timeouts still apply.
- Upgrade PHP to 8.3.2, closes [#236]. Skips interim PHP version 8.3.1, which was tracked in [#223].
- Enable `composer mess` in CI due to fixed upstream issue, closes [#203].
- Enable PHP CS Fixer rule `self_accessor`, which prefers `self` over the element's class name.
- Change value of HTTP header `X-Powered-By` to `Ember Nexus API`.
- Move configuration files and scripts out of root folder, closes [#237].
- Replace flysystem AWS with `async-aws/s3`, closes [#235].
- Upgrade dependencies.

### Fixed
- Fix monospace font in documentation (graph renderings), closes [#152].
- Fix bug where updated timestamps where not updated when they already where set to a value.

## 0.1.0 - 2023-12-16
### Added
- Add documentation and automatic documentation tests for endpoint DELETE `/token`, closes [#208].
- Add command `token:revoke`, closes [#59].

### Changed
- **Switch license to AGPL-3.0-only, closes [#215].**
- Remove commented and unused code, configuration etc., closes [#168].
- Remove test CI triggers "pull_request" and "fork", closes [#216].
- Rename command `user:token:create` to `token:create`, related to [#59].
- Tokens cached by Redis now automatically expire within 30 minutes or as their expiration date is reached, part of [#59].

### Fixed
- Deleting tokens now deletes the correct token from Redis, fixes [#186].
- Add missing feature tests, related to [#168].
- Fix bug where datetime-similar properties could not be correctly returned to the user, uncovered during [#59].

## 0.0.38 - 2023-12-08
### Added
- Add documentation and automatic example generation for healthcheck command, closes [#184].
- Add 401 error case for the GET /me endpoint, closes [#190].
- Add parameters `page` and `pageSize` to documentation of collection endpoints, closes [#189].

### Changed
- Rename `_PartialUnifiedCollection` to `_PartialElementCollection`, closes [#187].
- All CI tasks are configured to have timeouts, closes [#201].
- Upgrade dependencies, e.g. Symfony to 7.0 and intermediate Neo4j PHP dependencies as far as possible.
- Deactivate `composer mess` in CI due to upstream issue, tracked in [#203].
- Upgrade to Alpine 3.19, closes [#205].

### Fixed
- Fix logic to detect readable relations between user and group elements, fixes [#188].
- Uncommented and fixed assertions in feature tests, related to [#188].

## 0.0.37 - 2023-11-24
### Changed
- Move code to expire deleted tokens from Redis into separate event listener, closes [#111].
- Upgrade PHP to 8.3.0, closes [#191].
- Add parameter `--ignore-platform-req=php` to CI jobs.
- Add env variable `PHP_CS_FIXER_IGNORE_ENV=1` in cs:list CI job.

## 0.0.36 - 2023-10-29
### Added
- Add explicit feature tests for parents, children and related endpoints to (not) include non-OWNS-relations, related
  to [#163].

### Changed
- Update readme and docker image labels.
- Increase reference dataset version to 0.0.16, skipped 0.0.15 and 0.0.14 due to erroneous releases.
- Upgrade PHP to 8.2.12, closes [#176].
- Upgrade PHP dependencies and upgrade feature tests to use Neo4j 5.13.

### Fixed
- Fix index endpoint to include elements which are directly owned or are accessible. Fixes [#163].

## 0.0.35 - 2023-10-26

## 0.0.34 - 2023-10-26
### Added
- New releases include two new labels, 'major.minor' and 'major'. Closes [#151].
- Release action will now update version string in documentation automatically.

## 0.0.33 - 2023-10-25
### Added
- Add diverse unit tests.
- Add timeout to some GitHub Action jobs.
- Command examples are now automatically checked.
- More commands are documented.
- Add git and ssh to development Docker image.
- Add GET /me endpoint and associated documentation, examples and tests. Closes [#142].
- Add GET /token endpoint (again), this time finished. Closes [#72].

### Changed
- Rename term "session" to "token", closes [#145].
- Finalise documentation for the POST /token endpoint, closes [#49].
- Implement changes from [#161], closes it.
- Improve documentation, closes [#162].
- Elements in endpoint get index are now sorted via the element's id.
- Relations in collection endpoints are sorted by their id as well.
- Upgrade upstream dependency NGINX Unit to 1.31.1, closes [#171].

### Fixed
- Property normalization is now standardized across endpoints, and uses events. Closes [#166].
- Implement changes from [#161].
- Fix id and link properties in parents, children and related endpoints are wrong, closes [#164].

## 0.0.32 - 2023-09-30
### Added
- Add POST /change-password endpoint, including tests and documentation. Closes [#121].

### Changed
- Increase reference dataset version to 0.0.11, skipped 0.0.10.
- Change default anonymous user to `2d376349-c5e2-42c8-8ce0-d6f525256cf7`.
- Upgrade PHP to 8.2.11.

### Removed
- Test command, closes [#138].

### Fixed
- Backup will only load JSON files, before that every file was tried to be loaded.

## 0.0.31 - 2023-09-26
### Added
- Add healthcheck command.
- Add healthcheck command in Docker image, closes [#106].
- Add feature test to test that tokens not owned by any user are invalid, closes [#118].
- Add feature test to test that tokens owned by two or more users are invalid as well, closes [#118].

### Changed
- Increase reference dataset version to 0.0.9.
- Upgrade MongoDB version from 6.x to 7.x in Docker Compose examples.
- Move `guzzlehttp/guzzle` to production dependency, as it is required by healthcheck.
- Change test CI runner of feature test jobs to ubuntu-latest in order to reduce CI cost.
- Feature test CI is back to using 4 vCPUs, although one of the 4 test scenarios is removed to save costs.

## 0.0.30 - 2023-09-20

## 0.0.29 - 2023-09-17
### Added
- Add new type of feature tests which check that the examples in the documentation are up-to-date, closes [#116].
- Add WebDAV HTTP methods to the allowed HTTP method lists.
- Add 'Example Generation Test' to CI.
- Enable phpstan rule for enforcing [safe functions](https://github.com/thecodingmachine/safe), closes [#55].
- Add PHP Mess Detector, closes [#114].
- Set configuration framework.disallow_search_engine_index explicitly to false to disable the HTTP tag X-Robots-Tag,
  closes [#123].

### Changed
- NGINX Unit strips all cookie headers from responses, closes [#124].

### Fixed
- Software version is now correctly set in final Docker images, fixes [#115].

## 0.0.28 - 2023-09-14
### Added
- Add feature test for GET `/token` endpoint
- Add feature test for POST `/token` endpoint
- Add feature test for DELETE `/token` endpoint

### Changed
- Increase reference dataset version to 0.0.8.
- **Switch license to GPL-3.0-only.**

## 0.0.27 - 2023-09-02
### Changed
- Upgrade upstream dependencies PHP to 8.2.10 and NGINX Unit to 1.31.
- Unknown routes are handled by a custom problem handler (404).

## 0.0.26 - 2023-09-02
### Added
- Add assertions to test identical headers in HEAD and GET requests automatically.

### Changed
- Hotfix.

## 0.0.25 - 2023-08-31
### Added
- Add CI workflow to check for upstream Alpine updated.
- Add supervisord to combine all relevant logs and publish to docker logs.
- Add endpoint DELETE `/token`.

### Changed
- **Note**: This release is broken.
- Improve documentation.
- Change PHP CS ruleset such that global objects are always imported.
- Rework exception and logging.

## 0.0.24 - 2023-08-21
### Changed
- Improve CI/CD.
- Upgrade PHP to 8.2.9.

## 0.0.23 - 2023-08-16
### Changed
- Change CI to support multi arch Docker image builds.

## 0.0.22 - 2023-08-15
### Fixed
- Fix labels in new compressed production Docker image.

## 0.0.21 - 2023-08-15
### Changed
- Optimize Docker image layer count.

## 0.0.20 - 2023-08-15
### Added
- Add POST '/token' endpoint.
- Add expiration date to tokens.

### Changed
- Reword application configuration, via internal Symfony bundle.
- Switch datetime format from temporary string type to datetime.
- Change default JSON encoding options.
- Replaced configuration, documentation WIP.
- Rework event system.

### Fixed
- Fix [#22].

## 0.0.19 - 2023-08-10
### Added
- Add `/instance-configuration` endpoint for retrieving instance specific configurations.
- Add `charset=utf-8` property in response headers.

### Changed
- Change theme colors in documentation, update favicon.
- Update dependencies.
- Enhance API endpoint documentation.
    - Get element endpoint.
    - Get index endpoint.
- Update docker-compose.yml for local deployment.
- Disable NGINX Unit version in response header, see
  [commit](https://github.com/nginx/unit/commit/1a485fed6a8353ecc09e6c0f050e44c0a2d30419).
- Disabled PHP version in response header.
- Split services.yaml file into smaller ones for easier customization.

## 0.0.18 - 2023-07-20
### Changed
- Upgrade PHP to 8.2.8.

## 0.0.17 - 2023-07-09
### Changed
- Test.

## 0.0.16 - 2023-07-02
### Added
- Add command descriptions.

### Fixed
- Fix phpstan, psalm and code style problems.
- Fix pagination problem in GetChildrenController, GetParentsController, GetRelatedController.

## 0.0.15 - 2023-07-01
### Added
- Add PHP ZIP extension.
- Add backup:fetch command.

### Changed
- Feature tests are now loaded from ember-nexus/reference-dataset directly.

### Fixed
- Fixed NGINX Unit upstream dependency check action, will no longer return empty strings as version numbers.

## 0.0.14 - 2023-06-12
### Added
- Upgrade PHP to version 8.2.7, fixes issue [#8].
- Upgrade NGINX Unit to version 1.30.
- Update "Check upstream dependency - Nginx Unit" action from nginx/unit to unit.

## 0.0.13 - 2023-05-30
### Added
- Add header `Access-Control-Allow-Headers: Authorization` to all responses.

## 0.0.12 - 2023-05-28
### Added
- Improve post search endpoint, documentation.

## 0.0.11 - 2023-05-28
### Added
- Add PHP sockets extension, upgrade PhpAmqpLib.
- Improve post search endpoint, add documentation.

## 0.0.10 - 2023-05-27
### Fixed
- Fix create relation elements.

## 0.0.9 - 2023-05-27
### Added
- Fix ElementPostCreateEventListeners.

## 0.0.8 - 2023-05-26
### Added
- Add PHP intl extension.
- Add support for RabbitMQ.
- Partly refactor of the event system.
- WIP calculate users and groups with search access, store result in Elasticsearch itself.

## 0.0.7 - 2023-05-18
### Added
- Rework PostIndexController, DeleteElementController, PatchElementController and PutElementController.
- Update PHP dependencies.
- Add endpoint feature tests, prefixed with `e`.

## 0.0.6 - 2023-05-15
### Added
- Refactor security tests.
- Add placeholder controllers for WebDAV HTTP methods.
- Add placeholder controllers for file controllers.
- Add PostElementController.
- Refactor security tests of scenario 1.
- Fix table overflow issue in documentation.
- Rework GetChildrenController, GetParentsController, GetRelatedController and PostElementController.

## 0.0.5 - 2023-05-13
### Added
- Database connection strings are now configurable via environment variables.
- Redis is now used.
- Add `user:create` command.
- Add `user:session:create` command.
- Update dependencies.
- Rework several commands.
- Token management now uses Redis.
- Remove Twig from production requirements, as it is not used.
- Add security test cases, part of feature tests.
- Upgrade to PHP 8.2.6.
- Upgrade to Alpine 3.18.
- Remove templates from Dockerfile.

## 0.0.4 - 2023-04-22

## 0.0.3 - 2023-04-21

## 0.0.2 - 2023-04-21

## 0.0.1 - 2023-04-21
### Added
- CI/CD
- Dockerfile for [Nginx Unit](https://unit.nginx.org/)

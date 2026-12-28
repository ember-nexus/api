# CLAUDE.md

Ember Nexus API (PHP/Symfony on FrankenPHP, Neo4j, Elasticsearch, MongoDB, Redis, S3). Docs have their own
`docs/CLAUDE.md`. There is no PHP on the host: everything runs in the `api` container of `tools/docker-compose.yml`
(`docker compose -f tools/docker-compose.yml exec -T api <cmd>`).

## Where commands live

- `composer.json` scripts: everything PHP (`test:unit`, `test:meta`, `test:end-to-end*`, `test:example-generation-*`,
  `test:server`, `cs:list`, `psalm`, `phpstan`, `mess`).
- `taskfile.yml`: everything around containers, docs and Go (`dev:up`, `test:quick`, `test:unit:go:*`,
  `docs:check:*`, `docs:swagger:generate`).

## Test costs, cheapest first

| Cost    | What                                                                                                              |
| ------- | ----------------------------------------------------------------------------------------------------------------- |
| seconds | `test:unit` (~25 s), `test:meta` (<1 s), `cs:list`, `psalm`, `phpstan`, `mess`, `task docs:check:swagger`, Go unit tests |
| minutes | example generation (controller ~2 min, command ~2 min, each needs a DB prepare), `docs:check:all` (~8 min), end-to-end (~12 min) |
| slow    | `bin/test-server` (needs images `api:dev` and `api:prod`), image builds                                          |

Run the cheap ones first and together; a 12 minute e2e run on top of a red `cs:list` is wasted. Run only what the change
touches (`--filter`, a single test file) while iterating, the full set once at the end.

## Often overlooked (all of these were red at the end of a green-looking session)

- **Meta tests** check the repository itself, including the recordings. Hand written or stale headers in
  `tests/Recordings` failed 54 of them (`Allow-Headers: *`).
- **`composer mess` (phpmd)** is not part of `test:unit`; it caught NPath violations only at the very end. Suppress with
  the existing quoted style `@SuppressWarnings("PHPMD.NPathComplexity")`, do not restructure code for it.
- **php-cs-fixer** has a custom rule that moves exception factories to the end of constructors, which breaks positional
  `new Service(...)` calls in unit tests. Run `cs:list` after adding a constructor argument.
- **Recordings are tests.** `tests/Recordings` is compared against live responses by the example generation tests and
  feeds `docs/src/data/swagger.json`. After touching one: regenerate (`FIX_CONTROLLER_OUTPUT=1` /
  `FIX_COMMAND_OUTPUT=true`), run the suite again without the flag on a fresh DB, then `task docs:swagger:generate`.
  Revert files whose diff is only timestamps, ids or Elasticsearch scores.
- **Docs e2e tests hard code the first and last page of each category**
  (`docs/tests/e2e/cross-group-navigation.spec.ts`); adding a page or endpoint at the end breaks them. Spellcheck
  (cspell) also covers new pages.
- **A new Go extension can pass alone and still fail the image link**: two extensions both exported `info` and the
  full FrankenPHP build failed on the duplicate C symbol. Use unique export names.
- **Expr functions are documented and inventoried.** After adding or changing a function in `lib/Expr/options.go`, run
  `task expr:inventory:generate` and document it with `<ExprSignature>`, an **Errors** paragraph and `<ExprExample>`
  on the Expr pages; `task test:unit:go:expr` runs every documented example. The docs build compiles `lib/Expr` to
  WebAssembly for the playground, so the docs container needs Go and the `/lib/Expr` mount (rebuild it after pulling).
- **Workers have their own Go module** `lib/Workers` (pure Go, matching and the weighted round robin) plus the glue
  extension `lib/Workers/extension` (PHP namespace `EmberNexus\Workers`, exports prefixed `workers…`). Tests:
  `task test:unit:go:workers`. The e2e and example generation containers mount `tests/EndToEndTests/jwt` as the key
  folder; the worker scenario of the reference dataset needs a release before CI can run those tests.
- Groups `anonymous-readonly-*` and the different-configuration suites need extra API containers that exist only in CI.

## Database state

- End-to-end tests run in parallel and share all data. A test which successfully writes or deletes something global,
  e.g. the stored schema of a built-in type, gets `#[Group('serial')]` (on the method, to keep the group small); it then
  runs one at a time after the parallel tests, together with the group `command`, without a new database prepare.
- `bin/test-end-to-end-prepare` drops all databases and loads the reference dataset (`REFERENCE_DATASET_VERSION` in
  `.env`). Never pipe its output to `/dev/null`: when it failed silently, later suites ran against the wrong data.
- Tests under `tests/EndToEndTests/Endpoint` consume fixtures, a second run without prepare fails more tests.
- `bin/test-end-to-end-command-prepare` also deletes `var/backup/*` and refuses to run unless
  `BACKUP_FOLDER_CAN_BE_RESET` is set (any value, pass it with `-e` to `docker compose exec`). Setting it is fine in
  the dev repo.
- Once a long-lived dev Neo4j reported dozens of stale labels (`Mig…`, `Vec…`) after `database:drop`; every schema sync
  turned them into schemas and polluted `GET /schema` and the graph structure recordings. The cause was not found
  (a fresh container does not list unused labels). `database:drop` now warns when types remain after deleting all
  nodes; if you see the warning, or recordings contain types nobody created, run `task dev:neo4j:reset`.

## Docker

- The FrankenPHP/Go stage is the expensive part (10-15 min). Iterate with the cheap targets:
  `--target frankenphp_extensions` (generator only) and `--target frankenphp_extensions_check` (cgo compile and vet,
  seconds when cached), then one full build.
- `docker build .` fails with a permission error from the root-owned `tools/volumes`; build from a trimmed copy of
  the context (`docker/` and `lib/` are enough for the `development` target).
- All Expr code is one Go module, `lib/Expr`: the shared compile/parameter handling, the rule engine with the embedded
  `EmberNexus\Expr` extension (`lib/Expr/extension`, schema rules) and `lib/Expr/cmd/expr-cli`, the killable sandbox
  for expressions of users (search queries). Go tests: `task test:unit:go:expr`.

## Working agreements

- Never commit, push or run other git write commands unless asked.
- Start long runs in the background and wait for the notification instead of polling; write their output to a file.
- Prefer minimal fixes over refactors made only to satisfy static analysis.

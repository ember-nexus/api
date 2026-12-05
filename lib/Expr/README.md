# Expr

Everything around [Expr](https://expr-lang.org) expressions in Ember Nexus, in one Go module: one version of Expr and
the same handling of expressions wherever they are evaluated.

* `expr.go` - the shared code: `Compile` (type check against the parameters, `nil` parameters are checked as objects),
  `Run`, `DecodeJSON` and `NormalizeNumbers` (integers stay integers on their way through JSON, so `%` works and PHP
  floats like `1.0` stay floats). Every evaluator uses it, also the playground (`cmd/expr-wasm`).
* `options.go` - `Options(settings)`, the one place where the functions of Ember Nexus are registered, so that rules,
  search expressions and the playground get the same set (`SearchOptions` adds the test function `sleep` of
  `expr-cli`). `Settings.MaxGeoPositions` limits the positions per call of a geo function (PHP:
  `expression.maxGeoPositions`, passed with every request).
* `geo.go`, `geodesic.go` - the geo functions (`geoPoint`, `geoDistance`, `geoContains`, ...): GeoJSON in and out,
  validation and planar predicates with [simplefeatures](https://github.com/peterstace/simplefeatures) (pure Go, its
  cgo package `geos` is not used), geodesic measurements on a sphere. Documented on the reference page "Geo
  functions".
* `inventory.go`, `cmd/expr-inventory` - the inventory of builtins, functions (with their signatures) and operators,
  committed as `docs/src/data/expr/inventory.json`, which the documentation reads. `inventory_test.go` fails when it is
  outdated (`task expr:inventory:generate` rewrites it), `docs_test.go` fails when a function is not documented, a
  documented function does not exist or a documented example (`<ExprExample>` in `docs/src/data/pages`) does not return
  its documented result.
* `cmd/expr-wasm` - the engine of the playground of the documentation, compiled to WebAssembly by
  `docs/scripts/build-expr-wasm.mjs` during the docs build (not committed).
* `engine.go` - the rule engine for schemas: evaluates a list of expressions with shared parameters, caches compiled
  programs (LRU, keyed by expression and the kinds of the top level parameters, since Expr type checks against them),
  supports a timeout and stopping after the first expression which does not return `true`.
* `cmd/expr-cli` - the sandbox for expressions of users (e.g. of search queries): one process per evaluation, which the
  API kills on timeout (`App\Service\ExpressionService`). It adds the function `sleep(ms)`, which only exists to test
  that timeout.
* `extension/` - the FrankenPHP extension (own Go module, it needs cgo and FrankenPHP), PHP namespace `EmberNexus\Expr`.
  JSON in, JSON out: `evaluate(string $request): string`, `reset(): void` and `cacheInfo(): string`. The PHP side is
  `App\Service\Schema\EmbeddedExpressionService`, used by `SchemaRuleService`. Rules are written by administrators, so
  they run in process: no process start, no compilation per request.

## Limits

Expr can not interrupt a running program. A timeout of the engine therefore abandons the evaluation, the goroutine ends
when the program ends; Expr bounds the work of a program with its memory budget and node limit. Untrusted expressions
use `expr-cli`, whose process can be killed. The names of the exports of the extension are global C symbols once the
extension generator ran, so they must not collide with the ones of other extensions (e.g. `info` of `EmberNexus\Mphf`).
The `//export_php:` directives of the extension are not gofmt formatted on purpose, the generator needs them as they are.

## Development

```sh
task test:unit:go:expr                                                  # pure Go (shared code, engine, expr-cli, docs checks), seconds
task expr:inventory:generate                                            # after adding or changing a function
docker build -f docker/api/Dockerfile --target frankenphp_extensions .  # extension generator accepts the sources
docker build -f docker/api/Dockerfile --target frankenphp_extensions_check .  # + cgo compile and vet of the extensions
```

The last two do not compile FrankenPHP and are cached up to the `lib/` copy steps.

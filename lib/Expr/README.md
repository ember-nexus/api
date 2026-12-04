# Expr

Everything around [Expr](https://expr-lang.org) expressions in Ember Nexus, in one Go module: one version of Expr and
the same handling of expressions wherever they are evaluated.

* `expr.go` - the shared code: `Compile` (type check against the parameters, `nil` parameters are checked as objects),
  `Run`, `DecodeJSON` and `NormalizeNumbers` (integers stay integers on their way through JSON, so `%` works and PHP
  floats like `1.0` stay floats). Every evaluator uses it, a later Expr playground (WASM) is meant to import it as well.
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
task test:unit:go:expr                                                  # pure Go (shared code, engine, expr-cli), seconds
docker build -f docker/api/Dockerfile --target frankenphp_extensions .  # extension generator accepts the sources
docker build -f docker/api/Dockerfile --target frankenphp_extensions_check .  # + cgo compile and vet of the extensions
```

The last two do not compile FrankenPHP and are cached up to the `lib/` copy steps.

# ExprRules

Evaluates the rules of schemas, [Expr](https://expr-lang.org) expressions, inside of the API process.

* `engine.go` - the pure Go engine: evaluates a list of expressions with shared parameters, caches compiled programs
  (LRU, keyed by expression and the kinds of the top level parameters, since Expr type checks against them), supports a
  timeout and stopping after the first expression which does not return `true`.
* `extension/` - the FrankenPHP extension (own Go module), PHP namespace `EmberNexus\Expr`. JSON in, JSON out:
  `evaluate(string $request): string`, `reset(): void` and `cacheInfo(): string`. The PHP side is
  `App\Service\Schema\EmbeddedExpressionService`, used by `SchemaRuleService`.

Compared to `lib/ExprCli`, which sandboxes expressions of users in a process per call (and stays the way to run
untrusted expressions, e.g. of search queries, since a process can be killed on timeout), the engine is meant for
expressions which administrators wrote: no process start, no compilation per request.

## Limits

Expr can not interrupt a running program. A timeout therefore abandons the evaluation, the goroutine ends when the
program ends; Expr bounds the work of a program with its memory budget and node limit. The names of the exports of the
extension are global C symbols once the extension generator ran, so they must not collide with the ones of other
extensions (e.g. `info` of `EmberNexus\Mphf`).

## Development

```sh
task test:unit:go:expr-rules                                            # pure Go, seconds
docker build -f docker/api/Dockerfile --target frankenphp_extensions .  # extension generator accepts the sources
docker build -f docker/api/Dockerfile --target frankenphp_extensions_check .  # + cgo compile and vet of the extensions
```

The last two do not compile FrankenPHP and are cached up to the `lib/` copy steps.

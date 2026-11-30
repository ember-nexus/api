<?php

declare(strict_types=1);

// Stub of the `EmberNexus\Expr` PHP extension (lib/ExprRules/extension), for static analysis only. It is referenced by
// PHPStan (scanFiles) and Psalm (stubs) and is not loaded at runtime.

namespace EmberNexus\Expr;

/**
 * Evaluates the expressions of a JSON request, `{"expressions": [string], "parameters": {...}, "timeoutMs": int,
 * "stopOnNotTrue": bool}`, and returns the JSON response, `{"results": [{"value": mixed} | {"error": string, "kind":
 * string}], "error": string}`. Never throws.
 */
function evaluate(string $request): string
{
}

/**
 * Drops all compiled programs.
 */
function reset(): void
{
}

/**
 * JSON: entries, capacity, hits, misses, evictions of the cache of compiled programs.
 */
function cacheInfo(): string
{
}

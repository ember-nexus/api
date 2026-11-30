// Package exprext exposes the rule engine of lib/ExprRules to PHP as the functions of the `EmberNexus\Expr` namespace.
//
// The package is a FrankenPHP extension: the `expr.go` source file is the input of the extension generator (done in
// the Docker build, see docker/api/Dockerfile), which generates the C glue next to it.
//
// The whole interface is JSON in, JSON out, so that PHP and Go share no memory: a request holds the expressions and
// their parameters, the response one result per evaluated expression, see the package github.com/ember-nexus/api/lib/ExprRules.
// Compiled programs live in one process wide cache. Every export recovers from panics and answers with an error
// response.
//
//export_php:namespace EmberNexus\Expr
package exprext

// #include <Zend/zend_types.h>
import "C"
import (
	"encoding/json"
	"fmt"
	"unsafe"

	"github.com/dunglas/frankenphp"

	exprrules "github.com/ember-nexus/api/lib/ExprRules"
)

var engine = exprrules.NewEngine(exprrules.DefaultCacheSize)

func str(s string) unsafe.Pointer { return frankenphp.PHPString(s, false) }

func failure(message string) string {
	b, _ := json.Marshal(exprrules.Response{Results: []exprrules.Result{}, Error: message})
	return string(b)
}

// evaluate runs the expressions of a JSON request (`{"expressions": [...], "parameters": {...}, "timeoutMs": 0,
// "stopOnNotTrue": false}`) and returns the JSON response (`{"results": [{"value": ...} | {"error": "...", "kind":
// "..."}], "error": "..."}`).
//
//export_php:function evaluate(string $request): string
func evaluate(request *C.zend_string) (ret unsafe.Pointer) {
	defer func() {
		if r := recover(); r != nil {
			ret = str(failure(fmt.Sprintf("panic in evaluate: %v", r)))
		}
	}()
	return str(string(engine.EvaluateJSON([]byte(frankenphp.GoString(unsafe.Pointer(request))))))
}

// reset drops all compiled programs.
//
//export_php:function reset(): void
func reset() {
	defer func() { _ = recover() }()
	engine.Reset()
}

// cacheInfo returns the statistics of the program cache as JSON: entries, capacity, hits, misses, evictions.
//
//export_php:function cacheInfo(): string
func cacheInfo() (ret unsafe.Pointer) {
	defer func() {
		if r := recover(); r != nil {
			ret = str("{}")
		}
	}()
	b, err := json.Marshal(engine.Stats())
	if err != nil {
		return str("{}")
	}
	return str(string(b))
}

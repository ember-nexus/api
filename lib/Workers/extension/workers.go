// Package workersext exposes the workers of lib/Workers to PHP as the functions of the `EmberNexus\Workers` namespace.
//
// The package is a FrankenPHP extension: the `workers.go` source file is the input of the extension generator (done in
// the Docker build, see docker/api/Dockerfile), which generates the C glue next to it.
//
// The state, i.e. the set of workers with their type map and the state of the weighted round robin, lives in the Go
// process and is shared by all PHP threads of the container. Everything which crosses the boundary is JSON. Rules are
// evaluated with an engine of lib/Expr of its own, so that they do not compete with the rules of schemas for the
// cache of compiled programs; this package is the only place which knows both modules.
//
// The exported functions have a unique prefix (workers…): the exports of all extensions end up as C symbols in the one
// binary, and two extensions with an export of the same name (e.g. `load` or `version`) fail the link.
//
// export_php:namespace EmberNexus\Workers
package workersext

// #include <Zend/zend_types.h>
import "C"
import (
	"encoding/json"
	"fmt"
	"unsafe"

	"github.com/dunglas/frankenphp"

	emberexpr "github.com/ember-nexus/api/lib/Expr"
	"github.com/ember-nexus/api/lib/Workers/workers"
)

var matcher = workers.NewMatcher(exprEvaluator{engine: emberexpr.NewEngine(emberexpr.DefaultCacheSize)})

// exprEvaluator evaluates the rules of workers with Expr.
type exprEvaluator struct{ engine *emberexpr.Engine }

func (e exprEvaluator) Evaluate(expressions []string, parameters map[string]any, timeoutMs int) []workers.RuleResult {
	response := e.engine.Evaluate(emberexpr.Request{
		Expressions: expressions,
		Parameters:  emberexpr.NormalizeParameters(parameters),
		TimeoutMs:   timeoutMs,
	})
	results := make([]workers.RuleResult, 0, len(response.Results))
	for _, result := range response.Results {
		switch {
		case result.Error != "":
			results = append(results, workers.RuleResult{Error: result.Kind + ": " + result.Error})
		default:
			results = append(results, workers.RuleResult{Value: string(result.Value) == "true"})
		}
	}
	return results
}

func str(s string) unsafe.Pointer { return frankenphp.PHPString(s, false) }

func encode(value any) string {
	b, err := json.Marshal(value)
	if err != nil {
		return `{"error":"response could not be encoded"}`
	}
	return string(b)
}

func failure(message string) string { return encode(map[string]any{"error": message}) }

// workersLoad replaces the workers with the ones of the JSON request (`{"version": 12, "internalTypes": [...], "workers":
// [...]}`), unless this version is loaded already. Answers `{"version": 12, "workers": 3}` or `{"error": "..."}`.
//
// export_php:function workersLoad(string $request): string
func workersLoad(request *C.zend_string) (ret unsafe.Pointer) {
	defer func() {
		if r := recover(); r != nil {
			ret = str(failure(fmt.Sprintf("panic in workersLoad: %v", r)))
		}
	}()
	decoded, err := workers.DecodeLoadRequest([]byte(frankenphp.GoString(unsafe.Pointer(request))))
	if err != nil {
		return str(failure(err.Error()))
	}
	if err := matcher.Load(decoded); err != nil {
		return str(failure(err.Error()))
	}
	return str(encode(map[string]any{"version": matcher.Version()}))
}

// workersMatch decides which workers get a job for an event. The request is `{"version": 12, "event": "postUpdate",
// "elementType": "File", "mode": "", "parameters": {...}, "timeoutMs": 0, "probeOnly": false}`. If the loaded workers have another
// version the answer is `{"needsReload": true}` and the caller has to call load first.
//
// export_php:function workersMatch(string $request): string
func workersMatch(request *C.zend_string) (ret unsafe.Pointer) {
	defer func() {
		if r := recover(); r != nil {
			ret = str(failure(fmt.Sprintf("panic in workersMatch: %v", r)))
		}
	}()
	var decoded workers.MatchRequest
	if err := emberexpr.DecodeJSON([]byte(frankenphp.GoString(unsafe.Pointer(request))), &decoded, false); err != nil {
		return str(failure("invalid request: " + err.Error()))
	}
	return str(encode(matcher.Match(decoded)))
}

// workersPickPriority is the weighted round robin of the endpoint next: the request is `{"worker": "<id>", "order":
// ["high", "normal", "low"], "weights": {...}, "nonEmpty": ["normal"]}`, the answer `{"priority": "normal"}`, which is
// empty if all queues are empty.
//
// export_php:function workersPickPriority(string $request): string
func workersPickPriority(request *C.zend_string) (ret unsafe.Pointer) {
	defer func() {
		if r := recover(); r != nil {
			ret = str(failure(fmt.Sprintf("panic in workersPickPriority: %v", r)))
		}
	}()
	var decoded struct {
		Worker   string         `json:"worker"`
		Order    []string       `json:"order"`
		Weights  map[string]int `json:"weights"`
		NonEmpty []string       `json:"nonEmpty"`
	}
	if err := json.Unmarshal([]byte(frankenphp.GoString(unsafe.Pointer(request))), &decoded); err != nil {
		return str(failure("invalid request: " + err.Error()))
	}
	nonEmpty := map[string]bool{}
	for _, priority := range decoded.NonEmpty {
		nonEmpty[priority] = true
	}
	return str(encode(map[string]any{"priority": matcher.Selector().Pick(decoded.Worker, decoded.Order, decoded.Weights, nonEmpty)}))
}

// workersVersion returns the version of the loaded workers, -1 if none were loaded in this process yet.
//
// export_php:function workersVersion(): int
func workersVersion() int64 {
	return matcher.Version()
}

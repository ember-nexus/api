package emberexpr

import (
	"container/list"
	"encoding/json"
	"fmt"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/expr-lang/expr/vm"
)

// Kinds of failures of a single expression.
const (
	KindCompile = "compile"
	KindRuntime = "runtime"
	KindEncode  = "encode"
	KindTimeout = "timeout"
	KindPanic   = "panic"
)

// DefaultCacheSize is the number of compiled programs which are kept.
const DefaultCacheSize = 2048

// Request is the input of Engine.Evaluate.
type Request struct {
	// Expressions are evaluated in order.
	Expressions []string `json:"expressions"`
	// Parameters are the variables of the expressions, shared by all of them.
	Parameters map[string]any `json:"parameters"`
	// TimeoutMs bounds the evaluation of the whole request, 0 means no timeout.
	TimeoutMs int `json:"timeoutMs"`
	// StopOnNotTrue ends the evaluation after the first expression which does not return exactly `true` (or fails),
	// which is what rules need: the remaining ones are not evaluated and have no result.
	StopOnNotTrue bool `json:"stopOnNotTrue"`
	// MaxGeoPositions limits the positions per call of a geo function, 0 means DefaultMaxGeoPositions.
	MaxGeoPositions int `json:"maxGeoPositions"`
}

// Result is the outcome of one expression. Value is the JSON encoded return value if Error is empty.
type Result struct {
	Value json.RawMessage `json:"value,omitempty"`
	Error string          `json:"error,omitempty"`
	Kind  string          `json:"kind,omitempty"`
}

// Response is the output of Engine.Evaluate. Results has one entry per evaluated expression, which can be less than
// requested, see Request.StopOnNotTrue and timeouts.
type Response struct {
	Results []Result `json:"results"`
	// Error is set if the request as a whole failed (e.g. invalid JSON), Results is empty then.
	Error string `json:"error,omitempty"`
}

// Stats describes the program cache.
type Stats struct {
	Entries   int    `json:"entries"`
	Capacity  int    `json:"capacity"`
	Hits      uint64 `json:"hits"`
	Misses    uint64 `json:"misses"`
	Evictions uint64 `json:"evictions"`
}

type cacheEntry struct {
	key     string
	program *vm.Program
}

// Engine compiles, caches and runs expressions; it is safe for concurrent use.
type Engine struct {
	mu       sync.Mutex
	capacity int
	order    *list.List
	entries  map[string]*list.Element
	stats    Stats
}

// NewEngine returns an engine whose cache holds up to capacity programs.
func NewEngine(capacity int) *Engine {
	if capacity < 1 {
		capacity = DefaultCacheSize
	}
	return &Engine{capacity: capacity, order: list.New(), entries: map[string]*list.Element{}}
}

// Reset drops all compiled programs.
func (e *Engine) Reset() {
	e.mu.Lock()
	defer e.mu.Unlock()
	e.order.Init()
	e.entries = map[string]*list.Element{}
}

// Stats returns a snapshot of the cache statistics.
func (e *Engine) Stats() Stats {
	e.mu.Lock()
	defer e.mu.Unlock()
	s := e.stats
	s.Entries = len(e.entries)
	s.Capacity = e.capacity
	return s
}

// EvaluateJSON decodes a Request, evaluates it and encodes the Response; it never fails, errors are part of the
// response.
func (e *Engine) EvaluateJSON(input []byte) []byte {
	var req Request
	if err := DecodeJSON(input, &req, false); err != nil {
		return mustEncode(Response{Results: []Result{}, Error: fmt.Sprintf("invalid request: %v", err)})
	}
	req.Parameters = NormalizeParameters(req.Parameters)
	return mustEncode(e.Evaluate(req))
}

func mustEncode(r Response) []byte {
	b, err := json.Marshal(r)
	if err != nil {
		return []byte(`{"results":[],"error":"response could not be encoded"}`)
	}
	return b
}

// Evaluate runs the expressions of the request. A timeout abandons the running evaluation (Expr can not be
// interrupted, but its memory budget and node limit bound the work) and reports it as the result of the expression
// which was running.
func (e *Engine) Evaluate(req Request) Response {
	if req.Parameters == nil {
		req.Parameters = map[string]any{}
	}
	settings := Settings{MaxGeoPositions: req.MaxGeoPositions}.normalized()
	results := make([]Result, 0, len(req.Expressions))
	var mu sync.Mutex // guards results against the goroutine which outlives a timeout
	var abandoned bool

	done := make(chan struct{})
	go func() {
		defer close(done)
		for _, expression := range req.Expressions {
			result := e.evaluateOne(expression, req.Parameters, settings)
			mu.Lock()
			if abandoned {
				mu.Unlock()
				return
			}
			results = append(results, result)
			mu.Unlock()
			if req.StopOnNotTrue && !isTrue(result) {
				return
			}
		}
	}()

	if req.TimeoutMs <= 0 {
		<-done
	} else {
		timer := time.NewTimer(time.Duration(req.TimeoutMs) * time.Millisecond)
		defer timer.Stop()
		select {
		case <-done:
		case <-timer.C:
			mu.Lock()
			abandoned = true
			results = append(results, Result{Error: fmt.Sprintf("evaluation took longer than %d ms", req.TimeoutMs), Kind: KindTimeout})
			mu.Unlock()
		}
	}
	mu.Lock()
	defer mu.Unlock()
	return Response{Results: append([]Result(nil), results...)}
}

func isTrue(r Result) bool { return r.Error == "" && string(r.Value) == "true" }

func (e *Engine) evaluateOne(expression string, parameters map[string]any, settings Settings) (result Result) {
	defer func() {
		if r := recover(); r != nil {
			result = Result{Error: fmt.Sprintf("panic: %v", r), Kind: KindPanic}
		}
	}()
	program, err := e.program(expression, parameters, settings)
	if err != nil {
		return Result{Error: err.Error(), Kind: KindCompile}
	}
	output, err := Run(program, parameters)
	if err != nil {
		return Result{Error: err.Error(), Kind: KindRuntime}
	}
	encoded, err := json.Marshal(output)
	if err != nil {
		return Result{Error: err.Error(), Kind: KindEncode}
	}
	return Result{Value: encoded}
}

// program returns the compiled program of the expression for parameters of this shape. Expr type checks against the
// types of the values, so the cache key contains the kind of every top level parameter, and the functions are bound
// to the settings, which are part of the key as well.
func (e *Engine) program(expression string, parameters map[string]any, settings Settings) (*vm.Program, error) {
	key := fmt.Sprintf("%d\x00", settings.MaxGeoPositions) + cacheKey(expression, parameters)

	e.mu.Lock()
	if el, ok := e.entries[key]; ok {
		e.order.MoveToFront(el)
		e.stats.Hits++
		program := el.Value.(*cacheEntry).program
		e.mu.Unlock()
		return program, nil
	}
	e.stats.Misses++
	e.mu.Unlock()

	program, err := Compile(expression, parameters, Options(settings)...)
	if err != nil {
		return nil, err
	}

	e.mu.Lock()
	defer e.mu.Unlock()
	if el, ok := e.entries[key]; ok { // compiled concurrently
		e.order.MoveToFront(el)
		return el.Value.(*cacheEntry).program, nil
	}
	e.entries[key] = e.order.PushFront(&cacheEntry{key: key, program: program})
	for len(e.entries) > e.capacity {
		oldest := e.order.Back()
		e.order.Remove(oldest)
		delete(e.entries, oldest.Value.(*cacheEntry).key)
		e.stats.Evictions++
	}
	return program, nil
}

func cacheKey(expression string, parameters map[string]any) string {
	names := make([]string, 0, len(parameters))
	for name := range parameters {
		names = append(names, name)
	}
	sort.Strings(names)
	var b strings.Builder
	for _, name := range names {
		b.WriteString(name)
		b.WriteByte(':')
		b.WriteString(kindOf(parameters[name]))
		b.WriteByte(';')
	}
	b.WriteByte('\x00')
	b.WriteString(expression)
	return b.String()
}

func kindOf(v any) string {
	switch v.(type) {
	case nil:
		return "nil"
	case bool:
		return "bool"
	case int, int64:
		return "int"
	case float64:
		return "float"
	case string:
		return "string"
	case []any:
		return "array"
	case map[string]any:
		return "object"
	default:
		return "other"
	}
}

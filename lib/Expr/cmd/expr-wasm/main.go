//go:build js && wasm

// Command expr-wasm is the Expr engine of the playground of the documentation, compiled to WebAssembly
// (GOOS=js GOARCH=wasm, see docs/scripts/build-expr-wasm.mjs). It uses the compilation, the parameter handling and the
// functions of the package github.com/ember-nexus/api/lib/Expr, so expressions behave in the playground as they do in
// the API.
//
// It registers two functions on the global object and keeps running:
//
//   - emberExprEvaluate(request string) string: the request is `{"expression": "...", "parameters": {...}}`, the
//     response `{"value": ...}` or `{"error": "...", "kind": "input|compile|runtime|encode"}`.
//   - emberExprInfo() string: `{"exprVersion": "..."}`.
//
// Expr can not interrupt a running program, so the playground runs this module in a web worker, which it terminates
// when an evaluation takes too long.
package main

import (
	"encoding/json"
	"fmt"
	"syscall/js"

	emberexpr "github.com/ember-nexus/api/lib/Expr"
)

type request struct {
	Expression string         `json:"expression"`
	Parameters map[string]any `json:"parameters"`
}

type response struct {
	Value json.RawMessage `json:"value,omitempty"`
	Error string          `json:"error,omitempty"`
	Kind  string          `json:"kind,omitempty"`
}

func encode(r response) string {
	b, err := json.Marshal(r)
	if err != nil {
		return `{"error":"the response could not be encoded","kind":"encode"}`
	}
	return string(b)
}

func evaluate(input string) (output string) {
	defer func() {
		if r := recover(); r != nil {
			output = encode(response{Error: fmt.Sprintf("panic: %v", r), Kind: emberexpr.KindPanic})
		}
	}()
	var req request
	if err := emberexpr.DecodeJSON([]byte(input), &req, true); err != nil {
		return encode(response{Error: fmt.Sprintf("invalid request: %v", err), Kind: "input"})
	}
	parameters := emberexpr.NormalizeParameters(req.Parameters)
	program, err := emberexpr.Compile(req.Expression, parameters, emberexpr.Options(emberexpr.DefaultSettings())...)
	if err != nil {
		return encode(response{Error: err.Error(), Kind: emberexpr.KindCompile})
	}
	result, err := emberexpr.Run(program, parameters)
	if err != nil {
		return encode(response{Error: err.Error(), Kind: emberexpr.KindRuntime})
	}
	value, err := json.Marshal(result)
	if err != nil {
		return encode(response{Error: err.Error(), Kind: emberexpr.KindEncode})
	}
	return encode(response{Value: value})
}

func main() {
	js.Global().Set("emberExprEvaluate", js.FuncOf(func(_ js.Value, args []js.Value) any {
		if len(args) != 1 || args[0].Type() != js.TypeString {
			return encode(response{Error: "expected one string argument", Kind: "input"})
		}
		return evaluate(args[0].String())
	}))
	js.Global().Set("emberExprInfo", js.FuncOf(func(_ js.Value, _ []js.Value) any {
		b, _ := json.Marshal(map[string]string{"exprVersion": emberexpr.BuildInventory().ExprVersion})
		return string(b)
	}))
	select {}
}

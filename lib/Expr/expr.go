package emberexpr

import (
	"bytes"
	"encoding/json"
	"strconv"
	"strings"

	"github.com/expr-lang/expr"
	"github.com/expr-lang/expr/vm"
)

// Compile compiles an expression for parameters of the given shape, the same way everywhere Ember Nexus evaluates
// Expr: the rule engine, the expr-cli sandbox and the playground of the documentation. The functions are added by the
// caller, with Options (or SearchOptions), so that every caller offers the same set.
func Compile(expression string, parameters map[string]any, options ...expr.Option) (*vm.Program, error) {
	return expr.Compile(expression, append([]expr.Option{expr.Env(typeEnvironment(parameters))}, options...)...)
}

// Run runs a compiled program with the parameters.
func Run(program *vm.Program, parameters map[string]any) (any, error) {
	return expr.Run(program, parameters)
}

// DecodeJSON decodes JSON into v and keeps the kind of numbers: integers stay integers, see NormalizeNumbers. With
// strict, unknown fields are rejected.
func DecodeJSON(input []byte, v any, strict bool) error {
	decoder := json.NewDecoder(bytes.NewReader(input))
	// numbers are decoded as json.Number and converted by NormalizeNumbers, so that integers stay integers: plain
	// encoding/json would turn every number into a float64, and operators like `%` only accept integers
	decoder.UseNumber()
	if strict {
		decoder.DisallowUnknownFields()
	}
	return decoder.Decode(v)
}

// NormalizeParameters applies NormalizeNumbers to every parameter, in place.
func NormalizeParameters(parameters map[string]any) map[string]any {
	if parameters == nil {
		return map[string]any{}
	}
	for name, value := range parameters {
		parameters[name] = NormalizeNumbers(value)
	}
	return parameters
}

// NormalizeNumbers replaces every json.Number in the value: numbers which are written without fraction and exponent
// and fit into an int become an int, all others a float64. PHP writes floats with a fraction (`1.0`), so the kind of
// a number survives the way through JSON.
func NormalizeNumbers(value any) any {
	switch v := value.(type) {
	case json.Number:
		if !strings.ContainsAny(v.String(), ".eE") {
			if i, err := strconv.ParseInt(v.String(), 10, strconv.IntSize); err == nil {
				return int(i)
			}
		}
		f, err := v.Float64()
		if err != nil {
			return v.String()
		}
		return f
	case []any:
		for i, item := range v {
			v[i] = NormalizeNumbers(item)
		}
		return v
	case map[string]any:
		for key, item := range v {
			v[key] = NormalizeNumbers(item)
		}
		return v
	default:
		return value
	}
}

// typeEnvironment returns the parameters for the type check. A parameter which is nil (e.g. `file` of an element
// without a file) has no type, and Expr would reject every member access on it at compile time, even behind a
// `file == nil ||` guard. It is checked as an object instead; the program still runs with the real nil value.
func typeEnvironment(parameters map[string]any) map[string]any {
	types := make(map[string]any, len(parameters))
	for name, value := range parameters {
		if value == nil {
			value = map[string]any(nil)
		}
		types[name] = value
	}
	return types
}

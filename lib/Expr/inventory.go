package emberexpr

import (
	"encoding/json"
	"reflect"
	"runtime/debug"
	"sort"
	"strings"

	"github.com/expr-lang/expr/conf"
	"github.com/expr-lang/expr/parser/operator"
)

// Inventory lists everything which expressions of Ember Nexus can use: the builtins of Expr which are not disabled or
// shadowed, the functions of Ember Nexus and the operators. The documentation is generated from it (see
// docs/src/data/expr/inventory.json, which a test keeps up to date).
type Inventory struct {
	ExprVersion string              `json:"exprVersion"`
	Builtins    []InventoryBuiltin  `json:"builtins"`
	Functions   []InventoryFunction `json:"functions"`
	Operators   InventoryOperators  `json:"operators"`
}

// InventoryBuiltin is a builtin function of Expr.
type InventoryBuiltin struct {
	Name      string `json:"name"`
	Predicate bool   `json:"predicate"`
}

// InventoryFunction is a function of Ember Nexus. Signatures are written with short type names, e.g.
// `(map, map) float`.
type InventoryFunction struct {
	Name       string   `json:"name"`
	Signatures []string `json:"signatures"`
	Predicate  bool     `json:"predicate"`
	Contexts   []string `json:"contexts"`
}

// InventoryOperator is a unary or binary operator.
type InventoryOperator struct {
	Operator      string `json:"operator"`
	Precedence    int    `json:"precedence"`
	Associativity string `json:"associativity"`
}

// InventoryOperators are the operators of the Expr parser.
type InventoryOperators struct {
	Unary  []InventoryOperator `json:"unary"`
	Binary []InventoryOperator `json:"binary"`
}

// BuildInventory applies the options of Ember Nexus (SearchOptions, the largest set) to a fresh Expr configuration and
// lists the result, sorted, so the output is deterministic.
func BuildInventory() Inventory {
	c := conf.CreateNew()
	for _, option := range SearchOptions(DefaultSettings()) {
		option(c)
	}

	inventory := Inventory{ExprVersion: exprVersion(), Builtins: []InventoryBuiltin{}, Functions: []InventoryFunction{}}
	for name, builtin := range c.Builtins {
		if c.Disabled[name] {
			continue
		}
		if _, shadowed := c.Functions[name]; shadowed {
			continue
		}
		inventory.Builtins = append(inventory.Builtins, InventoryBuiltin{Name: name, Predicate: builtin.Predicate})
	}
	sort.Slice(inventory.Builtins, func(i, j int) bool { return inventory.Builtins[i].Name < inventory.Builtins[j].Name })

	for name, function := range c.Functions {
		signatures := make([]string, 0, len(function.Types))
		for _, t := range function.Types {
			signatures = append(signatures, FormatSignature(t))
		}
		inventory.Functions = append(inventory.Functions, InventoryFunction{
			Name:       name,
			Signatures: signatures,
			Predicate:  function.Predicate,
			Contexts:   FunctionContexts(name),
		})
	}
	sort.Slice(inventory.Functions, func(i, j int) bool { return inventory.Functions[i].Name < inventory.Functions[j].Name })

	inventory.Operators.Unary = operators(operator.Unary)
	inventory.Operators.Binary = operators(operator.Binary)
	return inventory
}

// MarshalInventory returns the inventory as indented JSON with a trailing newline, the format of the committed file.
func MarshalInventory(inventory Inventory) ([]byte, error) {
	encoded, err := json.MarshalIndent(inventory, "", "  ")
	if err != nil {
		return nil, err
	}
	return append(encoded, '\n'), nil
}

func operators(table map[string]operator.Operator) []InventoryOperator {
	list := make([]InventoryOperator, 0, len(table))
	for name, op := range table {
		associativity := "left"
		if op.Associativity == operator.Right {
			associativity = "right"
		}
		list = append(list, InventoryOperator{Operator: name, Precedence: op.Precedence, Associativity: associativity})
	}
	sort.Slice(list, func(i, j int) bool {
		if list[i].Precedence != list[j].Precedence {
			return list[i].Precedence < list[j].Precedence
		}
		return list[i].Operator < list[j].Operator
	})
	return list
}

// FormatSignature writes a function type with the short type names of the documentation: `any`, `bool`, `int`,
// `float`, `string`, `map` (an object), `[]<type>` and `nil`.
func FormatSignature(t reflect.Type) string {
	parameters := make([]string, t.NumIn())
	for i := range parameters {
		parameters[i] = typeName(t.In(i))
	}
	result := "nil"
	if t.NumOut() > 0 {
		result = typeName(t.Out(0))
	}
	return "(" + strings.Join(parameters, ", ") + ") " + result
}

func typeName(t reflect.Type) string {
	switch t.Kind() {
	case reflect.Interface:
		return "any"
	case reflect.Bool:
		return "bool"
	case reflect.Int, reflect.Int64:
		return "int"
	case reflect.Float64:
		return "float"
	case reflect.String:
		return "string"
	case reflect.Map:
		return "map"
	case reflect.Slice:
		return "[]" + typeName(t.Elem())
	default:
		return t.String()
	}
}

func exprVersion() string {
	info, ok := debug.ReadBuildInfo()
	if !ok {
		return "unknown"
	}
	for _, dep := range info.Deps {
		if dep.Path == "github.com/expr-lang/expr" {
			return dep.Version
		}
	}
	return "unknown"
}

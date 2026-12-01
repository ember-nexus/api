// Command expr-cli evaluates one Expr expression of a user in its own process, the sandbox of the search: the API
// kills the process when it takes too long, which an embedded engine can not do. Compilation and the handling of the
// parameters are the ones of the package github.com/ember-nexus/api/lib/Expr, so expressions behave the same in the
// search and in schema rules.
package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"time"

	"github.com/expr-lang/expr"

	emberexpr "github.com/ember-nexus/api/lib/Expr"
)

// Input is the JSON input of the command.
type Input struct {
	Expression string         `json:"expression"`
	Parameters map[string]any `json:"parameters"`
}

func main() {
	filePath := flag.String("f", "", "path to JSON input file")
	flag.Usage = func() {
		fmt.Fprintf(flag.CommandLine.Output(),
			"Usage:\n  %[1]s '<json string>'\n  %[1]s -f <file>\n\n"+
				"Input JSON must have the form:\n"+
				`  {"expression": "x + 2", "parameters": {"x": 42}}`+"\n",
			os.Args[0])
		flag.PrintDefaults()
	}
	flag.Parse()

	if *filePath != "" && flag.NArg() > 0 {
		exitWithError("cannot use both -f and a JSON argument")
	}

	var inputJSON []byte
	switch {
	case *filePath != "":
		var err error
		inputJSON, err = os.ReadFile(*filePath)
		if err != nil {
			exitWithError(fmt.Sprintf("failed to read file: %v", err))
		}
	case flag.NArg() == 1:
		inputJSON = []byte(flag.Arg(0))
	default:
		flag.Usage()
		os.Exit(1)
	}

	output, err := evaluate(inputJSON)
	if err != nil {
		exitWithError(err.Error())
	}
	fmt.Println(string(output))
}

// evaluate decodes the input strictly (unknown fields are rejected), runs the expression and returns its JSON encoded
// result.
func evaluate(inputJSON []byte) ([]byte, error) {
	var input Input
	if err := emberexpr.DecodeJSON(inputJSON, &input, true); err != nil {
		return nil, fmt.Errorf("invalid input JSON: %v", err)
	}
	if input.Expression == "" {
		return nil, fmt.Errorf("missing 'expression' field")
	}
	parameters := emberexpr.NormalizeParameters(input.Parameters)

	program, err := emberexpr.Compile(input.Expression, parameters, sleepFunction)
	if err != nil {
		return nil, fmt.Errorf("compile error: %v", err)
	}
	output, err := emberexpr.Run(program, parameters)
	if err != nil {
		return nil, fmt.Errorf("runtime error: %v", err)
	}
	encoded, err := json.Marshal(output)
	if err != nil {
		return nil, fmt.Errorf("JSON encoding error: %v", err)
	}
	return encoded, nil
}

// sleepFunction exists solely to let tests reliably exercise the timeout of the process (App\Service\ExpressionService)
// without depending on how fast the host CPU can churn through a busy loop.
var sleepFunction = expr.Function(
	"sleep",
	func(params ...any) (any, error) {
		milliseconds, ok := params[0].(int)
		if !ok {
			return nil, fmt.Errorf("sleep: expected an int argument")
		}
		time.Sleep(time.Duration(milliseconds) * time.Millisecond)

		return nil, nil
	},
	new(func(int) any),
)

func exitWithError(msg string) {
	errMsg, _ := json.Marshal(map[string]string{"error": msg})
	fmt.Fprintln(os.Stderr, string(errMsg))
	os.Exit(1)
}

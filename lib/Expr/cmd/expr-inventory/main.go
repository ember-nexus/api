// Command expr-inventory prints the inventory of everything which expressions of Ember Nexus can use (builtins,
// functions of Ember Nexus with their signatures, operators) as JSON. The output is committed as
// docs/src/data/expr/inventory.json, which the documentation reads; the test TestInventoryIsUpToDate fails when the
// file is outdated and rewrites it with UPDATE_EXPR_INVENTORY=1 (`task expr:inventory:generate`).
package main

import (
	"fmt"
	"os"

	emberexpr "github.com/ember-nexus/api/lib/Expr"
)

func main() {
	output, err := emberexpr.MarshalInventory(emberexpr.BuildInventory())
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	_, _ = os.Stdout.Write(output)
}

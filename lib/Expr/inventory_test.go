package emberexpr

import (
	"bytes"
	"os"
	"path/filepath"
	"testing"
)

// repository paths, relative to this package
const (
	docsDirectory = "../../docs"
	inventoryFile = docsDirectory + "/src/data/expr/inventory.json"
)

// requireDocs skips tests which need the documentation, e.g. inside of the Docker build, which only has lib/Expr. In
// a checkout of the repository (and in CI) the documentation is always there.
func requireDocs(t *testing.T) {
	t.Helper()
	if _, err := os.Stat(docsDirectory); err != nil {
		t.Skipf("the documentation is not available at %s", docsDirectory)
	}
}

// TestInventoryIsUpToDate fails when the committed inventory differs from the functions, builtins and operators which
// expressions have. UPDATE_EXPR_INVENTORY=1 rewrites the file (`task expr:inventory:generate`).
func TestInventoryIsUpToDate(t *testing.T) {
	requireDocs(t)
	generated, err := MarshalInventory(BuildInventory())
	if err != nil {
		t.Fatal(err)
	}
	if os.Getenv("UPDATE_EXPR_INVENTORY") != "" {
		if err := os.MkdirAll(filepath.Dir(inventoryFile), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(inventoryFile, generated, 0o644); err != nil {
			t.Fatal(err)
		}
		return
	}
	committed, err := os.ReadFile(inventoryFile)
	if err != nil {
		t.Fatalf("%v; generate the file with `task expr:inventory:generate`", err)
	}
	if !bytes.Equal(committed, generated) {
		t.Fatalf("%s is outdated, the functions, builtins or operators of Expr changed; regenerate it with `task expr:inventory:generate` and document new functions", inventoryFile)
	}
}

func TestInventoryContent(t *testing.T) {
	inventory := BuildInventory()
	functions := map[string]InventoryFunction{}
	for _, f := range inventory.Functions {
		functions[f.Name] = f
	}
	if got := functions["geoPoint"].Signatures; len(got) != 2 || got[0] != "(float, float) map" || got[1] != "(float, float, float) map" {
		t.Errorf("geoPoint: %v", got)
	}
	if got := functions["geoIsValid"].Signatures; len(got) != 1 || got[0] != "(any) bool" {
		t.Errorf("geoIsValid: %v", got)
	}
	if got := functions["sleep"].Contexts; len(got) != 1 || got[0] != ContextSearch {
		t.Errorf("sleep: %v", got)
	}
	for _, b := range inventory.Builtins {
		if _, shadowed := functions[b.Name]; shadowed {
			t.Errorf("builtin %s is shadowed and must not be listed", b.Name)
		}
	}
	predicates := map[string]bool{}
	for _, b := range inventory.Builtins {
		predicates[b.Name] = b.Predicate
	}
	if !predicates["filter"] || predicates["len"] {
		t.Errorf("predicate flags: %v", predicates)
	}
	if len(inventory.Operators.Binary) == 0 || len(inventory.Operators.Unary) == 0 || inventory.ExprVersion == "" {
		t.Errorf("%+v", inventory.Operators)
	}
}

package emberexpr

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io/fs"
	"math"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
)

// Tests of the Expr documentation (docs/src/data/pages): every function of Ember Nexus is documented with
// <ExprSignature name="..." signature="..." /> and at least one <ExprExample example={...} />, every function which
// the documentation mentions exists, and every documented example returns the documented result.

const docsPagesDirectory = docsDirectory + "/src/data/pages"

// pages about Expr, in which every function call in inline code must name an existing function
const exprPagesPrefix = "03-reference/11-formats-and-languages/02-expr-lang"

type docsPage struct {
	path    string
	content string
}

type docsSignature struct {
	page, name, signature string
	offset                int
}

// docsExample is the JSON of the `example` property of <ExprExample>.
type docsExample struct {
	Expression string          `json:"expression"`
	Parameters json.RawMessage `json:"parameters,omitempty"`
	Result     json.RawMessage `json:"result,omitempty"`
	// Error is a part of the expected error message, for examples which show failures.
	Error string `json:"error,omitempty"`
	page  string
}

var (
	signatureTag    = regexp.MustCompile(`<ExprSignature\s+name="([^"]+)"\s+signature="([^"]+)"\s*/>`)
	exampleTag      = regexp.MustCompile(`<ExprExample\s+example=\{`)
	inlineCode      = regexp.MustCompile("`([^`\n]+)`")
	functionCall    = regexp.MustCompile(`(?:^|[^\w.#])([a-zA-Z]\w*)\(`)
	geoFunctionName = regexp.MustCompile(`\bgeo[A-Z]\w*`)
	docsSignatureRe = regexp.MustCompile(`^(\w+)\(([^\[\]]*)(?:\[(.*)\])?\) (\S+)$`)
)

func loadDocsPages(t *testing.T) []docsPage {
	t.Helper()
	requireDocs(t)
	var pages []docsPage
	err := filepath.WalkDir(docsPagesDirectory, func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !strings.HasSuffix(path, ".mdx") {
			return err
		}
		content, err := os.ReadFile(path)
		if err != nil {
			return err
		}
		relative, _ := filepath.Rel(docsPagesDirectory, path)
		pages = append(pages, docsPage{path: filepath.ToSlash(relative), content: string(content)})
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return pages
}

func docsSignatures(pages []docsPage) []docsSignature {
	var signatures []docsSignature
	for _, page := range pages {
		for _, m := range signatureTag.FindAllStringSubmatchIndex(page.content, -1) {
			signatures = append(signatures, docsSignature{
				page:      page.path,
				name:      page.content[m[2]:m[3]],
				signature: page.content[m[4]:m[5]],
				offset:    m[0],
			})
		}
	}
	return signatures
}

func docsExamples(t *testing.T, pages []docsPage) []docsExample {
	t.Helper()
	var examples []docsExample
	for _, page := range pages {
		for _, m := range exampleTag.FindAllStringIndex(page.content, -1) {
			// the property is a JSON object, which is valid JavaScript as well
			decoder := json.NewDecoder(strings.NewReader(page.content[m[1]:]))
			decoder.DisallowUnknownFields()
			var example docsExample
			if err := decoder.Decode(&example); err != nil {
				t.Errorf("%s: invalid <ExprExample> at offset %d: %v", page.path, m[0], err)
				continue
			}
			if example.Expression == "" || (example.Result == nil) == (example.Error == "") {
				t.Errorf("%s: <ExprExample> at offset %d needs an expression and either a result or an error", page.path, m[0])
				continue
			}
			example.page = page.path
			examples = append(examples, example)
		}
	}
	return examples
}

// signatureVariants turns a documented signature like `geoPoint(lon float, lat float[, alt float]) map` into the
// signatures of the inventory, `(float, float) map` and `(float, float, float) map`.
func signatureVariants(signature string) (string, []string, error) {
	m := docsSignatureRe.FindStringSubmatch(signature)
	if m == nil {
		return "", nil, fmt.Errorf("signature %q does not have the form `name(param type, ...[, param type]) type`", signature)
	}
	types := func(parameters string) ([]string, error) {
		var list []string
		for _, parameter := range strings.Split(parameters, ",") {
			parameter = strings.TrimSpace(parameter)
			if parameter == "" {
				continue
			}
			fields := strings.Fields(parameter)
			if len(fields) != 2 {
				return nil, fmt.Errorf("parameter %q of %q is not `name type`", parameter, signature)
			}
			list = append(list, fields[1])
		}
		return list, nil
	}
	required, err := types(m[2])
	if err != nil {
		return "", nil, err
	}
	variants := []string{"(" + strings.Join(required, ", ") + ") " + m[4]}
	if m[3] != "" {
		optional, err := types(m[3])
		if err != nil {
			return "", nil, err
		}
		variants = append(variants, "("+strings.Join(append(required, optional...), ", ")+") "+m[4])
	}
	return m[1], variants, nil
}

func TestDocsCoverEveryFunction(t *testing.T) {
	pages := loadDocsPages(t)
	inventory := BuildInventory()
	functions := map[string]InventoryFunction{}
	for _, f := range inventory.Functions {
		functions[f.Name] = f
	}
	known := map[string]bool{}
	for _, b := range inventory.Builtins {
		known[b.Name] = true
	}
	for name := range functions {
		known[name] = true
	}

	signatures := docsSignatures(pages)
	documented := map[string]docsSignature{}
	for _, s := range signatures {
		if previous, ok := documented[s.name]; ok {
			t.Errorf("%s is documented twice: %s and %s", s.name, previous.page, s.page)
		}
		documented[s.name] = s
	}

	// every custom function is documented, with its real signature
	for name, function := range functions {
		s, ok := documented[name]
		if !ok {
			t.Errorf("the function %s is not documented, add <ExprSignature name=%q signature=\"...\" /> to the Expr pages", name, name)
			continue
		}
		signatureName, variants, err := signatureVariants(s.signature)
		if err != nil {
			t.Errorf("%s: %v", s.page, err)
			continue
		}
		sort.Strings(variants)
		actual := append([]string(nil), function.Signatures...)
		sort.Strings(actual)
		if signatureName != name || strings.Join(variants, " | ") != strings.Join(actual, " | ") {
			t.Errorf("%s: the documented signature %q of %s does not match its implementation %v", s.page, s.signature, name, function.Signatures)
		}
	}
	// every documented function exists
	for name, s := range documented {
		if _, ok := functions[name]; !ok {
			t.Errorf("%s documents the function %s, which does not exist", s.page, name)
		}
	}

	// every function section has errors and an example which calls the function
	examples := docsExamples(t, pages)
	for _, s := range signatures {
		page := ""
		for _, p := range pages {
			if p.path == s.page {
				page = p.content
			}
		}
		section := page[s.offset:]
		if next := signatureTag.FindStringIndex(section[1:]); next != nil {
			section = section[:next[0]+1]
		}
		if !strings.Contains(section, "**Errors**") {
			t.Errorf("%s: the section of %s has no **Errors** paragraph", s.page, s.name)
		}
		called := false
		for _, m := range exampleTag.FindAllStringIndex(section, -1) {
			var example docsExample
			if err := json.NewDecoder(strings.NewReader(section[m[1]:])).Decode(&example); err == nil && strings.Contains(example.Expression, s.name+"(") {
				called = true
			}
		}
		if !called {
			t.Errorf("%s: the section of %s has no <ExprExample> which calls it", s.page, s.name)
		}
	}
	if len(examples) == 0 {
		t.Error("no <ExprExample> found")
	}

	// every function which the documentation mentions exists: geo functions on every page, function calls in inline
	// code on the Expr pages
	for _, page := range pages {
		for _, name := range geoFunctionName.FindAllString(page.content, -1) {
			if _, ok := functions[name]; !ok {
				t.Errorf("%s mentions the function %s, which does not exist", page.path, name)
			}
		}
		if !strings.HasPrefix(page.path, exprPagesPrefix) {
			continue
		}
		for _, code := range inlineCode.FindAllStringSubmatch(page.content, -1) {
			for _, call := range functionCall.FindAllStringSubmatch(code[1], -1) {
				if !known[call[1]] {
					t.Errorf("%s mentions the function %s in `%s`, which does not exist", page.path, call[1], code[1])
				}
			}
		}
	}
}

func TestDocsExamples(t *testing.T) {
	examples := docsExamples(t, loadDocsPages(t))
	for _, example := range examples {
		t.Run(example.Expression, func(t *testing.T) {
			parameters := map[string]any{}
			if example.Parameters != nil {
				if err := DecodeJSON(example.Parameters, &parameters, false); err != nil {
					t.Fatalf("%s: invalid parameters: %v", example.page, err)
				}
			}
			parameters = NormalizeParameters(parameters)
			program, err := Compile(example.Expression, parameters, SearchOptions(DefaultSettings())...)
			var output any
			if err == nil {
				output, err = Run(program, parameters)
			}
			if example.Error != "" {
				if err == nil || !strings.Contains(err.Error(), example.Error) {
					t.Errorf("%s: %s: got %v, %v; want an error containing %q", example.page, example.Expression, output, err, example.Error)
				}
				return
			}
			if err != nil {
				t.Fatalf("%s: %s: %v", example.page, example.Expression, err)
			}
			encoded, err := json.Marshal(output)
			if err != nil {
				t.Fatal(err)
			}
			var got, want any
			_ = json.Unmarshal(encoded, &got)
			if err := json.Unmarshal(example.Result, &want); err != nil {
				t.Fatalf("%s: invalid result: %v", example.page, err)
			}
			if !jsonNear(got, want) {
				var compact bytes.Buffer
				_ = json.Compact(&compact, example.Result)
				t.Errorf("%s: %s returns %s, the documentation says %s", example.page, example.Expression, encoded, compact.String())
			}
		})
	}
}

// jsonNear compares decoded JSON values, numbers with a relative tolerance: the last digits of geodesic calculations
// can differ between CPU architectures (fused multiply-add).
func jsonNear(a, b any) bool {
	switch x := a.(type) {
	case float64:
		y, ok := b.(float64)
		return ok && math.Abs(x-y) <= 1e-9*math.Max(math.Abs(x), math.Abs(y))
	case []any:
		y, ok := b.([]any)
		if !ok || len(x) != len(y) {
			return false
		}
		for i := range x {
			if !jsonNear(x[i], y[i]) {
				return false
			}
		}
		return true
	case map[string]any:
		y, ok := b.(map[string]any)
		if !ok || len(x) != len(y) {
			return false
		}
		for key, value := range x {
			if other, ok := y[key]; !ok || !jsonNear(value, other) {
				return false
			}
		}
		return true
	default:
		return a == b
	}
}

func TestSignatureVariants(t *testing.T) {
	name, variants, err := signatureVariants("geoPoint(lon float, lat float[, alt float]) map")
	if err != nil || name != "geoPoint" || strings.Join(variants, "|") != "(float, float) map|(float, float, float) map" {
		t.Fatalf("%s %v %v", name, variants, err)
	}
	if _, _, err := signatureVariants("geoPoint(float) map"); err == nil {
		t.Fatal("a parameter without name was accepted")
	}
}

package workers

import (
	"fmt"
	"strings"
	"testing"
)

// fakeEvaluator treats an expression as a literal: "true" matches, "false" does not, "error" fails, and
// "uses:<key>" is true if the parameter of the key is true.
type fakeEvaluator struct {
	calls int
	seen  [][]string
}

func (f *fakeEvaluator) Evaluate(expressions []string, parameters map[string]any, _ int) []RuleResult {
	f.calls++
	f.seen = append(f.seen, expressions)
	results := make([]RuleResult, 0, len(expressions))
	for _, expression := range expressions {
		switch {
		case expression == "true":
			results = append(results, RuleResult{Value: true})
		case expression == "false":
			results = append(results, RuleResult{})
		case expression == "error":
			results = append(results, RuleResult{Error: "boom"})
		case strings.HasPrefix(expression, "uses:"):
			value, _ := parameters[strings.TrimPrefix(expression, "uses:")].(bool)
			results = append(results, RuleResult{Value: value})
		default:
			results = append(results, RuleResult{Error: "unknown " + expression})
		}
	}
	return results
}

func worker(id string, priority int, key string, events []string, types []string, rule string) *Worker {
	return &Worker{ID: id, Name: id, Enabled: true, HasUser: true, Priority: priority, ExclusiveKey: key, Events: events, Types: types, Rule: rule}
}

func load(t *testing.T, evaluator Evaluator, workers ...*Worker) *Matcher {
	t.Helper()
	matcher := NewMatcher(evaluator)
	err := matcher.Load(LoadRequest{Version: 7, InternalTypes: []string{"User", "Token", "Worker", "Group", "SavedSearch", "RUNS_AS"}, Workers: workers})
	if err != nil {
		t.Fatal(err)
	}
	return matcher
}

func ids(matches []Match) string {
	parts := []string{}
	for _, m := range matches {
		parts = append(parts, fmt.Sprintf("%s[%s]", m.WorkerID, strings.Join(m.Candidates, ",")))
	}
	return strings.Join(parts, " ")
}

var create = []string{EventPostCreate}

func request(event, elementType string) MatchRequest {
	return MatchRequest{Version: 7, Event: event, ElementType: elementType}
}

func TestUnknownVersionAsksForReload(t *testing.T) {
	matcher := NewMatcher(&fakeEvaluator{})
	if response := matcher.Match(request(EventPostCreate, "File")); !response.NeedsReload {
		t.Fatal("expected reload before the first load")
	}
	if matcher.Version() != -1 {
		t.Fatalf("version = %d", matcher.Version())
	}
	matcher = load(t, &fakeEvaluator{}, worker("a", 0, "", create, []string{"File"}, ""))
	stale := request(EventPostCreate, "File")
	stale.Version = 6
	if response := matcher.Match(stale); !response.NeedsReload || response.Version != 7 {
		t.Fatalf("expected reload, got %+v", response)
	}
}

func TestEventAndTypeMatching(t *testing.T) {
	matcher := load(t, &fakeEvaluator{},
		worker("exact", 0, "", create, []string{"File"}, ""),
		worker("prefix", 0, "", create, []string{"Image*"}, ""),
		worker("suffix", 0, "", create, []string{"*Folder"}, ""),
		worker("all", 0, "", create, []string{"*"}, ""),
		worker("update", 0, "", []string{EventPostUpdate}, []string{"File"}, ""),
		worker("multi", 0, "", []string{EventPostUpdate, EventPostDelete}, []string{"File", "Image*"}, ""),
	)
	cases := []struct {
		event, elementType, want string
	}{
		{EventPostCreate, "File", "all[] exact[]"},
		{EventPostCreate, "ImageJpeg", "all[] prefix[]"},
		{EventPostCreate, "SubFolder", "all[] suffix[]"},
		{EventPostCreate, "CONTAINS", "all[]"},
		{EventPostUpdate, "File", "multi[] update[]"},
		{EventPostDelete, "ImageJpeg", "multi[]"},
		{EventPostDelete, "Other", ""},
	}
	for _, c := range cases {
		if got := ids(matcher.Match(request(c.event, c.elementType)).Matches); got != c.want {
			t.Errorf("%s %s: got %q, want %q", c.event, c.elementType, got, c.want)
		}
	}
}

func TestInternalTypesOnlyMatchByName(t *testing.T) {
	matcher := load(t, &fakeEvaluator{},
		worker("all", 0, "", create, []string{"*"}, ""),
		worker("users", 0, "", create, []string{"User"}, ""),
		worker("prefix", 0, "", create, []string{"Gro*"}, ""),
		worker("groups", 0, "", create, []string{"Group"}, ""),
	)
	for _, internal := range []string{"User", "Token", "Worker", "Group", "SavedSearch", "RUNS_AS"} {
		got := ids(matcher.Match(request(EventPostCreate, internal)).Matches)
		want := ""
		switch internal {
		case "User":
			want = "users[]"
		case "Group":
			want = "groups[]"
		}
		if got != want {
			t.Errorf("%s: got %q, want %q", internal, got, want)
		}
	}
}

func TestDisabledWorkersAndWorkersWithoutUserNeverMatch(t *testing.T) {
	disabled := worker("disabled", 0, "", create, []string{"File"}, "")
	disabled.Enabled = false
	noUser := worker("nouser", 0, "", create, []string{"File"}, "")
	noUser.HasUser = false
	matcher := load(t, &fakeEvaluator{}, disabled, noUser, worker("ok", 0, "", create, []string{"File"}, ""))
	if got := ids(matcher.Match(request(EventPostCreate, "File")).Matches); got != "ok[]" {
		t.Fatalf("got %q", got)
	}
}

func TestRulesAreEvaluatedInOneCallAndErrorsDoNotMatch(t *testing.T) {
	evaluator := &fakeEvaluator{}
	matcher := load(t, evaluator,
		worker("norule", 5, "", create, []string{"File"}, ""),
		worker("yes", 4, "", create, []string{"File"}, "true"),
		worker("no", 3, "", create, []string{"File"}, "false"),
		worker("broken", 2, "", create, []string{"File"}, "error"),
	)
	response := matcher.Match(request(EventPostCreate, "File"))
	if got := ids(response.Matches); got != "norule[] yes[]" {
		t.Fatalf("got %q", got)
	}
	if evaluator.calls != 1 {
		t.Fatalf("expected one evaluation, got %d", evaluator.calls)
	}
	if response.Errors["broken"] != "boom" || len(response.Errors) != 1 {
		t.Fatalf("errors = %v", response.Errors)
	}
}

func TestRulesGetTheParameters(t *testing.T) {
	matcher := load(t, &fakeEvaluator{}, worker("a", 0, "", create, []string{"File"}, "uses:flag"))
	r := request(EventPostCreate, "File")
	r.Parameters = map[string]any{"flag": true}
	if got := ids(matcher.Match(r).Matches); got != "a[]" {
		t.Fatalf("got %q", got)
	}
	r.Parameters = map[string]any{"flag": false}
	if got := ids(matcher.Match(r).Matches); got != "" {
		t.Fatalf("got %q", got)
	}
}

func TestWorkersWithoutRulesDoNotCallTheEvaluator(t *testing.T) {
	evaluator := &fakeEvaluator{}
	matcher := load(t, evaluator, worker("a", 0, "", create, []string{"File"}, ""))
	matcher.Match(request(EventPostCreate, "File"))
	if evaluator.calls != 0 {
		t.Fatal("the evaluator must not be called without rules")
	}
}

func TestExclusiveKey(t *testing.T) {
	matcher := load(t, &fakeEvaluator{},
		worker("special", 10, "thumbs", create, []string{"File"}, "true"),
		worker("core", 5, "thumbs", create, []string{"File"}, ""),
		worker("fallback", 1, "thumbs", create, []string{"File"}, ""),
		worker("other", 3, "meta", create, []string{"File"}, ""),
		worker("free", 2, "", create, []string{"File"}, ""),
		worker("free2", 2, "", create, []string{"File"}, ""),
	)
	if got := ids(matcher.Match(request(EventPostCreate, "File")).Matches); got != "special[core,fallback] other[] free[] free2[]" {
		t.Fatalf("got %q", got)
	}
}

func TestExclusiveKeyFallsToTheNextWhenTheSpecialisedRuleFails(t *testing.T) {
	matcher := load(t, &fakeEvaluator{},
		worker("special", 10, "thumbs", create, []string{"File"}, "false"),
		worker("core", 5, "thumbs", create, []string{"File"}, ""),
	)
	if got := ids(matcher.Match(request(EventPostCreate, "File")).Matches); got != "core[]" {
		t.Fatalf("got %q", got)
	}
}

func TestDisabledSpecialisedWorkerLetsTheNextOneReceiveJobs(t *testing.T) {
	special := worker("special", 10, "thumbs", create, []string{"File"}, "")
	special.Enabled = false
	matcher := load(t, &fakeEvaluator{}, special, worker("core", 5, "thumbs", create, []string{"File"}, ""))
	if got := ids(matcher.Match(request(EventPostCreate, "File")).Matches); got != "core[]" {
		t.Fatalf("got %q", got)
	}
}

func TestPreviousWorkersOnlyMatchInTheRequest(t *testing.T) {
	previous := worker("previous", 0, "", []string{EventPostUpdate}, []string{"File"}, "true")
	previous.UsesPrevious = true
	matcher := load(t, &fakeEvaluator{}, previous, worker("plain", 0, "", []string{EventPostUpdate}, []string{"File"}, ""))
	r := request(EventPostUpdate, "File")
	if got := ids(matcher.Match(r).Matches); got != "plain[] previous[]" {
		t.Fatalf("in request: %q", got)
	}
	r.Mode = ModeDeferred
	if got := ids(matcher.Match(r).Matches); got != "plain[]" {
		t.Fatalf("deferred: %q", got)
	}
	r.Mode = ModeOnlyPrevious
	if got := ids(matcher.Match(r).Matches); got != "previous[]" {
		t.Fatalf("only previous: %q", got)
	}
}

func TestLoadOfTheSameVersionKeepsTheSnapshot(t *testing.T) {
	matcher := load(t, &fakeEvaluator{}, worker("a", 0, "", create, []string{"File"}, ""))
	if err := matcher.Load(LoadRequest{Version: 7}); err != nil {
		t.Fatal(err)
	}
	if got := ids(matcher.Match(request(EventPostCreate, "File")).Matches); got != "a[]" {
		t.Fatalf("got %q", got)
	}
	if err := matcher.Load(LoadRequest{Version: 8}); err != nil {
		t.Fatal(err)
	}
	if matcher.Version() != 8 {
		t.Fatal("expected the new version")
	}
}

func TestLoadRejectsWorkersWithoutId(t *testing.T) {
	if err := NewMatcher(&fakeEvaluator{}).Load(LoadRequest{Version: 1, Workers: []*Worker{{Name: "x"}}}); err == nil {
		t.Fatal("expected an error")
	}
}

func TestConcurrentMatchAndLoad(t *testing.T) {
	matcher := load(t, &fakeEvaluator{}, worker("a", 0, "", create, []string{"File"}, ""))
	done := make(chan struct{})
	go func() {
		for i := 0; i < 200; i++ {
			_ = matcher.Load(LoadRequest{Version: int64(8 + i), Workers: []*Worker{worker("a", 0, "", create, []string{"File"}, "")}})
		}
		close(done)
	}()
	for i := 0; i < 2000; i++ {
		r := request(EventPostCreate, "File")
		r.Version = matcher.Version()
		matcher.Match(r)
	}
	<-done
}

func TestSmoothWeightedRoundRobin(t *testing.T) {
	selector := NewSelector()
	order := []string{"high", "normal", "low"}
	weights := map[string]int{"high": 6, "normal": 3, "low": 1}
	all := map[string]bool{"high": true, "normal": true, "low": true}
	counts := map[string]int{}
	sequence := []string{}
	for i := 0; i < 10; i++ {
		pick := selector.Pick("w", order, weights, all)
		counts[pick]++
		sequence = append(sequence, pick)
	}
	if counts["high"] != 6 || counts["normal"] != 3 || counts["low"] != 1 {
		t.Fatalf("counts = %v, sequence = %v", counts, sequence)
	}
	// smooth: no more than 3 of the same priority in a row for these weights
	run := 1
	for i := 1; i < len(sequence); i++ {
		if sequence[i] == sequence[i-1] {
			run++
			if run > 3 {
				t.Fatalf("not smooth: %v", sequence)
			}
		} else {
			run = 1
		}
	}
}

func TestSelectorSkipsEmptyQueuesAndKeepsTheShare(t *testing.T) {
	selector := NewSelector()
	order := []string{"high", "normal", "low"}
	weights := map[string]int{"high": 6, "normal": 3, "low": 1}
	if got := selector.Pick("w", order, weights, map[string]bool{}); got != "" {
		t.Fatalf("got %q", got)
	}
	if got := selector.Pick("w", order, weights, map[string]bool{"low": true}); got != "low" {
		t.Fatalf("got %q", got)
	}
	counts := map[string]int{}
	for i := 0; i < 40; i++ {
		counts[selector.Pick("v", order, weights, map[string]bool{"normal": true, "low": true})]++
	}
	if counts["normal"] != 30 || counts["low"] != 10 {
		t.Fatalf("counts = %v", counts)
	}
}

func TestSelectorStatesAreSeparatePerWorker(t *testing.T) {
	selector := NewSelector()
	order := []string{"high", "low"}
	weights := map[string]int{"high": 1, "low": 1}
	both := map[string]bool{"high": true, "low": true}
	first := selector.Pick("a", order, weights, both)
	if got := selector.Pick("b", order, weights, both); got != first {
		t.Fatalf("a fresh worker starts at the same position: %q vs %q", got, first)
	}
}

func TestProbeOnlyReportsCandidatesWithoutEvaluatingRules(t *testing.T) {
	evaluator := &fakeEvaluator{}
	matcher := load(t, evaluator, worker("a", 0, "", create, []string{"File"}, "true"))
	r := request(EventPostCreate, "File")
	r.ProbeOnly = true
	response := matcher.Match(r)
	if !response.HasCandidates || len(response.Matches) != 0 || evaluator.calls != 0 {
		t.Fatalf("response = %+v, calls = %d", response, evaluator.calls)
	}
	r = request(EventPostCreate, "Other")
	r.ProbeOnly = true
	if matcher.Match(r).HasCandidates {
		t.Fatal("expected no candidates")
	}
}

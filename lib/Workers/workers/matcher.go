package workers

import (
	"encoding/json"
	"fmt"
	"sync"
	"sync/atomic"
)

// RuleResult is the outcome of the evaluation of one rule.
type RuleResult struct {
	// Value is true if the rule returned exactly `true`.
	Value bool
	// Error is set if the rule failed to compile or run, which counts as not matching.
	Error string
}

// Evaluator evaluates rules with the given variables, one result per expression, in order.
type Evaluator interface {
	Evaluate(expressions []string, parameters map[string]any, timeoutMs int) []RuleResult
}

// MatchRequest is the input of Matcher.Match.
type MatchRequest struct {
	// Version is the version of the workers which the caller knows, if the matcher has another one it answers with
	// NeedsReload.
	Version     int64  `json:"version"`
	Event       string `json:"event"`
	ElementType string `json:"elementType"`
	// Mode is empty while the write request runs, `deferred` for the later matching and `onlyPrevious` for the part of
	// a deferred matching which has to happen in the request, see Mode.
	Mode       Mode           `json:"mode"`
	Parameters map[string]any `json:"parameters"`
	TimeoutMs  int            `json:"timeoutMs"`
	// ProbeOnly only reports whether any worker is a candidate (HasCandidates), without evaluating rules, so that the
	// caller can skip building the parameters.
	ProbeOnly bool `json:"probeOnly"`
}

// Match is a job which has to be created.
type Match struct {
	WorkerID string `json:"workerId"`
	// Candidates are the workers which match with the same exclusive key but a lower priority, in the order in which
	// they take over, see the exclusive key of the workers.
	Candidates []string `json:"candidates"`
}

// MatchResponse is the output of Matcher.Match.
type MatchResponse struct {
	NeedsReload bool  `json:"needsReload"`
	Version     int64 `json:"version"`
	// HasCandidates is true if at least one worker listens to the event and type, before its rule is evaluated.
	HasCandidates bool    `json:"hasCandidates"`
	Matches       []Match `json:"matches"`
	// Errors are the rules which failed, by worker id; those workers did not match.
	Errors map[string]string `json:"errors,omitempty"`
}

// Matcher holds the current snapshot and matches events against it; safe for concurrent use.
type Matcher struct {
	evaluator Evaluator
	snapshot  atomic.Pointer[Snapshot]
	// loadMutex lets only one goroutine build a snapshot at a time, readers are never blocked by it.
	loadMutex sync.Mutex
	wrr       *Selector
}

// NewMatcher returns a matcher without workers, its version is unknown (-1), so every Match asks for a reload first.
func NewMatcher(evaluator Evaluator) *Matcher {
	return &Matcher{evaluator: evaluator, wrr: NewSelector()}
}

// Version returns the version of the loaded workers, -1 if none were loaded yet.
func (m *Matcher) Version() int64 {
	if s := m.snapshot.Load(); s != nil {
		return s.Version
	}
	return -1
}

// Load replaces the workers. If another goroutine loaded the same version meanwhile, nothing happens.
func (m *Matcher) Load(request LoadRequest) error {
	m.loadMutex.Lock()
	defer m.loadMutex.Unlock()
	if current := m.snapshot.Load(); current != nil && current.Version == request.Version {
		return nil
	}
	snapshot, err := NewSnapshot(request)
	if err != nil {
		return err
	}
	m.snapshot.Store(snapshot)
	return nil
}

// Match decides which workers get a job for the event.
func (m *Matcher) Match(request MatchRequest) MatchResponse {
	snapshot := m.snapshot.Load()
	if snapshot == nil || snapshot.Version != request.Version {
		return MatchResponse{NeedsReload: true, Version: m.Version(), Matches: []Match{}}
	}
	response := MatchResponse{Version: snapshot.Version, Matches: []Match{}}
	candidates := snapshot.Candidates(request.Event, request.ElementType, request.Mode)
	response.HasCandidates = len(candidates) > 0
	if len(candidates) == 0 || request.ProbeOnly {
		return response
	}

	// all rules in one call; workers without rule match
	var expressions []string
	var withRule []*Worker
	for _, w := range candidates {
		if w.Rule != "" {
			expressions = append(expressions, w.Rule)
			withRule = append(withRule, w)
		}
	}
	passed := map[string]bool{}
	if len(expressions) > 0 {
		parameters := request.Parameters
		if parameters == nil {
			parameters = map[string]any{}
		}
		results := m.evaluator.Evaluate(expressions, parameters, request.TimeoutMs)
		for i, w := range withRule {
			switch {
			case i >= len(results):
				m.addError(&response, w.ID, "the rule was not evaluated")
			case results[i].Error != "":
				m.addError(&response, w.ID, results[i].Error)
			case results[i].Value:
				passed[w.ID] = true
			}
		}
	}
	var matching []*Worker
	for _, w := range candidates {
		if w.Rule == "" || passed[w.ID] {
			matching = append(matching, w)
		}
	}
	response.Matches = SelectExclusive(matching)
	return response
}

func (m *Matcher) addError(response *MatchResponse, workerID, message string) {
	if response.Errors == nil {
		response.Errors = map[string]string{}
	}
	response.Errors[workerID] = message
}

// SelectExclusive applies the exclusive keys to workers which match, ordered by priority: of the workers with the same
// key only the first gets the job and the others become its candidates, workers without key all get a job.
func SelectExclusive(matching []*Worker) []Match {
	matches := []Match{}
	byKey := map[string]int{}
	for _, w := range matching {
		if w.ExclusiveKey == "" {
			matches = append(matches, Match{WorkerID: w.ID, Candidates: []string{}})
			continue
		}
		if index, ok := byKey[w.ExclusiveKey]; ok {
			matches[index].Candidates = append(matches[index].Candidates, w.ID)
			continue
		}
		byKey[w.ExclusiveKey] = len(matches)
		matches = append(matches, Match{WorkerID: w.ID, Candidates: []string{}})
	}
	return matches
}

// Selector picks the priority queue of the endpoint next with smooth weighted round robin, one state per worker.
func (m *Matcher) Selector() *Selector { return m.wrr }

// DecodeLoadRequest decodes the JSON of a LoadRequest.
func DecodeLoadRequest(input []byte) (LoadRequest, error) {
	var request LoadRequest
	if err := json.Unmarshal(input, &request); err != nil {
		return request, fmt.Errorf("invalid load request: %w", err)
	}
	return request, nil
}

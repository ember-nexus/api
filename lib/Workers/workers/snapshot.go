package workers

import (
	"fmt"
	"regexp"
	"sort"
	"strings"
)

// Events a worker can listen to.
const (
	EventPostCreate = "postCreate"
	EventPostUpdate = "postUpdate"
	EventPostDelete = "postDelete"
)

// Worker is the definition of a worker as the matching needs it.
type Worker struct {
	ID           string   `json:"id"`
	Name         string   `json:"name"`
	Enabled      bool     `json:"enabled"`
	HasUser      bool     `json:"hasUser"`
	Priority     int      `json:"priority"`
	ExclusiveKey string   `json:"exclusiveKey"`
	Events       []string `json:"events"`
	Types        []string `json:"types"`
	Rule         string   `json:"rule"`
	// UsesPrevious is set for workers whose rule reads the variable `previous`, which only exists while the write
	// request runs: they are matched in the request, never later.
	UsesPrevious bool `json:"usesPrevious"`

	events   map[string]bool
	wildcard []*regexp.Regexp
}

// Active reports whether the worker may get jobs: a worker without user is disabled.
func (w *Worker) Active() bool { return w.Enabled && w.HasUser }

// LoadRequest is the input of Matcher.Load.
type LoadRequest struct {
	Version int64 `json:"version"`
	// InternalTypes are the types which patterns with wildcards never match, they only match when named exactly.
	InternalTypes []string  `json:"internalTypes"`
	Workers       []*Worker `json:"workers"`
}

// Snapshot is the set of workers at one version. It is never changed after it was built.
type Snapshot struct {
	Version  int64
	internal map[string]bool
	byID     map[string]*Worker
	// exact maps a type to the workers with a pattern without wildcard for it.
	exact map[string][]*Worker
	// wildcards are the workers with at least one pattern with a wildcard.
	wildcards []*Worker
}

// NewSnapshot builds the lookup structures. Workers are ordered by priority (high first), then by name, so that
// every list derived from the snapshot has a stable order.
func NewSnapshot(request LoadRequest) (*Snapshot, error) {
	snapshot := &Snapshot{
		Version:  request.Version,
		internal: map[string]bool{},
		byID:     map[string]*Worker{},
		exact:    map[string][]*Worker{},
	}
	for _, name := range request.InternalTypes {
		snapshot.internal[name] = true
	}
	workers := make([]*Worker, 0, len(request.Workers))
	for _, w := range request.Workers {
		if w == nil || w.ID == "" {
			return nil, fmt.Errorf("a worker without id")
		}
		cp := *w
		cp.events = map[string]bool{}
		for _, event := range cp.Events {
			cp.events[event] = true
		}
		hasWildcard := false
		exactTypes := map[string]bool{}
		for _, pattern := range cp.Types {
			if strings.Contains(pattern, "*") {
				expression, err := patternToRegexp(pattern)
				if err != nil {
					return nil, fmt.Errorf("worker %s: %w", cp.ID, err)
				}
				cp.wildcard = append(cp.wildcard, expression)
				hasWildcard = true
				continue
			}
			exactTypes[pattern] = true
		}
		workers = append(workers, &cp)
		snapshot.byID[cp.ID] = &cp
		for pattern := range exactTypes {
			snapshot.exact[pattern] = append(snapshot.exact[pattern], &cp)
		}
		if hasWildcard {
			snapshot.wildcards = append(snapshot.wildcards, &cp)
		}
	}
	sortWorkers(workers)
	sortWorkers(snapshot.wildcards)
	for _, list := range snapshot.exact {
		sortWorkers(list)
	}
	return snapshot, nil
}

func sortWorkers(list []*Worker) {
	sort.SliceStable(list, func(i, j int) bool {
		if list[i].Priority != list[j].Priority {
			return list[i].Priority > list[j].Priority
		}
		return list[i].Name < list[j].Name
	})
}

func patternToRegexp(pattern string) (*regexp.Regexp, error) {
	parts := strings.Split(pattern, "*")
	for i, part := range parts {
		parts[i] = regexp.QuoteMeta(part)
	}
	return regexp.Compile("^" + strings.Join(parts, ".*") + "$")
}

// Count returns the number of workers.
func (s *Snapshot) Count() int { return len(s.byID) }

// Worker returns the worker with the id, nil if there is none.
func (s *Snapshot) Worker(id string) *Worker { return s.byID[id] }

// Mode selects which workers take part in a matching.
type Mode string

const (
	// ModeAll is the matching during the write request: every worker takes part.
	ModeAll Mode = ""
	// ModeDeferred is the later matching, from the queue: workers which need `previous` are left out, they were
	// matched in the request.
	ModeDeferred Mode = "deferred"
	// ModeOnlyPrevious is the part of a deferred matching which has to happen in the request: only the workers which
	// need `previous`.
	ModeOnlyPrevious Mode = "onlyPrevious"
)

// Candidates returns the active workers which listen to the event and have a pattern for the type, ordered by
// priority, limited by the mode.
func (s *Snapshot) Candidates(event, elementType string, mode Mode) []*Worker {
	var result []*Worker
	seen := map[string]bool{}
	add := func(w *Worker) {
		if seen[w.ID] || !w.Active() || !w.events[event] {
			return
		}
		if (mode == ModeDeferred && w.UsesPrevious) || (mode == ModeOnlyPrevious && !w.UsesPrevious) {
			return
		}
		seen[w.ID] = true
		result = append(result, w)
	}
	for _, w := range s.exact[elementType] {
		add(w)
	}
	if !s.internal[elementType] {
		for _, w := range s.wildcards {
			for _, expression := range w.wildcard {
				if expression.MatchString(elementType) {
					add(w)
					break
				}
			}
		}
	}
	sortWorkers(result)
	return result
}

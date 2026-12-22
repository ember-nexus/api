package workers

import "sync"

// maxSelectorStates bounds the memory of the selector: states of workers which are not asked for anymore are dropped.
const maxSelectorStates = 4096

// Selector implements smooth weighted round robin (the algorithm of nginx) over the priority queues of workers.
// Only queues which hold jobs take part, so an empty queue never blocks the others; their weights decide the share.
type Selector struct {
	mu      sync.Mutex
	current map[string]map[string]int
}

// NewSelector returns an empty selector.
func NewSelector() *Selector {
	return &Selector{current: map[string]map[string]int{}}
}

// Pick returns the priority to read from, "" if every queue is empty. Priorities are checked in the order of
// `order`, which breaks ties (e.g. high, normal, low).
func (s *Selector) Pick(workerID string, order []string, weights map[string]int, nonEmpty map[string]bool) string {
	s.mu.Lock()
	defer s.mu.Unlock()
	state, ok := s.current[workerID]
	if !ok {
		if len(s.current) >= maxSelectorStates {
			for key := range s.current { // arbitrary entry, the state is only a fairness hint
				delete(s.current, key)
				break
			}
		}
		state = map[string]int{}
		s.current[workerID] = state
	}
	total := 0
	best := ""
	for _, priority := range order {
		if !nonEmpty[priority] {
			continue
		}
		weight := weights[priority]
		if weight < 1 {
			weight = 1
		}
		total += weight
		state[priority] += weight
		if best == "" || state[priority] > state[best] {
			best = priority
		}
	}
	if best == "" {
		return ""
	}
	state[best] -= total
	return best
}

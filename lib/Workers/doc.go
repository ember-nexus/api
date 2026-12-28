// Package workers is the in-process copy of the workers of the Ember Nexus API: it knows which workers exist, decides
// which of them get a job for an event (event, type patterns, rule, exclusive keys) and picks the priority queue
// which the endpoint `next` reads from.
//
// The module knows nothing about Expr: rules are evaluated by an Evaluator which the caller provides, see the
// extension package for the glue. The set of workers is an immutable Snapshot with a version, replaced as a whole.
package workers

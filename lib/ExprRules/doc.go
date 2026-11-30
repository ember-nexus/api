// Package exprrules evaluates batches of Expr (https://expr-lang.org) expressions, the rules of the schemas of the
// Ember Nexus API, inside of the API process.
//
// Rules are written by administrators and run on every write of a type, so compiling them per request (as the
// sandboxed expr-cli does for expressions of users) would be wasteful. Instead, compiled programs are cached per
// expression and per shape of the parameters, and a whole rule list is evaluated with one call.
//
// The package is pure Go (no cgo); the FrankenPHP extension which exposes it to PHP is in ./extension.
package exprrules

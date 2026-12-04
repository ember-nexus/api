// Package emberexpr is the shared Expr (https://expr-lang.org) code of Ember Nexus: compiling and running expressions
// with the same handling of parameters everywhere (see Compile and NormalizeNumbers), and the engine which evaluates
// batches of expressions, the rules of the schemas, inside of the API process.
//
// Rules are written by administrators and run on every write of a type, so compiling them per request (as the
// sandboxed expr-cli in ./cmd/expr-cli does for expressions of users) would be wasteful. Instead, compiled programs are
// cached per expression and per shape of the parameters, and a whole rule list is evaluated with one call.
//
// The package is pure Go (no cgo); the FrankenPHP extension which exposes it to PHP is in ./extension.
package emberexpr

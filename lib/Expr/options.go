package emberexpr

import (
	"fmt"
	"time"

	"github.com/expr-lang/expr"
)

// DefaultMaxGeoPositions is the default of Settings.MaxGeoPositions.
const DefaultMaxGeoPositions = 1000

// Contexts in which Ember Nexus evaluates expressions, see FunctionContexts.
const (
	ContextRules      = "rules"
	ContextSearch     = "search"
	ContextPlayground = "playground"
)

// Settings configure the functions which Ember Nexus adds to Expr.
type Settings struct {
	// MaxGeoPositions is the maximum number of positions which one call of a geo function reads, summed over all of
	// its geometry arguments. 0 means DefaultMaxGeoPositions.
	MaxGeoPositions int `json:"maxGeoPositions"`
}

// DefaultSettings returns the settings which are used if nothing is configured.
func DefaultSettings() Settings {
	return Settings{MaxGeoPositions: DefaultMaxGeoPositions}
}

func (s Settings) normalized() Settings {
	if s.MaxGeoPositions <= 0 {
		s.MaxGeoPositions = DefaultMaxGeoPositions
	}
	return s
}

// Options returns the functions which every expression of Ember Nexus can use: schema rules, sources of embeddings,
// expressions of search steps and the playground of the documentation. It is the one place where functions are
// registered, so all of them see the same set.
func Options(settings Settings) []expr.Option {
	return geoOptions(settings.normalized())
}

// SearchOptions returns Options plus the functions which only the sandbox of the search (expr-cli) offers.
func SearchOptions(settings Settings) []expr.Option {
	return append(Options(settings), sleepFunction)
}

// FunctionContexts returns the contexts in which a custom function exists, ContextRules, ContextSearch and
// ContextPlayground for the functions of Options.
func FunctionContexts(name string) []string {
	if name == "sleep" {
		return []string{ContextSearch}
	}
	return []string{ContextPlayground, ContextRules, ContextSearch}
}

// sleepFunction exists solely to let tests reliably exercise the timeout of the process (App\Service\ExpressionService)
// without depending on how fast the host CPU can churn through a busy loop. The process is killed on timeout, so it
// can not block the API.
var sleepFunction = expr.Function(
	"sleep",
	func(params ...any) (any, error) {
		milliseconds, ok := params[0].(int)
		if !ok {
			return nil, fmt.Errorf("sleep: expected an int argument")
		}
		time.Sleep(time.Duration(milliseconds) * time.Millisecond)

		return nil, nil
	},
	new(func(int) any),
)

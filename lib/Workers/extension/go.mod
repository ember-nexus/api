module github.com/ember-nexus/api/lib/Workers/extension

go 1.27.0

require (
	github.com/dunglas/frankenphp v1.14.1
	github.com/ember-nexus/api/lib/Expr v0.0.0
	github.com/ember-nexus/api/lib/Workers v0.0.0
)

// local development only: the image build maps the modules to the checked out sources, see docker/api/Dockerfile
replace github.com/ember-nexus/api/lib/Workers => ../

replace github.com/ember-nexus/api/lib/Expr => ../../Expr

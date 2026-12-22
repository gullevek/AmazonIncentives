default: help

help: ## Show this help
	@echo "Usage: make <target>"
	@echo ""
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z_-]+:.*## / {printf "  \033[36m%-17s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

audit: ## composer audit of the runtime dependencies
	composer audit --no-dev --no-scripts --no-plugins --no-interaction
update: ## Update the composer autoloader (dump-autoload), run by the other targets
	composer dump-autoload
# 	@$(MAKE) audit
# always run composer update on self and www
# www uses a classmap on lib/, dump-autoload picks up new classes
package-update: ## composer update of all packages, then dump-autoload
	composer update
	@$(MAKE) update

check: format-check lint test ## All checks: code style, phan, phpstan and tests
check-all: format-check lint-all test-all ## All checks on all supported PHP versions

format-check: ## Check the code style (phpcs)
	composer run-script format-check

format: ## Fix the code style (phpcbf)
	composer run-script format

lint: lint-syntax lint-phan lint-phpstan ## Static analysis with phan and phpstan

lint-syntax: ## PHP syntax check of all php files (parallel-lint)
	composer run-script parallel-lint

lint-phan: ## Static analysis with phan
	composer run-script phan

lint-phpstan: ## Static analysis with phpstan
	composer run-script phpstan

test: update ## Tests without the live AWS sandbox tests
	composer test

test-sandbox: update ## Live AWS sandbox tests only, needs test/.env
	composer test-sandbox

# PHP versions for test-all/lint-all: all versions matching require.php in composer.json,
# a local php<major>.<minor> binary if it exists, else the docker image php:<major>.<minor>-cli
#   PHP_MAX=8.4             cap the highest version
#   PHP_VERSIONS="8.2 8.5"  override the list completely
#   PHP_RUNNER=docker       only docker (local: only local binaries, default auto)
php-versions: ## List the PHP versions for test-all/lint-all and how they run (local binary or docker)
	test/php-versions.sh list

test-all: update ## Tests on all supported PHP versions (local binary or docker), without the sandbox tests
	test/php-versions.sh test

lint-all: ## PHP syntax check of src and test with php-parallel-lint on all supported PHP versions (local binary or docker)
	test/php-versions.sh lint

coverage: update ## Line coverage, fails below 100%
	composer coverage

coverage-report: update ## Line coverage HTML report in build/coverage-report
	composer coverage-report

coverage-branch: update ## Branch/path coverage HTML in build/coverage-branch, fails below 100% branches (Xdebug, slow)
	composer coverage-branch

mutation: update ## Mutation testing with Infection (install: phive install), report in build/infection
	composer mutation

.PHONY: all update format-check format lint lint-phan lint-phpstan test test-sandbox coverage coverage-report coverage-branch mutation php-versions test-all lint-all

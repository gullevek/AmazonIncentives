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

check: update format-check lint test ## All checks: code style, phan, phpstan and tests

format-check: update ## Check the code style (phpcs)
	composer run-script format-check

format: update ## Fix the code style (phpcbf)
	composer run-script format

lint: update ## Static analysis with phan and phpstan
	composer run-script phan
	composer run-script phpstan

lint-phan: update ## Static analysis with phan
	composer run-script phan

lint-phpstan: update ## Static analysis with phpstan
	composer run-script phpstan

test: update ## Tests without the live AWS sandbox tests
	composer test

test-sandbox: update ## Live AWS sandbox tests only, needs test/.env
	composer test-sandbox

coverage: update ## Line coverage, fails below 100%
	composer coverage

coverage-report: update ## Line coverage HTML report in build/coverage-report
	composer coverage-report

coverage-branch: update ## Branch/path coverage HTML in build/coverage-branch, fails below 100% branches (Xdebug, slow)
	composer coverage-branch

mutation: update ## Mutation testing with Infection (install: phive install), report in build/infection
	composer mutation

.PHONY: all update format-check format lint lint-phan lint-phpstan test test-sandbox coverage coverage-report coverage-branch mutation

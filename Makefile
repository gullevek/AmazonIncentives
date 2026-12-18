default:

audit:
	cd www && composer audit --no-dev --no-scripts --no-plugins --no-interaction
update:
	cd www && composer dump-autoload
# 	@$(MAKE) audit
# always run composer update on self and www
# www uses a classmap on lib/, dump-autoload picks up new classes
package-update:
	composer update
	cd www && composer update
	@$(MAKE) update

check: update format-check lint test

format-check: update
	composer run-script format-check

format: update
	composer run-script format

lint: update
	composer run-script phan
	composer run-script phpstan

lint-phan: update
	composer run-script phan

lint-phpstan: update
	composer run-script phpstan

# Tests, without live AWS sandbox tests
test: update
	composer test

# Live AWS sandbox tests only, needs test/.env
test-sandbox: update
	composer test-sandbox

# Line coverage, fails below 100%
coverage: update
	composer coverage

# Line coverage HTML report in build/coverage-report
coverage-report: update
	composer coverage-report

# Branch/path coverage HTML in build/coverage-branch (Xdebug only, slow)
coverage-branch: update
	composer coverage-branch

# Mutation testing with Infection (install: phive install), report in build/infection
mutation: update
	composer mutation

.PHONY: all update format-check format lint lint-phan lint-phpstan test test-sandbox coverage coverage-report coverage-branch mutation

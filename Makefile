default:

# always run composer update on self and www
# www uses a classmap on lib/, dump-autoload picks up new classes
update:
	composer update
	composer update
	composer dump-autoload
#	composer audit --no-dev --no-scripts --no-plugins --no-interaction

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

# Tests
test: update
	composer test

# Line coverage, fails below 100%
coverage: update
	composer coverage

# Line coverage HTML report in build/coverage-report
coverage-report: update
	composer coverage-report

# Branch/path coverage HTML in build/coverage-branch (Xdebug only, slow)
coverage-branch: update
	composer coverage-branch

.PHONY: all update format-check format lint lint-phan lint-phpstan test coverage coverage-report coverage-branch

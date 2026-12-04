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

.PHONY: all update format-check format lint lint-phan lint-phpstan test

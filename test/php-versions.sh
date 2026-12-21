#!/usr/bin/env bash
# Run a command on all PHP versions that match require.php in composer.json.
#
# usage: test/php-versions.sh list|lint|test
#   list  show the PHP versions and how each one is run (local binary or docker)
#   lint  syntax check of src/ and test/ with php-parallel-lint (composer dev dependency)
#   test  PHPUnit without the live AWS sandbox tests (group sandbox)
#
# Per version (PHP_RUNNER=auto): a local php<major>.<minor> binary (eg /usr/bin/php8.2) is used
# if it exists, else the official docker image php:<major>.<minor>-cli if docker is available,
# else the version is skipped. Dependencies are resolved per version in build/php-<version>
# (composer.json with platform.php set to the version, composer runs on the host),
# vendor/ and composer.lock of the project are not changed.
#
# environment:
#   PHP_VERSIONS="8.2 8.5"     override the version list completely
#   PHP_MAX=8.5                cap the highest version
#   PHP_DOCKER_VERSIONS="..."  versions docker can download (default: 7.4 to 8.6)
#   PHP_RUNNER=auto            auto (default): local binary, else docker; local: only local binaries;
#                              docker: only docker, also if a local binary exists

set -u

COMMAND="${1:-}"
case "$COMMAND" in
	list|lint|test) ;;
	*) echo "usage: $0 list|lint|test" >&2; exit 2 ;;
esac

# project root: the directory above this script
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2

PHP_DOCKER_VERSIONS="${PHP_DOCKER_VERSIONS:-7.4 8.0 8.1 8.2 8.3 8.4 8.5 8.6}"
PHP_RUNNER="${PHP_RUNNER:-auto}"
case "$PHP_RUNNER" in
	auto|local|docker) ;;
	*) echo "PHP_RUNNER must be auto, local or docker" >&2; exit 2 ;;
esac
COMPOSER_BIN="$(command -v composer || true)"
if [ -z "$COMPOSER_BIN" ]; then
	echo "composer not found" >&2
	exit 2
fi
if [ ! -f vendor/autoload.php ]; then
	echo "vendor/autoload.php not found, run composer install first" >&2
	exit 2
fi

DOCKER=""
if [ "$PHP_RUNNER" != "local" ] && command -v docker > /dev/null 2>&1 && docker info > /dev/null 2>&1; then
	DOCKER=docker
fi
if [ "$PHP_RUNNER" = "docker" ] && [ -z "$DOCKER" ]; then
	echo "PHP_RUNNER=docker, but docker is not available" >&2
	exit 2
fi

# version candidates: given list, else local binaries and docker versions, matching require.php
if [ -n "${PHP_VERSIONS:-}" ]; then
	VERSIONS="$PHP_VERSIONS"
else
	CANDIDATES=""
	if [ "$PHP_RUNNER" != "docker" ]; then
		CANDIDATES="$(compgen -c php | grep -E '^php[0-9]+\.[0-9]+$' | sed 's/^php//')"
	fi
	if [ -n "$DOCKER" ]; then
		CANDIDATES="$CANDIDATES $PHP_DOCKER_VERSIONS"
	fi
	# shellcheck disable=SC2016 # PHP code, $ is PHP, not shell
	VERSIONS="$(php -r '
		require "vendor/autoload.php";
		$require = json_decode((string)file_get_contents("composer.json"), true)["require"]["php"] ?? "*";
		$max = (string)getenv("PHP_MAX");
		$versions = array_unique(preg_split("/\s+/", trim($argv[1])) ?: []);
		usort($versions, "version_compare");
		foreach ($versions as $v) {
			if ($v === "" || ($max !== "" && version_compare($v, $max, ">"))) {
				continue;
			}
			// x.y.99: the newest patch version of the minor version
			if (Composer\Semver\Semver::satisfies($v . ".99", $require)) {
				echo $v, " ";
			}
		}' "$CANDIDATES")"
fi
if [ -z "${VERSIONS// /}" ]; then
	echo "No PHP versions found" >&2
	exit 1
fi

# how a version is run: local binary, docker or not available
runner() {
	if [ "$PHP_RUNNER" != "docker" ] && command -v "php$1" > /dev/null 2>&1; then
		echo local
	elif [ -n "$DOCKER" ]; then
		echo docker
	else
		echo none
	fi
}

# run php for a version in a directory: $1 version, $2 directory, rest: php arguments
run_php() {
	local version="$1" dir="$2"
	shift 2
	if [ "$(runner "$version")" = "local" ]; then
		(cd "$dir" && "php$version" "$@")
	else
		docker run --rm -u "$(id -u):$(id -g)" -v "$dir":/app -w /app "php:$version-cli" php "$@"
	fi
}

# PHP extensions the tests need (PHPUnit and the library), missing ones are printed
REQUIRED_EXTENSIONS="curl dom filter json libxml mbstring tokenizer xmlwriter"
missing_extensions() {
	# shellcheck disable=SC2016 # PHP code, $ is PHP, not shell
	local check='foreach (array_slice($argv, 1) as $e) { if (!extension_loaded($e)) { echo $e, " "; } }'
	if [ "$(runner "$1")" = "local" ]; then
		# shellcheck disable=SC2086
		"php$1" -r "$check" -- $REQUIRED_EXTENSIONS
	else
		# shellcheck disable=SC2086
		docker run --rm "php:$1-cli" php -r "$check" -- $REQUIRED_EXTENSIONS
	fi
}

# copy of the project files (tracked and new, not ignored) with dependencies for the version
prepare() {
	local version="$1" dir="$ROOT/build/php-$1"
	mkdir -p "$dir"
	# project files: tracked and new files that are not ignored
	local files
	files="$(git ls-files --cached --others --exclude-standard | LC_ALL=C sort)"
	# files of a previous copy that are not in the project any more are removed, one by one
	# (vendor/ and composer.lock of the copy belong to the version and stay)
	LC_ALL=C comm -23 \
		<(cd "$dir" && find . -path ./vendor -prune -o -type f ! -name composer.lock -print | sed 's#^\./##' | LC_ALL=C sort) \
		<(echo "$files") \
		| while IFS= read -r file; do rm -f "$dir/$file"; done
	# copy, deleted but still tracked files are skipped
	echo "$files" | tr '\n' '\0' | xargs -0 tar --ignore-failed-read -cf - 2> /dev/null | tar -xf - -C "$dir"
	# dependencies for this PHP version, composer runs on the host
	(cd "$dir" \
		&& php "$COMPOSER_BIN" config platform.php "$version.99" \
		&& php "$COMPOSER_BIN" update --no-interaction --no-progress --quiet) || return 1
	echo "$dir"
}

FAILED=()
SKIPPED=()
for VERSION in $VERSIONS; do
	RUNNER="$(runner "$VERSION")"
	if [ "$COMMAND" = "list" ]; then
		printf "PHP %-5s %s\n" "$VERSION" "$RUNNER"
		continue
	fi
	echo "=== PHP $VERSION ($RUNNER) ==="
	if [ "$RUNNER" = "none" ]; then
		echo "no php$VERSION binary and no docker, skipped"
		SKIPPED+=("$VERSION")
		continue
	fi
	if [ "$RUNNER" = "docker" ] && ! docker image inspect "php:$VERSION-cli" > /dev/null 2>&1 \
		&& ! docker pull -q "php:$VERSION-cli" > /dev/null; then
		echo "docker image php:$VERSION-cli not available, skipped"
		SKIPPED+=("$VERSION")
		continue
	fi
	case "$COMMAND" in
		lint)
			# php-parallel-lint from the dependencies of this version: it checks with the PHP version
			# that runs it (the project vendor/ is installed for the newest PHP version)
			DIR="$(prepare "$VERSION")" || { echo "composer update failed"; FAILED+=("$VERSION"); continue; }
			if [ ! -f "$DIR/vendor/bin/parallel-lint" ]; then
				echo "php-parallel-lint/php-parallel-lint is not in require-dev of composer.json"
				FAILED+=("$VERSION")
				continue
			fi
			run_php "$VERSION" "$DIR" vendor/bin/parallel-lint --no-progress src test || FAILED+=("$VERSION")
			;;
		test)
			MISSING="$(missing_extensions "$VERSION" | xargs)"
			if [ -n "$MISSING" ]; then
				echo "PHP $VERSION ($RUNNER) has no PHP extension: $MISSING, skipped"
				SKIPPED+=("$VERSION")
				continue
			fi
			DIR="$(prepare "$VERSION")" || { echo "composer update failed"; FAILED+=("$VERSION"); continue; }
			run_php "$VERSION" "$DIR" vendor/bin/phpunit --no-coverage --exclude-group sandbox || FAILED+=("$VERSION")
			;;
	esac
done

[ "$COMMAND" = "list" ] && exit 0
echo
echo "PHP versions: $VERSIONS"
[ "${#SKIPPED[@]}" -gt 0 ] && echo "skipped: ${SKIPPED[*]}"
if [ "${#FAILED[@]}" -gt 0 ]; then
	echo "FAILED: ${FAILED[*]}"
	exit 1
fi
echo "all OK"

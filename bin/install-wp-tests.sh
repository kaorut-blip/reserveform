#!/usr/bin/env bash
#
# Downloads WordPress core and the WordPress PHPUnit test library, then writes wp-tests-config.php.
# The database must already exist (it is NOT created or dropped by this script).
#
# Usage: bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version]
#   wp-version: "latest" (default) or an exact version such as 6.4
#
# Only point this at a throwaway test database: the test suite empties it on every run.

set -euo pipefail

if [ $# -lt 3 ]; then
	echo "usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version]"
	exit 1
fi

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-localhost}
WP_VERSION=${5-latest}

TMP_ROOT=${TMPDIR-/tmp}
TMP_ROOT=${TMP_ROOT%/}
WP_TESTS_DIR=${WP_TESTS_DIR-$TMP_ROOT/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMP_ROOT/wordpress}
WP_CORE_DIR=${WP_CORE_DIR%/}

if [ "$WP_VERSION" = "latest" ]; then
	WP_VERSION=$(curl -fsSL https://api.wordpress.org/core/version-check/1.7/ \
		| php -r '$d = json_decode( stream_get_contents( STDIN ), true ); echo $d["offers"][0]["current"];')
fi
echo "Installing WordPress ${WP_VERSION} test environment"

# WordPress core.
if [ ! -f "$WP_CORE_DIR/wp-settings.php" ]; then
	mkdir -p "$WP_CORE_DIR"
	curl -fsSL "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" | tar -xz --strip-components=1 -C "$WP_CORE_DIR"
fi

# Test library from the wordpress-develop repository (same version tag).
if [ ! -f "$WP_TESTS_DIR/includes/functions.php" ]; then
	SRC=$(mktemp -d)
	git clone --quiet --depth=1 --branch "$WP_VERSION" --filter=blob:none --sparse \
		https://github.com/WordPress/wordpress-develop.git "$SRC"
	git -C "$SRC" sparse-checkout set tests/phpunit/includes tests/phpunit/data
	mkdir -p "$WP_TESTS_DIR"
	cp -R "$SRC/tests/phpunit/includes" "$SRC/tests/phpunit/data" "$WP_TESTS_DIR/"
	cp "$SRC/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"
	rm -rf "$SRC"

	CONFIG="$WP_TESTS_DIR/wp-tests-config.php"
	sed -i.bak -E "s#(dirname\( __FILE__ \)|__DIR__) \. '/src/'#'${WP_CORE_DIR}/'#" "$CONFIG"
	sed -i.bak "s/youremptytestdbnamehere/${DB_NAME}/" "$CONFIG"
	sed -i.bak "s/yourusernamehere/${DB_USER}/" "$CONFIG"
	sed -i.bak "s/yourpasswordhere/${DB_PASS}/" "$CONFIG"
	sed -i.bak "s|localhost|${DB_HOST}|" "$CONFIG"
	rm -f "$CONFIG.bak"
fi

echo "WordPress core: $WP_CORE_DIR"
echo "Test library:   $WP_TESTS_DIR"

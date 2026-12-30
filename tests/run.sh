#!/bin/bash
# Runs the tests against a fresh WordPress with SQLite. Usage: tests/run.sh [WordPress version]
# With BIGWIDE_CHARSET=utf8, the database can't store emoji, like those of old sites.
# Downloads are kept in $BIGWIDE_WP_CACHE (default: ~/.cache/bigwide-wp). Needs PHP with pdo_sqlite, gd and dom, curl and unzip.
set -euo pipefail
VERSION="${1:-7.2}"
PORT="${PORT:-8897}"
HERE="$(cd "$(dirname "$0")" && pwd -P)"
CACHE="${BIGWIDE_WP_CACHE:-$HOME/.cache/bigwide-wp}"
mkdir -p "$CACHE"
get() { [ -s "$CACHE/$1" ] || { curl -fsSL -o "$CACHE/$1.part" "$2" && mv "$CACHE/$1.part" "$CACHE/$1"; }; }
get "wordpress-$VERSION.zip" "https://downloads.wordpress.org/release/wordpress-$VERSION.zip"
get sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.zip
get host-meta.zip https://downloads.wordpress.org/plugin/host-meta.zip

DIR="$(mktemp -d)"
SERVER=
# The server’s workers don’t end with it.
trap '[ -z "$SERVER" ] || { pkill -P "$SERVER"; kill "$SERVER"; } 2>/dev/null || true; rm -rf "$DIR"' EXIT
unzip -q "$CACHE/wordpress-$VERSION.zip" -d "$DIR"
WP="$DIR/wordpress"
unzip -q "$CACHE/sqlite.zip" -d "$WP/wp-content/plugins"
unzip -q "$CACHE/host-meta.zip" -d "$WP/wp-content/plugins"
cp "$WP/wp-content/plugins/sqlite-database-integration/db.copy" "$WP/wp-content/db.php"
cp -R "$HERE/../bigwide" "$WP/wp-content/plugins/bigwide"
mkdir -p "$WP/wp-content/mu-plugins" "$WP/remote"
cp "$HERE/remote.php" "$WP/wp-content/mu-plugins/remote.php"
cp "$HERE/wp-config.php" "$WP/wp-config.php"

# Its stack traces would put the plugin into the log for warnings of WordPress itself.
export XDEBUG_MODE=off
export WP_DIR="$WP" WP_ORIGIN="http://localhost:$PORT"
php "$HERE/install.php"
PHP_CLI_SERVER_WORKERS=4 php -d display_errors=0 -S "localhost:$PORT" -t "$WP" "$HERE/router.php" >"$DIR/server.log" 2>&1 &
SERVER=$!
for _ in $(seq 50); do curl -s -o /dev/null "$WP_ORIGIN/" && break; sleep .1; done
php -d display_errors=0 "$HERE/tests.php" || { STATUS=$?; grep -A8 "PHP Fatal" "$WP/debug.log" | head -40 || true; grep -vE "Accepted|Closing" "$DIR/server.log" | tail -${LOG_LINES:-0}; exit $STATUS; }

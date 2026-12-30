#!/usr/bin/env bash
# Runs the test suite against a THROWAWAY WordPress + WooCommerce site.
# The database of that site is wiped before every test file. See tests/README.md.
set -euo pipefail

: "${WPR_TEST_WP:?Set WPR_TEST_WP to the path of a throwaway WordPress install}"
[ -f "$WPR_TEST_WP/.wpraffle-test-site" ] || { echo "Refusing to run: $WPR_TEST_WP/.wpraffle-test-site is missing." >&2; exit 2; }

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
THEME_DIR="${WPR_THEME_DIR:-$PLUGIN_DIR/../wpraffle-theme}"
PORT="${WPR_TEST_PORT:-8099}"
export WPR_TEST_URL="http://127.0.0.1:$PORT"

WP_CLI="${WP_CLI:-wp}"
wpc() { php -d memory_limit=512M "$(command -v "$WP_CLI" || echo "$WP_CLI")" --allow-root --path="$WPR_TEST_WP" "$@"; }

SNAPSHOT="$(mktemp)"; LOG="$(mktemp)"; SERVER=""
cleanup() { [ -n "$SERVER" ] && kill "$SERVER" 2>/dev/null; wpc db reset --yes >/dev/null 2>&1; wpc db import "$SNAPSHOT" >/dev/null 2>&1; rm -f "$SNAPSHOT" "$LOG"; }

copy_into() { rm -rf "$2"; mkdir -p "$2"; (cd "$1" && tar --exclude=.git -cf - .) | (cd "$2" && tar -xf -); }
copy_into "$PLUGIN_DIR" "$WPR_TEST_WP/wp-content/plugins/wpraffle"
HAS_THEME=0
if [ -d "$THEME_DIR" ]; then HAS_THEME=1; copy_into "$THEME_DIR" "$WPR_TEST_WP/wp-content/themes/wpraffle-theme"; fi

wpc db export "$SNAPSHOT" >/dev/null
trap cleanup EXIT

FAILED=0
reset() { wpc db reset --yes >/dev/null; wpc db import "$SNAPSHOT" >/dev/null; wpc plugin activate woocommerce wpraffle >/dev/null 2>&1; }

check() { # check <label> <output>
    echo "== $1"
    echo "$2" | grep -E "^(FAIL|==|Fatal|PHP Fatal|Warning)|WordPress database error" || true
    echo "$2" | grep -q "^== ALL PASSED" || FAILED=1
}
run() { reset; [ -n "${2:-}" ] && wpc theme activate "$2" >/dev/null 2>&1; check "$1" "$(wpc eval-file "$PLUGIN_DIR/tests/$1.php" 2>&1)"; }
run_http() { # run_http <label> [theme]
    reset; [ -n "${2:-}" ] && wpc theme activate "$2" >/dev/null 2>&1
    wpc eval-file "$PLUGIN_DIR/tests/http-setup.php" >/dev/null
    wpc option update siteurl "$WPR_TEST_URL" >/dev/null; wpc option update home "$WPR_TEST_URL" >/dev/null
    php -d memory_limit=512M -S "127.0.0.1:$PORT" -t "$WPR_TEST_WP" >"$LOG" 2>&1 & SERVER=$!
    sleep 2
    check "$1" "$(wpc eval-file "$PLUGIN_DIR/tests/$1.php" 2>&1)"
    kill "$SERVER"; wait "$SERVER" 2>/dev/null || true; SERVER=""
    if grep -E "PHP (Fatal|Warning)|WordPress database error|Uncaught" "$LOG" | grep -v "api.wordpress\|wp_update\|wp_version_check"; then FAILED=1; fi
}

run draws-refunds
run checkout-limits
run player-protection
run credit
run complaints
run harm
run dashboard
run form-steps
run account
run winners
run_http http-plugin
if [ "$HAS_THEME" = 1 ]; then
    run theme wpraffle-theme
    run_http http-theme wpraffle-theme
fi

[ "$FAILED" = 0 ] && echo "SUITE PASSED" || { echo "SUITE FAILED"; exit 1; }

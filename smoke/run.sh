#!/usr/bin/env bash
# Live smoke driver: brings up WordPress + WooCommerce + the plugin and
# runs smoke.php against a local beliq api/engine.
#
# Prerequisites (see README.md): the beliq api on :3000 and engine on :8000 are
# running on the host, and BELIQ_API_KEY is exported (a key valid for the local
# api). The store reaches the host api through host.docker.internal.
#
# BELIQ_BASE_URL points the store at a different api, production included. The
# store resolves it from inside a container, so the host-side preflight rewrites
# host.docker.internal back to localhost before probing.
#
# Usage:
#   BELIQ_API_KEY=... ./run.sh          # up, install, run the smoke (leaves the stack up)
#   ./run.sh retry                      # the later-invoice smoke against a stub on the host
#   BELIQ_API_KEY=... BELIQ_BASE_URL=https://api.beliq.eu ./run.sh
#   ./run.sh down                       # tear the stack down and wipe volumes
set -euo pipefail

cd "$(dirname "$0")"

SITE_URL="http://localhost:8091"
DC="docker compose"
WP() { $DC exec -T wpcli wp --path=/var/www/html "$@"; }
DEBUG_LOG=/var/www/html/wp-content/debug.log

if [[ "${1:-}" == "down" ]]; then
    $DC down -v
    exit 0
fi

MODE="${1:-full}"
SMOKE_FILE=/smoke/smoke.php
if [[ "$MODE" == "retry" ]]; then
    # The retry smoke needs no beliq API: a stub on the host answers from the
    # script each case sets (stub-router.php).
    STUB_PORT="${BELIQ_STUB_PORT:-8092}"
    STUB_DIR="$(mktemp -d)"
    BELIQ_STUB_DIR="$STUB_DIR" PHP_CLI_SERVER_WORKERS=4 php -S "0.0.0.0:$STUB_PORT" stub-router.php >/dev/null 2>&1 &
    STUB_PID=$!
    trap 'kill "$STUB_PID" 2>/dev/null; rm -rf "$STUB_DIR"' EXIT
    export BELIQ_API_KEY=blq_stub
    export BELIQ_BASE_URL="http://host.docker.internal:$STUB_PORT"
    SMOKE_FILE=/smoke/retry.php
    echo "== Stub beliq API on :$STUB_PORT =="
else
    : "${BELIQ_API_KEY:?export BELIQ_API_KEY (a key valid for the local api on :3000)}"
    export BELIQ_API_KEY
    export BELIQ_BASE_URL="${BELIQ_BASE_URL:-http://host.docker.internal:3000}"

    echo "== Preflight: api reachable =="
    PREFLIGHT_URL="${BELIQ_BASE_URL/host.docker.internal/localhost}/health/live"
    if ! curl -fsS -m 10 "$PREFLIGHT_URL" >/dev/null; then
        echo "FAIL: beliq api not reachable at $PREFLIGHT_URL" >&2
        echo "      For the local default, start the engine (:8000) and api (:3000) first (see README.md)." >&2
        exit 1
    fi
    echo "  ok ($PREFLIGHT_URL)"
fi

echo "== Bringing up the stack =="
$DC up -d --wait

echo "== Waiting for WordPress files to populate =="
for _ in $(seq 1 40); do
    if $DC exec -T wpcli test -f /var/www/html/wp-load.php 2>/dev/null; then break; fi
    sleep 2
done

echo "== Installing WordPress core =="
if ! WP core is-installed 2>/dev/null; then
    WP core install \
        --url="$SITE_URL" \
        --title="beliq WooCommerce smoke" \
        --admin_user=admin \
        --admin_password=admin \
        --admin_email=smoke@beliq.eu \
        --skip-email
fi

echo "== Installing + activating WooCommerce =="
WP plugin is-active woocommerce 2>/dev/null || WP plugin install woocommerce --activate
# WooCommerce's activation sets this transient, and the next wp-cli command that
# runs in the admin context (plugin activate does) meets the setup wizard's
# redirect on admin_init: wp-cli exits 0 with no output, and nothing is activated.
WP transient delete _wc_activation_redirect >/dev/null

echo "== Enabling HPOS (custom order tables) =="
WP option update woocommerce_feature_custom_order_tables_enabled yes >/dev/null
WP option update woocommerce_custom_orders_table_enabled yes >/dev/null

# Every notice, warning and deprecation from here on lands in debug.log, and the
# smoke fails on any line in it. The log starts empty just before the plugin
# activates, so what WordPress or WooCommerce logged while installing is not ours.
WP config set WP_DEBUG true --raw
WP config set WP_DEBUG_LOG true --raw
WP config set WP_DEBUG_DISPLAY false --raw
$DC exec -T wpcli rm -f "$DEBUG_LOG"

echo "== Activating the beliq plugin =="
WP plugin activate woocommerce-beliq
WP plugin is-active woocommerce-beliq || { echo "FAIL: the beliq plugin is not active" >&2; exit 1; }

echo "== Running the smoke ($SMOKE_FILE) on plugin tree $(git -C .. rev-parse --short HEAD)$(git -C .. diff --quiet HEAD -- || echo ' with uncommitted changes') =="
set +e
WP eval-file "$SMOKE_FILE"
code=$?
set -e

echo "== WP_DEBUG log =="
if $DC exec -T wpcli test -s "$DEBUG_LOG"; then
    echo "  FAIL: $DEBUG_LOG is not empty:" >&2
    $DC exec -T wpcli head -n 50 "$DEBUG_LOG" >&2
    [[ $code -eq 0 ]] && code=1
else
    echo "  empty"
fi

echo ""
if [[ $code -eq 0 ]]; then
    echo "SMOKE PASSED. Store left running at $SITE_URL (admin/admin). Tear down with: ./run.sh down"
else
    echo "SMOKE FAILED (exit $code). Store left up for inspection at $SITE_URL. Tear down with: ./run.sh down" >&2
fi
exit $code

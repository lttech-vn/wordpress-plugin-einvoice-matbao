#!/usr/bin/env bash
# Checks monitoring end to end against a real Rustrak (compose profile `rustrak`, pinned version):
# runs the invoice workflow against the fake Mat Bao of tests/e2e, then asserts through the Rustrak API
# that the metrics, the N+1 performance issue, the queue latency and the status sync check-in arrived.
#
#   scripts/rustrak-verify.sh
#
# Needs a running stack (`docker compose up -d`). It changes the dev site: sets the admin password
# (tests/e2e/setup-site.sh), adds the E2E markers to wp-config.php and creates throwaway orders.
# The monitoring constants it sets are removed on exit.
set -euo pipefail

cd "$(dirname "$0")/.."

if docker compose version >/dev/null 2>&1; then
	compose=(docker compose)
else
	compose=(docker-compose)
fi
export EINV_COMPOSE="${compose[*]}"

env_value() { # name default: reads NAME from the environment, then .env.
	local value="${!1:-}"
	if [ -z "$value" ] && [ -f .env ]; then
		value="$(sed -n "s/^$1=//p" .env | tail -1)"
	fi
	printf '%s' "${value:-$2}"
}

port="$(env_value EINV_RUSTRAK_PORT 18099)"
api="http://127.0.0.1:${port}"
email="dev@example.com"
password="devpassword123"
tmp="$(mktemp -d)"
jar="$tmp/cookies"

wpx() { "${compose[@]}" exec -T wordpress "$@"; }
wp() { wpx wp --path=/var/www/html "$@" 2> >(grep -v -i 'deprecated' >&2); }
rk() { curl -fsS -b "$jar" "$api$1"; }

constants=(EINVOICE_MATBAO_SENTRY_DSN EINVOICE_MATBAO_SENTRY_ENABLED EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE)
cleanup() {
	local name
	for name in "${constants[@]}"; do
		wp config delete "$name" --type=constant >/dev/null 2>&1 || true
	done
	wp db query "DELETE FROM wp_einvoice_matbao_invoice WHERE reference LIKE 'RVSTK%'" >/dev/null 2>&1 || true
	rm -rf "$tmp"
}
trap cleanup EXIT

failures=0
check() { # description, then a command that succeeds when the assertion holds.
	local description="$1"
	shift
	local i
	for _ in $(seq 1 20); do
		if "$@" >/dev/null 2>&1; then
			echo "PASS $description"
			return 0
		fi
		sleep 1
	done
	echo "FAIL $description"
	failures=$((failures + 1))
}

echo "Starting Rustrak on port $port ..."
"${compose[@]}" --profile rustrak up -d --wait rustrak

curl -fsS -c "$jar" -H 'content-type: application/json' \
	-d "{\"email\":\"$email\",\"password\":\"$password\"}" "$api/auth/login" >/dev/null
project="$(curl -fsS -b "$jar" -H 'content-type: application/json' \
	-d "{\"name\":\"einv-verify-$(date +%s)\",\"platform\":\"php\"}" "$api/api/projects")"
project_id="$(jq -r .id <<<"$project")"
dsn="$(jq -r .dsn <<<"$project")"
echo "Project $project_id created."

# The fake Mat Bao, the E2E mu-plugin seams and the credentials the fake accepts.
EINV_E2E_ADMIN_PASS="$(head -c 12 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')" tests/e2e/setup-site.sh >/dev/null

wp config set EINVOICE_MATBAO_SENTRY_DSN "$dsn" --type=constant >/dev/null
wp config set EINVOICE_MATBAO_SENTRY_ENABLED true --raw --type=constant >/dev/null
wp config set EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE 1 --raw --type=constant >/dev/null
# Sample every action transaction too (the UI value; the constants above cover the rest).
# shellcheck disable=SC2016 # PHP code for wp eval.
wp eval '( new LTTech\EinvoiceMatbao\Settings() )->save_monitoring( true, 1.0, 1.0 );' >/dev/null

site_url="$(wpx printenv EINV_SITE_URL)"
seam() { wpx curl -fsS -X POST -H 'content-type: application/json' -d "$2" "$site_url/?rest_route=/einv-e2e/v1$1"; }

seam /reset '{}' >/dev/null
# A completed order, as a checkout would leave it, then the queue the way a runner does.
seam /order '{"lines":[{"sku":"E2E-SVC","qty":1}],"status":"completed"}' >/dev/null
wp action-scheduler run --force >/dev/null

# Rows stuck in `sending` for the recovery sweep: more than five of them make a per-invoice read loop.
wp db query "INSERT INTO wp_einvoice_matbao_invoice (order_id, reference, status, created_at, updated_at) SELECT 900000 + seq, CONCAT('RVSTK', seq), 'sending', NOW(), NOW() - INTERVAL 1 HOUR FROM seq_1_to_60" >/dev/null
wp eval 'as_enqueue_async_action( "einvoice_matbao_recover_stuck_invoices", array(), "einvoice-matbao" );' >/dev/null
wp action-scheduler run --force --hooks=einvoice_matbao_recover_stuck_invoices >/dev/null

wp eval 'as_enqueue_async_action( "einvoice_matbao_status_sync", array(), "einvoice-matbao" );' >/dev/null
wp action-scheduler run --force --hooks=einvoice_matbao_status_sync >/dev/null

metrics_present() {
	local names name
	names="$(rk "/api/projects/$project_id/metrics" | jq -r '.[].name')"
	for name in einvoice.invoice.created einvoice.matbao.request.duration einvoice.queue.latency; do
		grep -qx "$name" <<<"$names" || return 1
	done
}
# einvoice.invoice.failed is a counter that only exists once an invoice failed: provoke one (a 503 from the fake).
failed_metric_present() { rk "/api/projects/$project_id/metrics" | jq -e 'any(.[]; .name == "einvoice.invoice.failed")'; }
n_plus_one_present() {
	rk "/api/projects/$project_id/issues?category=performance" | jq -e 'any(.items[]; .title | contains("einvoice_matbao_attempt"))'
}
queue_latency_present() {
	local id
	for id in $(rk "/api/projects/$project_id/transactions" | jq -r '.items[] | select(.transaction_name == "einvoice_matbao_create_draft") | .id'); do
		rk "/api/projects/$project_id/transactions/$id" | jq -e '.data.contexts.trace.data | has("queue.latency_ms")' && return 0
	done
	return 1
}
status_sync_check_in_ok() {
	rk "/api/projects/$project_id/monitors" | jq -e 'any(.[]; (.slug | startswith("einvoice-matbao-status-sync-")) and any(.environments[]; any(.recent_checkins[]; .status == "ok")))'
}

# A failing create-invoice (the fake answers 503) leaves a failed invoice and counts it.
wpx curl -fsS -X POST -H 'content-type: application/json' \
	-d '{"endpoint":"create-invoice","steps":[{"http":503},{"http":503},{"http":503}]}' http://127.0.0.1:8099/__control/script >/dev/null
seam /order '{"lines":[{"sku":"E2E-SVC","qty":1}],"status":"completed"}' >/dev/null
wp action-scheduler run --force >/dev/null
wpx curl -fsS -X POST http://127.0.0.1:8099/__control/reset >/dev/null

check "metrics einvoice.invoice.created, einvoice.matbao.request.duration and einvoice.queue.latency arrived" metrics_present
check "metric einvoice.invoice.failed arrived" failed_metric_present
check "performance issue N+1 on einvoice_matbao_attempt arrived" n_plus_one_present
check "transaction einvoice_matbao_create_draft has queue.latency_ms" queue_latency_present
check "status sync cron monitor has an ok check-in" status_sync_check_in_ok

if [ "$failures" -ne 0 ]; then
	echo "$failures assertion(s) failed." >&2
	exit 1
fi
echo "All assertions passed (project $project_id on $api)."

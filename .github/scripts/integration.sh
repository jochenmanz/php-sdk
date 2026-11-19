#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
php --ri grpc
test_dir=$(mktemp -d)
export DAPR_TEST_COMPONENTS="$test_dir/components"
mkdir "$DAPR_TEST_COMPONENTS"
for component in tests/integration/components/*.yaml; do
    sed -e 's/redis:6379/127.0.0.1:6379/g' -e 's/meilisearch:7700/127.0.0.1:7700/g' \
        "$component" > "$DAPR_TEST_COMPONENTS/$(basename "$component")"
done

compose=(docker compose -p sdk-integration-ci -f .github/integration.compose.yml)
app_pid=''
# shellcheck disable=SC2317 # Invoked by the EXIT trap, including on startup failure.
cleanup() {
    result=$?
    trap - EXIT
    if (( result != 0 )); then
        cat "$test_dir/app.log" || true
        "${compose[@]}" logs --tail 200 || true
    fi
    if [[ -n "$app_pid" ]]; then
        kill -- -"$app_pid" 2>/dev/null || true
        wait "$app_pid" 2>/dev/null || true
    fi
    "${compose[@]}" down -v || true
    rm -rf "$test_dir"
    exit "$result"
}
trap 'cleanup' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Callbacks can arrive while a request waits on Dapr, so one PHP worker would deadlock.
PHP_CLI_SERVER_WORKERS=8 setsid php -S 127.0.0.1:9502 tests/integration/app.php > "$test_dir/app.log" 2>&1 &
app_pid=$!
"${compose[@]}" up -d --no-build
for _ in $(seq 1 60); do
    if curl --fail --silent http://localhost:3500/v1.0/healthz > /dev/null \
        && curl --fail --silent http://localhost:7700/health > /dev/null \
        && curl --fail --silent -H 'dapr-api-token: sdk-integration-token' http://localhost:3501/v1.0/healthz > /dev/null; then
        DAPR_TEST_BASE_URL=http://localhost:9502 \
            DAPR_TEST_BINARY_STORE=binarystore DAPR_TEST_SEARCH_STORE=search DAPR_TEST_VECTOR_STORE=vector \
            DAPR_TEST_AUTH_GRPC_ENDPOINT=localhost:50002 DAPR_TEST_AUTH_HTTP_URL=http://localhost:3501 \
            DAPR_TEST_AUTH_TOKEN=sdk-integration-token \
            vendor/bin/phpunit -c tests/integration/phpunit.xml --testdox --fail-on-skipped
        exit 0
    fi
    sleep 1
done
echo 'Dapr did not become healthy within 60 seconds' >&2
exit 1

#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
test_dir=$(mktemp -d)
export DAPR_TEST_COMPONENTS="$test_dir/components"
mkdir "$DAPR_TEST_COMPONENTS"
for component in tests/integration/components/*.yaml; do
    sed -e 's/redis:6379/127.0.0.1:6379/g' -e 's/meilisearch:7700/127.0.0.1:7700/g' \
        "$component" > "$DAPR_TEST_COMPONENTS/$(basename "$component")"
done

compose=(docker compose -p sdk-integration-ci -f .github/integration.compose.yml)
app_pid=''
mcp_pid=''
# shellcheck disable=SC2317 # Invoked by the EXIT trap, including on startup failure.
cleanup() {
    result=$?
    trap - EXIT
    if (( result != 0 )); then
        cat "$test_dir/app.log" "$test_dir/mcp.log" || true
        "${compose[@]}" logs --tail 200 || true
    fi
    if [[ -n "$app_pid" ]]; then
        kill -- -"$app_pid" 2>/dev/null || true
        wait "$app_pid" 2>/dev/null || true
    fi
    if [[ -n "$mcp_pid" ]]; then
        kill "$mcp_pid" 2>/dev/null || true
    fi
    "${compose[@]}" down -v || true
    rm -rf "$test_dir"
    exit "$result"
}
trap 'cleanup' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# The first sidecar does not listen on the default port of the SDK; see integration.compose.yml. The workers read this.
export DAPR_GRPC_PORT=3510

# Callbacks can arrive while a request waits on Dapr, so one PHP worker would deadlock.
PHP_CLI_SERVER_WORKERS=8 setsid php -S 127.0.0.1:9502 tests/integration/app.php > "$test_dir/app.log" 2>&1 &
app_pid=$!
# Dapr does not start when it cannot reach the MCP server of its resources.
php -S 127.0.0.1:9504 tests/integration/mcp-server.php > "$test_dir/mcp.log" 2>&1 &
mcp_pid=$!
for ((try = 0; try < 50; try++)); do
    curl --silent --max-time 1 --output /dev/null http://127.0.0.1:9504 && break
    sleep 0.1
done
kill -0 "$mcp_pid" # fails when another process has the port
"${compose[@]}" up -d --no-build

declare -A pending=(
    [daprd]=http://localhost:3500/v1.0/healthz
    [actor-daprd]=http://localhost:3501/v1.0/healthz
    [other-daprd]=http://localhost:3502/v1.0/healthz
    [mcp-daprd]=http://localhost:3503/v1.0/healthz
    [meilisearch]=http://localhost:7700/health
)
deadline=$((SECONDS + 60))
while (( SECONDS < deadline )); do
    for service in "${!pending[@]}"; do
        if curl --fail --silent --max-time 5 "${pending[$service]}" > /dev/null; then
            unset "pending[$service]"
        fi
    done
    if (( ${#pending[@]} == 0 )); then
        DAPR_TEST_BASE_URL=http://localhost:9502 \
            DAPR_TEST_BINARY_STORE=binarystore DAPR_TEST_SEARCH_STORE=search DAPR_TEST_VECTOR_STORE=vector \
            vendor/bin/phpunit -c tests/integration/phpunit.xml --testdox --fail-on-skipped
        exit 0
    fi
    sleep 1
done
# The exit trap shows the logs of every service.
echo "Not healthy within 60 seconds: ${!pending[*]}" >&2
exit 1

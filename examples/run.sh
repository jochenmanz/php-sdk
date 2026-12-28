#!/usr/bin/env bash
# Starts the examples as their readmes describe and checks the results. Without arguments it runs all of them:
#   examples/run.sh [quickstart] [frameworkless] [symfony] [laravel-rust] [pubsub] [actor] [workflow] [configuration] [secrets] [tracing]
# Needs `dapr init`, `composer install`, Rust for `laravel-rust`, and the ports 3500 to 3531, 5002, 8080 and 50001, and Zipkin on 9411, which `dapr init` starts.
set -euo pipefail

cd "$(dirname "$0")/.."
export PHP_CLI_SERVER_WORKERS=8
log=$(mktemp)
app='' # the option that tells `dapr stop` what to stop

# Without these, the Dapr CLI chooses free ports, and another process may take one before the sidecar has it. An option after them
# wins. All are below 32768, where Linux begins to take ports for outgoing connections.
ports=(--dapr-http-port 3500 --dapr-grpc-port 3510 --dapr-internal-grpc-port 3520 --metrics-port 3530)
second_ports=(--dapr-http-port 3501 --dapr-grpc-port 3511 --dapr-internal-grpc-port 3521 --metrics-port 3531)

start() { # app ID, then the other arguments of `dapr run`
    app="--app-id $1"
    : > "$log"
    dapr run "${ports[@]}" --app-id "$@" > "$log" 2>&1 &
}

stop() {
    [[ -n "$app" ]] || return 0
    # shellcheck disable=SC2086 # an option and its value
    dapr stop $app > /dev/null 2>&1 || true
    wait || true
    pkill -f 'php[0-9.]* -S 127.0.0.1:(8080|5002)' || true
    app=''
}

finish() {
    result=$?
    if (( result != 0 )); then
        echo "FAILED. Output of the app and its sidecar:" >&2
        cat "$log" >&2
    fi
    stop
    rm -f "$log"
    exit "$result"
}
trap finish EXIT

eventually() { # repeats a command until it succeeds
    for _ in $(seq 40); do
        if "$@" 2> /dev/null; then return 0; fi
        sleep 1
    done
    echo "gave up: $*" >&2
    return 1
}

prints() { grep -qE -- "$1" "$log"; }                      # the app or its sidecar has printed this
answers() { [[ "$(curl -fsS -m 10 "${@:2}")" =~ $1 ]]; }   # curl with these arguments returns this

quickstart() {
    start quickstart --app-port 8080 -- php -S 127.0.0.1:8080 examples/quickstart/index.php
    eventually answers '"item":"book"' -X POST localhost:8080/order -H 'Content-Type: application/json' -d '{"item":"book"}'
    eventually prints 'received order .*book'
    eventually dapr invoke --app-id quickstart --method order --data '{"item":"pen"}'
    eventually prints 'received order .*pen'
}

frameworkless() {
    start frameworkless --app-port 8080 --dapr-http-port 3500 -- php -S 127.0.0.1:8080 examples/frameworkless/index.php
    eventually answers '"status":"ok"' localhost:8080/
    eventually dapr publish --publish-app-id frameworkless --pubsub pubsub --topic orders --data '{"id": 1}'
    eventually prints 'order .*"id":1'
    eventually curl -fsS -X POST localhost:3500/v1.0/jobs/nightly-report \
        -d '{"dueTime": "1s", "data": {"format": "pdf"}, "overwrite": true}'
    eventually prints 'job nightly-report: .*pdf'
    eventually answers '^[0-9]+$' -X POST localhost:3500/v1.0/actors/Counter/a/method/increment
}

symfony() {
    composer install --no-interaction --no-progress --quiet --working-dir examples/symfony
    cd examples/symfony
    PHP_CLI_SERVER_WORKERS=16 start symfony --app-port 8080 -- php -S 127.0.0.1:8080 -t public public/index.php
    cd ../..
    eventually answers 'book' -X POST localhost:8080/cart/ada/book
    eventually answers 'book' -X POST localhost:8080/order/ada
    eventually answers '^\[\]$' localhost:8080/cart/ada
}

laravel-rust() {
    composer install --no-interaction --no-progress --quiet --working-dir examples/laravel-rust/laravel
    cargo build --quiet --locked --manifest-path examples/laravel-rust/gateway/Cargo.toml
    cd examples/laravel-rust/laravel
    start laravel --app-port 8080 -- php artisan serve --port=8080 --no-reload
    cd ../../..
    eventually answers '"readings":' localhost:8080/sensors/kitchen
    dapr run "${second_ports[@]}" --app-id gateway -- \
        cargo run --quiet --locked --manifest-path examples/laravel-rust/gateway/Cargo.toml
    eventually answers '"highest":23' localhost:8080/sensors/kitchen
}

pubsub() {
    start subscriber --app-port 5002 -- php -S 127.0.0.1:5002 examples/pubsub/subscriber.php
    receives_orders
    stop
    start subscriber -- php examples/pubsub/worker.php
    receives_orders
}

receives_orders() {
    eventually prints 'app is subscribed|Receiving events of pubsub/orders'
    dapr run "${second_ports[@]}" --app-id publisher -- php examples/pubsub/publisher.php
    eventually prints 'received: .*"id":5'
}

actor() {
    start counter --app-port 8080 --dapr-http-port 3500 -- php -S 127.0.0.1:8080 examples/actor/index.php
    eventually env DAPR_HTTP_PORT=3500 php examples/actor/client.php customer-7
    stop
    start counter --dapr-http-port 3500 -- php examples/actor/worker.php
    eventually env DAPR_HTTP_PORT=3500 php examples/actor/client.php customer-7
}

workflow() {
    start approvals --dapr-http-port 3500 --dapr-grpc-port 50001 -- php examples/workflow/worker.php
    eventually prints 'workflow worker is connected'
    DAPR_HTTP_PORT=3500 DAPR_GRPC_PORT=50001 timeout 120 php examples/workflow/index.php
}

configuration() {
    docker exec dapr_redis redis-cli MSET greeting 'hello||1' discount '5||1'
    start configured --resources-path examples/configuration/components -- php examples/configuration/worker.php
    eventually prints 'greeting = hello'
    docker exec dapr_redis redis-cli SET greeting 'good morning||2'
    eventually prints 'greeting = good morning'
    docker exec dapr_redis redis-cli DEL discount
    eventually prints 'discount was deleted'
}

secrets() {
    start secrets --resources-path examples/secrets/components -- php examples/secrets/index.php
    eventually prints 'The API key has 14 characters, the password 19'
}

tracing() {
    composer install --no-interaction --no-progress --quiet --working-dir examples/tracing
    app='--run-file examples/tracing/dapr.yaml'
    dapr run --run-file examples/tracing/dapr.yaml > "$log" 2>&1 &
    eventually answers '"total":12.5' -X POST localhost:8080/order -H 'Content-Type: application/json' -d '{"item":"book"}'
    # Zipkin returns whole traces, so a span of the other app proves that both apps are in one.
    eventually answers 'calculate the price' 'localhost:9411/api/v2/traces?serviceName=shop-app&limit=100'
    eventually answers 'dapr/pubsub/pubsub/orders' 'localhost:9411/api/v2/traces?serviceName=shop-app&limit=100'
}

(( $# > 0 )) || set -- quickstart frameworkless symfony laravel-rust pubsub actor workflow configuration secrets tracing
for example in "$@"; do
    echo "== $example"
    "$example"
    stop
done
echo "All examples work."

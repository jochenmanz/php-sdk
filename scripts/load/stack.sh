#!/bin/bash
# A Dapr without Docker for the load tests. DAPR_BIN is the folder with daprd, placement, scheduler and redis-server.
#   stack.sh start [app port]   Redis (with an append-only file, so that it survives a kill), placement, scheduler, sidecar
#   stack.sh stop
#   stack.sh kill daprd|redis|placement|scheduler      kill -9
#   stack.sh run daprd|redis|placement|scheduler [app port]
set -u
BIN=${DAPR_BIN:?Set DAPR_BIN to the folder with daprd, placement, scheduler and redis-server}
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
D=${LOAD_DIR:-/tmp/dapr-php-load}
HTTP=${DAPR_HTTP_PORT:-3599} GRPC=${DAPR_GRPC_PORT:-20999} REDIS=${REDIS_PORT:-20979}
mkdir -p "$D"

launch() { # name command...
    local name=$1; shift
    (cd "$D" && exec setsid "$@" >>"$D/$name.log" 2>&1 </dev/null) & echo $! >"$D/$name.pid"
}
end() { # signal name
    [ -f "$D/$2.pid" ] || return 0
    kill "$1" "$(cat "$D/$2.pid")" 2>/dev/null
    for _ in $(seq 100); do kill -0 "$(cat "$D/$2.pid")" 2>/dev/null || break; sleep .1; done
    kill -9 "$(cat "$D/$2.pid")" 2>/dev/null
    rm -f "$D/$2.pid"
}
run() {
    case $1 in
        redis)
            launch redis "$BIN/redis-server" --port "$REDIS" --dir "$D" --save "" --appendonly yes --notify-keyspace-events KEA
            for _ in $(seq 50); do (exec 3<>"/dev/tcp/127.0.0.1/$REDIS") 2>/dev/null && break; sleep .1; done ;;
        placement) launch placement "$BIN/placement" --port 20905 --healthz-port 20906 --metrics-port 20907 ;;
        scheduler) launch scheduler "$BIN/scheduler" --port 20915 --healthz-port 20916 --metrics-port 20917 \
            --etcd-data-dir "$D/etcd" --etcd-client-port 20918 ;;
        daprd)
            local app=(); [ -n "${2:-}" ] && app=(--app-port "$2")
            launch daprd "$BIN/daprd" --app-id load "${app[@]}" --dapr-http-port "$HTTP" --dapr-grpc-port "$GRPC" \
                --dapr-internal-grpc-port 20998 --metrics-port 20997 --resources-path "$D/components" \
                --placement-host-address localhost:20905 --scheduler-host-address localhost:20915 \
                --max-body-size "${MAX_BODY:-16Mi}" --log-level "${LOG_LEVEL:-info}"
            [ -n "${2:-}" ] && return 0
            for _ in $(seq 100); do curl -sf -m 1 -o /dev/null "localhost:$HTTP/v1.0/healthz" && return 0; sleep .2; done
            echo "The sidecar did not start; see $D/daprd.log" >&2; return 1 ;;
    esac
}
case ${1:-} in
    start)
        curl -sf -m 1 -o /dev/null "localhost:$HTTP/v1.0/healthz" && { echo "A sidecar is already running"; exit 1; }
        rm -rf "$D"; mkdir -p "$D/components"
        sed "s/REDIS_PORT/$REDIS/" "$HERE/components.yaml" >"$D/components/components.yaml"
        run redis; run placement; run scheduler; sleep 3; run daprd "${2:-}" ;;
    stop) for name in daprd scheduler placement redis; do end -TERM $name; done; rm -rf "$D/etcd" ;;
    kill) end -KILL "$2" ;;
    run) run "$2" "${3:-}" ;;
    *) sed -n '2,6s/^# \{0,1\}//p' "$0"; exit 1 ;;
esac

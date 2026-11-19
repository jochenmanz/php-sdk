#!/usr/bin/env bash
# Disposable native fixture for 009: Redis, a recording app, a daprd with that app as its app channel, a headless
# daprd, and (009/04) a daprd whose app channel is the SDK's ConfigurationReceiver. Needs DAPRD and REDIS_SERVER
# (paths to the binaries) and RUN_DIR (an empty, owned directory). FIXTURE_READY_TIMEOUT bounds the wait for
# readiness in seconds (default 60).
#
# Each process is recorded in RUN_DIR/pids as `<pid> <start time> <name>`, the start time read from /proc, so down.sh
# signals only processes that are still the ones started here. The PHP apps run one process each: an inherited
# PHP_CLI_SERVER_WORKERS is removed from their environment, so no unrecorded worker can outlive them. Startup refuses
# ports already in use. Every readiness check is cut off at the overall deadline, and a success that arrives after it
# does not count. When a process dies or the fixture is not ready in time, everything started so far is stopped and
# up.sh exits 1.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
: "${DAPRD:?path to daprd 1.19}" "${REDIS_SERVER:?path to redis-server}" "${RUN_DIR:?owned run directory}"
timeout_s="${FIXTURE_READY_TIMEOUT:-60}"
ports=(52379 52800 52801 52500 52501 52502 52092 52510 52511 52512 52093 52520 52521 52522 52094)

if [[ -e "$RUN_DIR/pids" ]]; then
  echo "RUN_DIR/pids exists: run down.sh for that fixture first" >&2
  exit 1
fi
for port in "${ports[@]}"; do
  if (exec 3<> "/dev/tcp/127.0.0.1/$port") 2> /dev/null; then
    echo "port $port is already in use" >&2
    exit 1
  fi
done

mkdir -p "$RUN_DIR/recorder" "$RUN_DIR/receiver" "$RUN_DIR/redis"
: > "$RUN_DIR/pids"
# This fixture uses local, unauthenticated components and must stay independent of the caller's SDK environment.
unset DAPR_API_TOKEN APP_API_TOKEN
trap 'echo "startup failed; stopping what started" >&2; RUN_DIR="$RUN_DIR" "$here/down.sh"' EXIT
trap 'exit 1' INT TERM

# start <name> <command...>: runs the command in the background with its output in RUN_DIR/<name>.log and records it
start() {
  local name="$1" interrupted=0
  shift
  # Defer an interrupt until teardown can find the new child in the ledger.
  trap 'interrupted=1' INT TERM
  "$@" > "$RUN_DIR/$name.log" 2>&1 &
  local pid=$! stat fields
  # A process that already exited has no start time; the readiness loop then reports it
  { IFS= read -r stat < "/proc/$pid/stat"; } 2> /dev/null || stat=''
  read -r -a fields <<< "${stat##*) }"
  echo "$pid ${fields[19]:-exited} $name" >> "$RUN_DIR/pids"
  trap 'exit 1' INT TERM
  ((interrupted == 0)) || exit 1
}

start redis "$REDIS_SERVER" --port 52379 --bind 127.0.0.1 --save '' --appendonly no --dir "$RUN_DIR/redis" \
  --notify-keyspace-events KEA
start recorder env -u PHP_CLI_SERVER_WORKERS RECORDER_DIR="$RUN_DIR/recorder" php -S 127.0.0.1:52800 \
  "$here/recorder.php"
# 009/04: the SDK's ConfigurationReceiver as the app channel of cfg-receiver
start receiver env -u PHP_CLI_SERVER_WORKERS RECEIVER_DIR="$RUN_DIR/receiver" php -S 127.0.0.1:52801 \
  "$here/receiver.php"
start daprd-app "$DAPRD" --app-id cfg-app --app-port 52800 --dapr-http-port 52500 --dapr-grpc-port 52501 \
  --dapr-internal-grpc-port 52502 --metrics-port 52092 --resources-path "$here/components" --log-level debug
start daprd-headless "$DAPRD" --app-id cfg-headless --dapr-http-port 52510 --dapr-grpc-port 52511 \
  --dapr-internal-grpc-port 52512 --metrics-port 52093 --resources-path "$here/components" --log-level debug
start daprd-receiver "$DAPRD" --app-id cfg-receiver --app-port 52801 --dapr-http-port 52520 --dapr-grpc-port 52521 \
  --dapr-internal-grpc-port 52522 --metrics-port 52094 --resources-path "$here/components" --log-level debug

now_ms() { echo $((${EPOCHREALTIME/./} / 1000)); }
deadline_ms=$(($(now_ms) + timeout_s * 1000))
# limit [cap seconds]: prints how long the next step may take, in seconds: at most the cap (default 2) and at most
# what is left before the deadline. Fails once the deadline has passed.
limit() {
  local left=$((deadline_ms - $(now_ms))) cap_ms=$((${1:-2} * 1000))
  ((left > 0)) || return 1
  ((left > cap_ms)) && left=$cap_ms
  printf '%d.%03d' $((left / 1000)) $((left % 1000))
}
http_ok() {
  local max
  max="$(limit)" || return 1
  curl -q -fs --noproxy '*' --max-time "$max" -o /dev/null "$1"
}
redis_ok() {
  local max
  max="$(limit)" || return 1
  timeout "$max" bash -c 'exec 3<> /dev/tcp/127.0.0.1/52379 && printf "PING\r\n" >&3 && read -r reply <&3 && [[ "$reply" == +PONG* ]]' \
    2> /dev/null
}
ready() {
  redis_ok \
    && http_ok http://127.0.0.1:52800/fixture-ready \
    && http_ok http://127.0.0.1:52801/healthz \
    && http_ok http://127.0.0.1:52500/v1.0/healthz \
    && http_ok http://127.0.0.1:52510/v1.0/healthz \
    && http_ok http://127.0.0.1:52520/v1.0/healthz \
    && (($(now_ms) <= deadline_ms))
}

while true; do
  while read -r pid _ name; do
    if ! kill -0 "$pid" 2> /dev/null; then
      echo "$name exited during startup; see $RUN_DIR/$name.log" >&2
      exit 1
    fi
  done < "$RUN_DIR/pids"
  if ready; then
    trap - EXIT
    echo healthy
    exit 0
  fi
  pause="$(limit 1)" || break
  sleep "$pause"
done
echo "not ready within ${timeout_s}s" >&2
exit 1

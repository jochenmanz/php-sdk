#!/usr/bin/env bash
# Check 6: experiment/dapr/run.sh <folder with daprd, placement and scheduler of Dapr 1.19>
set -euo pipefail
bin=$(cd "$1" && pwd); cd "$(dirname "$0")"
if pgrep -x 'daprd|placement|scheduler' > /dev/null; then echo "Somebody else runs Dapr here." >&2; exit 3; fi
work=$(mktemp -d); pids=()
trap 'kill "${pids[@]}" 2>/dev/null; wait 2>/dev/null; echo "logs: $work"' EXIT
"$bin/placement" --port 26740 --healthz-port 26741 --metrics-port 26742 > "$work/placement.log" 2>&1 & pids+=($!)
"$bin/scheduler" --port 26750 --healthz-port 26751 --metrics-port 26752 --etcd-data-dir "$work/etcd" --etcd-client-port 26753 --etcd-initial-cluster dapr-scheduler-server-0=http://localhost:26754 > "$work/scheduler.log" 2>&1 & pids+=($!)
sleep 3
"$bin/daprd" --app-id fiber-check --dapr-http-port 26700 --dapr-grpc-port 26710 --dapr-internal-grpc-port 26720 --metrics-port 26730 \
    --placement-host-address localhost:26740 --scheduler-host-address localhost:26750 --resources-path components > "$work/daprd.log" 2>&1 & pids+=($!)
export DAPR_HTTP_PORT=26700 DAPR_GRPC_PORT=26710
php check.php "$work/worker.log" && code=0 || code=$?
cat "$work/worker.log"
exit "$code"

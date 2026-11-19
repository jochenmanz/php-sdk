#!/usr/bin/env bash
# Stops only the processes up.sh recorded in RUN_DIR/pids, and only while each PID still has the start time recorded
# for it: a PID the kernel has since given to another process is never signalled. Sends SIGTERM, waits up to 5 s, then
# sends SIGKILL to the survivors and waits up to 2 s more. RUN_DIR/pids is removed only once every recorded process has
# exited and no fixture port has a listener. Otherwise the file is kept, the cause is reported, and down.sh exits 1.
: "${RUN_DIR:?owned run directory}"
[[ -f "$RUN_DIR/pids" ]] || exit 0
ports=(52379 52800 52801 52500 52501 52502 52092 52510 52511 52512 52093 52520 52521 52522 52094)

# ours <pid> <start time>: whether that PID is still the running process up.sh started (a zombie has exited)
ours() {
  local stat fields
  stat="$(cat "/proc/$1/stat" 2> /dev/null)" || return 1
  read -r -a fields <<< "${stat##*) }"
  [[ "${fields[0]}" != Z && "${fields[19]:-}" == "$2" ]]
}

signal() {
  while read -r pid started name; do
    if ours "$pid" "$started"; then
      kill "-$1" "$pid" 2> /dev/null && echo "$1 $name ($pid)"
    fi
  done < "$RUN_DIR/pids"
}

# Prints the recorded processes that are still running
running() {
  while read -r pid started name; do
    if ours "$pid" "$started"; then echo "$name ($pid)"; fi
  done < "$RUN_DIR/pids"
}

# wait_exit <tenths of a second>: whether every recorded process exited within that time
wait_exit() {
  for _ in $(seq 1 "$1"); do
    [[ -z "$(running)" ]] && return 0
    sleep 0.1
  done
  [[ -z "$(running)" ]]
}

signal TERM
wait_exit 50 || {
  signal KILL
  wait_exit 20
}

confirmed=true
left="$(running)"
if [[ -n "$left" ]]; then
  echo "still running: ${left//$'\n'/, }" >&2
  confirmed=false
fi
for port in "${ports[@]}"; do
  if (exec 3<> "/dev/tcp/127.0.0.1/$port") 2> /dev/null; then
    echo "port $port still has a listener" >&2
    confirmed=false
  fi
done

if [[ "$confirmed" != true ]]; then
  echo "teardown not confirmed; kept $RUN_DIR/pids" >&2
  exit 1
fi
rm -f "$RUN_DIR/pids"

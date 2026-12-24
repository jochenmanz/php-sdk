#!/usr/bin/env bash
# Check 1: experiment/fuzz.sh [seeds] [folder of an unchanged main with vendor/]. Compares the hashes of all styles.
set -euo pipefail
cd "$(dirname "$0")/.."
seeds=${1:-55000}; main=${2:-$PWD}; out=$(mktemp -d)
half=$((seeds / 2))
run() { php experiment/workflow-fuzz.php "$1" "$3" "$4" "$2" > "$out/$5.$3" 2> "$out/$5.$3.stats"; }
for job in "$main yield main" "$PWD yield yield" "$PWD fiber fiber" "$PWD mixed mixed"; do
    read -r root style name <<< "$job"
    run "$root" "$style" 0 "$half" "$name" & a=$!
    run "$root" "$style" "$half" "$seeds" "$name" & b=$!
    wait "$a"; wait "$b"
done
for name in main yield fiber mixed; do
    cat "$out/$name.0" "$out/$name.$half" > "$out/$name"
    echo "$name: $(wc -l < "$out/$name") workflows, $(sha256sum < "$out/$name" | cut -c1-16), differing from main: $(diff "$out/main" "$out/$name" | grep -c '^>' || true)"
done
cat "$out"/fiber.*.stats

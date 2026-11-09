#!/bin/bash
# Generate PHP protobuf and gRPC stubs from orchestrator_service.proto
#
# Prerequisites:
#   - protoc (Protocol Buffers compiler)
#   - grpc_php_plugin (gRPC PHP plugin for protoc)
#
# Install on macOS:
#   brew install protobuf grpc
#
# Install on Linux:
#   # protoc
#   curl -LO https://github.com/protocolbuffers/protobuf/releases/download/v28.3/protoc-28.3-linux-x86_64.zip
#   unzip protoc-28.3-linux-x86_64.zip -d /usr/local
#
#   # grpc_php_plugin (build from source or use pre-built binary)
#   # https://github.com/grpc/grpc/blob/master/src/php/README.md

set -euo pipefail

# Protos are vendored from https://github.com/dapr/durabletask-protobuf (the
# protocol daprd speaks), pinned to the commit below. To update, re-download
# proto/dapr/*.proto at the new commit and re-run this script.
DAPR_PROTO_COMMIT="09606654b1f06009d12cfad1515ed874bd4a27af"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROTO_SRC="${SCRIPT_DIR}/proto/dapr"
TARGET="${SCRIPT_DIR}/src/Workflow/Proto"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "${WORK_DIR}"' EXIT

for cmd in protoc grpc_php_plugin; do
    if ! command -v "$cmd" &>/dev/null; then
        echo "Error: $cmd is not installed (macOS: brew install protobuf grpc)." >&2
        exit 1
    fi
done

echo "Generating from dapr/durabletask-protobuf@${DAPR_PROTO_COMMIT:0:10}..."

# Upstream protos carry no PHP options; inject them so output lands in Dapr\Workflow\Proto.
mkdir -p "${WORK_DIR}/protos" "${WORK_DIR}/out"
for proto in "${PROTO_SRC}"/*.proto; do
    sed -e '/^syntax = /a\
option php_namespace = "Dapr\\\\Workflow\\\\Proto";\
option php_metadata_namespace = "Dapr\\\\Workflow\\\\Proto\\\\GPBMetadata";' \
        "${proto}" > "${WORK_DIR}/protos/$(basename "${proto}")"
done

protoc \
    --proto_path="${WORK_DIR}/protos" \
    --php_out="${WORK_DIR}/out" \
    --grpc_out="${WORK_DIR}/out" \
    --plugin=protoc-gen-grpc="$(command -v grpc_php_plugin)" \
    "${WORK_DIR}"/protos/*.proto

rm -rf "${TARGET}"
mv "${WORK_DIR}/out/Dapr/Workflow/Proto" "${TARGET}"

echo "Generated $(find "${TARGET}" -name '*.php' | wc -l | tr -d ' ') files in ${TARGET}"

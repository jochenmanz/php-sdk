#!/bin/bash
# Generate PHP protobuf and gRPC stubs from orchestrator_service.proto
#
# Prerequisites, at the versions that produced the committed src/Workflow/Proto:
#   - protoc 36.2 (Protocol Buffers compiler)
#   - grpc_php_plugin from gRPC 1.82 (matches grpc/grpc in composer.lock)
# Other versions work but change the generated code: older grpc_php_plugin releases drop the
# generic @return types on the client stub, and older protoc releases leave the metadata classes untyped.
#
# protoc: download the release for your platform and put bin/protoc on PATH, e.g.
#   https://github.com/protocolbuffers/protobuf/releases/download/v36.2/protoc-36.2-linux-x86_64.zip
#
# grpc_php_plugin has no release binary. Build it from the gRPC sources (see
# https://github.com/grpc/grpc/blob/v1.82.0/src/php/README.md), which produces grpc_php_plugin_binary;
# put it on PATH as grpc_php_plugin, e.g. ln -s "$PWD/cmake/build/grpc_php_plugin_binary" ~/bin/grpc_php_plugin.
# On macOS, brew install grpc provides grpc_php_plugin directly.

set -euo pipefail

# Protos are vendored from https://github.com/dapr/durabletask-protobuf (the
# protocol daprd speaks), pinned to the commit below. To update, re-download
# proto/dapr/*.proto at the new commit and re-run this script.
DAPR_PROTO_COMMIT="09606654b1f06009d12cfad1515ed874bd4a27af"

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PROTO_SRC="${ROOT_DIR}/proto/dapr"
TARGET="${ROOT_DIR}/src/Workflow/Proto"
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

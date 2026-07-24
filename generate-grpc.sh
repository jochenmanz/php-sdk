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

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROTO_DIR="${SCRIPT_DIR}/proto"
# PSR-4: Dapr\ -> src/lib/
# protoc creates Dapr/Workflow/Runtime/ under output dir
# So output to src/lib/ and files land at src/lib/Dapr/Workflow/Runtime/
# Then we move them to src/lib/Workflow/Runtime/ to match PSR-4 resolution
OUTPUT_DIR="${SCRIPT_DIR}/src/lib"
PSR4_TARGET="${SCRIPT_DIR}/src/lib/Workflow/Runtime"

# Check dependencies
for cmd in protoc grpc_php_plugin; do
    if ! command -v "$cmd" &>/dev/null; then
        echo "Error: $cmd is not installed." >&2
        echo "Install protoc: brew install protobuf (macOS) or see https://grpc.io/docs/protoc-installation/" >&2
        echo "Install grpc_php_plugin: see https://github.com/grpc/grpc/blob/master/src/php/README.md" >&2
        exit 1
    fi
done

echo "Generating PHP protobuf stubs..."
mkdir -p "${OUTPUT_DIR}"

# Remove previously generated files from both locations
rm -rf "${OUTPUT_DIR}/Dapr/Workflow/Runtime" "${OUTPUT_DIR}/GPBMetadata"
rm -rf "${PSR4_TARGET}" "${OUTPUT_DIR}/GPBMetadata"

# Generate PHP protobuf message classes
protoc \
    --proto_path="${PROTO_DIR}" \
    --php_out="${OUTPUT_DIR}" \
    "${PROTO_DIR}/orchestrator_service.proto"

echo "Generating PHP gRPC service stubs..."
protoc \
    --proto_path="${PROTO_DIR}" \
    --grpc_out="${OUTPUT_DIR}" \
    --plugin=protoc-gen-grpc="$(which grpc_php_plugin)" \
    "${PROTO_DIR}/orchestrator_service.proto"

echo "Post-processing generated files..."

# Fix PHPDoc syntax that mago cannot parse
if [ -f "${SCRIPT_DIR}/fix-generated-docblocks.php" ]; then
    php "${SCRIPT_DIR}/fix-generated-docblocks.php"
fi

# Format generated files to match project coding style
if command -v mago &>/dev/null; then
    mago fmt --quiet "${OUTPUT_DIR}/Dapr/Workflow/Runtime/" "${OUTPUT_DIR}/GPBMetadata/" 2>/dev/null || true
elif [ -f "${SCRIPT_DIR}/vendor/bin/mago" ]; then
    php "${SCRIPT_DIR}/vendor/bin/mago" fmt --quiet "${OUTPUT_DIR}/Dapr/Workflow/Runtime/" "${OUTPUT_DIR}/GPBMetadata/" 2>/dev/null || true
fi

# Move generated files to correct PSR-4 location
# protoc puts them at src/lib/Dapr/Workflow/Runtime/ but PSR-4 expects src/lib/Workflow/Runtime/
if [ -d "${OUTPUT_DIR}/Dapr/Workflow/Runtime" ]; then
    echo "Moving generated files to PSR-4 target..."
    rm -rf "${PSR4_TARGET}"
    mv "${OUTPUT_DIR}/Dapr/Workflow/Runtime" "${PSR4_TARGET}"
    rm -rf "${OUTPUT_DIR}/Dapr"
fi

echo "Done! Generated files:"
find "${PSR4_TARGET}" -name "*.php" -type f | sort

# Vendored protos

The SDK uses gRPC only where Dapr has no HTTP API. These files describe the calls it makes.

| Files | Upstream | Revision |
| --- | --- | --- |
| `orchestrator_service.proto` and the files it imports | [dapr/durabletask-protobuf](https://github.com/dapr/durabletask-protobuf) | `09606654b1f06009d12cfad1515ed874bd4a27af` |
| `dapr/proto/**` | [dapr/dapr](https://github.com/dapr/dapr) | `v1.19.0` |
| `google/rpc/status.proto` | [googleapis/googleapis](https://github.com/googleapis/googleapis) | `ebd1d23ac613b177828dad42ad8dfb13ba498279` |

`descriptors.binpb` is the compiled descriptor set produced by `protoc`. `scripts/generate-grpc-schema.php` generates
`src/Grpc/Internal/Schema.php` from it; see the script's header comment for the commands. `GrpcCodecTest` fails when
the generated schema is out of sync.

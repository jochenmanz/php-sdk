# Vendored protos

The SDK uses gRPC only where Dapr has no HTTP API. These files describe the calls it makes.

| Files | Upstream | Revision |
| --- | --- | --- |
| `orchestrator_service.proto` and the files it imports | [dapr/durabletask-protobuf](https://github.com/dapr/durabletask-protobuf) | `09606654b1f06009d12cfad1515ed874bd4a27af` |

`descriptors.binpb` is protoc's description of them. `scripts/generate-grpc-schema.php` turns it into
`src/Grpc/Internal/Schema.php`; its header has the commands. `GrpcSchemaTest` fails when the two do not match.

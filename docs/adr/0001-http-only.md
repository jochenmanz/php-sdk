# The SDK talks to the sidecar over HTTP only

Superseded by [0002](0002-grpc-where-http-has-no-api.md).

Dapr exposes its APIs over both HTTP and gRPC, and earlier 2.0 development builds used both. The gRPC stack was a poor fit
for this SDK: it required the `grpc` and `protobuf` extensions, generated message classes, and a separate workflow
runtime. 2.0 therefore uses HTTP only, depending solely on Guzzle and PSR interfaces. This reflects the current design,
not a permanent ban on gRPC.

## Consequences

- Features Dapr offers only over gRPC are unavailable. The SDK can manage workflow instances but cannot run workflow
  workers, and it receives pub/sub events and configuration updates as callbacks rather than streams.
- CI loads the SDK without the `grpc` or `protobuf` extensions so that a dependency on either cannot be reintroduced unnoticed.

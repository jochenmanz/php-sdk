# The SDK talks to the sidecar over HTTP only

Superseded by [0002](0002-grpc-where-http-has-no-api.md).

Dapr offers its APIs over HTTP and gRPC, and earlier development versions of 2.0 used both. The gRPC side was a bad fit
for us: it needed the `grpc` and `protobuf` extensions, generated classes and a workflow runtime of its own. 2.0
therefore uses HTTP alone, and its only requirements are Guzzle and PSR interfaces. This is where the SDK stands so far,
not a promise that gRPC never returns.

## Consequences

- Features that Dapr offers over gRPC alone are out of reach. The SDK manages workflow instances but cannot run workflow
  workers, and it receives pub/sub events and configuration changes as callbacks, not as streams.
- CI loads the SDK without the gRPC and protobuf extensions, so a dependency on either cannot slip back in.

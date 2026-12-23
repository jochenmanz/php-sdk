# gRPC only where Dapr has no HTTP API, on a client of our own

Supersedes [0001](0001-http-only.md).

Dapr hands workflow work to workers over gRPC alone. Without it the SDK could manage workflows but not run them, which
rules it out for many Dapr users. An earlier version had the opposite problem: a second client for every building block,
about 52,000 lines of generated message classes, and the `grpc` extension or a transport on libcurl.

We use gRPC for what HTTP cannot do and for nothing else. `DaprClient` and its handlers stay HTTP-only, so no feature
exists twice.

- **Messages are arrays.** `Codec` reads and writes them by one schema file, which a script generates from the protos and
  which holds only the messages of the calls we make. It produces the same bytes as Google's library.
- **The connection is our own**, a small HTTP/2 client on a PHP stream socket. libcurl does not report that a server
  ended a two-way call while our side is still open, unless the server resets the stream too. Dapr does that today, a
  proxy in between need not, and no code on top of libcurl can work around it.

## Considered

- **`ext-grpc`** blocks the whole process while it waits, and many hosts do not offer it.
- **libcurl** has the limit above. The earlier version also had to work around calls that wait for each other on a new
  connection.
- **A helper process in Go** would need a binary for every platform.

## Consequences

- No new Composer packages or PHP extensions. CI still loads the SDK without the gRPC and protobuf extensions.
- We maintain a protocol implementation of about 1,400 lines, header tables included. `GrpcConnectionTest` and
  `GrpcCodecTest` cover it frame by frame.
- What a worker does can also run in the app's web server, because work items are self-contained.

# gRPC only where Dapr has no HTTP API, using a custom client

Supersedes [0001](0001-http-only.md).

Dapr dispatches workflow work items to workers exclusively over gRPC. Without it, the SDK could manage workflow
instances but not execute them, which rules it out for many Dapr users. An earlier version had the opposite problem: a
duplicate client covering every building block, roughly 52,000 lines of generated message classes, and a dependency on
either `ext-grpc` or a libcurl transport.

We use gRPC only where no HTTP API exists, and nowhere else. A handler of `DaprClient` calls HTTP for everything Dapr
offers there and gRPC only for the operations it does not, such as workflow history, so nothing is implemented twice.

- **Messages are arrays.** `Codec` encodes and decodes them using a single schema file generated from the protos,
  containing only the messages required for the calls we make. It produces the exact wire bytes of Google's library.
- **Custom HTTP/2 client.** We use a minimal HTTP/2 client over a PHP stream socket. libcurl does not report when a
  server closes its side of a bidirectional stream while the client side remains open unless the server also resets the
  stream. Dapr sends a reset today, but an intermediary proxy need not, and no wrapper around libcurl can work around
  that limitation.

A field that the HTTP API lacks or ignores counts as missing: the start time of a workflow and the failure policy of a reminder
go over gRPC, and the same operations without them stay on HTTP.

Receiving events or actor calls over a stream looks like a twin of the HTTP callbacks, but HTTP cannot deliver to a process
without a web server. The topic and actor workers therefore only carry messages: they hand each one to the app handler as
the same request the sidecar would send.

## Considered

- **`ext-grpc`** blocks the entire process while waiting, and many hosting environments do not provide it.
- **libcurl** has the limitation described above. The earlier version also had to work around concurrent calls blocking
  each other on newly established connections.
- **A Go helper process** would require distributing platform-specific binaries.

## Consequences

- PHP runs one thing at a time, so it cannot answer the pings of the sidecar while an activity blocks, and Dapr closes such a
  connection after about 15 seconds. In-process workers therefore keep the connection in a second PHP process, which answers them.
- No new Composer packages or PHP extensions. CI still loads the SDK without the `grpc` or `protobuf` extensions.
- We maintain roughly 1,400 lines of protocol code, header tables included. `ConnectionTest` and `CodecTest`
  verify it frame by frame.
- Work items are self-contained, so a worker can also dispatch execution to the app's web server.

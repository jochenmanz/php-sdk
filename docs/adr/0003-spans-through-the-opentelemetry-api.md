# Spans through the OpenTelemetry API, and a profiler for the rest

"Where does the time go?" is two questions. *Which call took long, in which service?* needs spans. *Which PHP function used the
CPU?* needs a sampling profiler. No tool answers both, so we offer one for each.

**Spans.** The SDK records callbacks, activities and calls to the sidecar through `open-telemetry/api`, which stays optional.

- **No setting of our own.** An app that sets up OpenTelemetry wants its spans, and OpenTelemetry has settings to switch single
  sources off. A Dapr setting would only be a second switch for the same thing.
- **Only when somebody has set it up.** `RecordedSpan` looks whether a class that every setup needs is loaded, without loading it.
  `Globals::tracerProvider()` alone would load about 30 classes into every PHP-FPM request that records nothing.
- **What Dapr records already, we do not repeat.** The sidecar has spans for workflows. A turn is a replay, whose span would
  mislead.

Before this, an app got correct `traceparent` headers, but OpenTelemetry did not know the trace that arrived: a span that the app
created in a handler started a trace of its own.

**Profiles.** `scripts/benchmark/flamegraph.php` is a tool for contributors and does not ship. Applications profile themselves with
Excimer or their hosting's profiler, which need nothing from us.

## Considered

- **Propagation only**, as in the Go, Java and JavaScript SDKs. It leaves the gap described above. The .NET and Python SDKs record
  spans in their workers.
- **`open-telemetry/opentelemetry-auto-curl`** and its siblings need a PHP extension, see one cURL call instead of an operation, and
  know nothing of activities or gRPC.
- **Xdebug for flamegraphs** slows small functions down more than large ones, so it shows the wrong ones.
- **`perf` or phpspy** need rights that shared machines and containers usually do not give.

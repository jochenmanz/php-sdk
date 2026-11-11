# 03 Input binding and job callbacks

Spec: the binding and job rows of [B3](../spec.md#b3-dapr-app-callback-contract-dapr-119) and
[B4](../spec.md#b4-what-the-handler-does-for-each-callback), the binding and job parts of
[B5](../spec.md#b5-framework-neutral-registration), and [B12](../spec.md#b12-error-mapping-all-callbacks).

Depends on: 01. It touches the same registry and builder as 02, so run it after 02.

## Outcome

An app registers input-binding handlers and job handlers, named or catch-all. The handler answers the sidecar's binding
probe, binding events and job triggers as B3 requires.

## Contracts

- `AppCallbacks::binding(string $name, InputBindingHandler|Closure|string $handler, ?string $route = null)`, with the
  route defaulting to `'/' . $name`.
- `AppCallbacks::job(string $name, JobHandler|Closure|string $handler)` and
  `AppCallbacks::anyJob(JobHandler|Closure|string $handler)`.
- The builder exposes the same registrations.
- `Dapr\AppCallback\InputBindingHandler`, `BindingEvent`, `JobHandler` and `JobEvent`, as named in B5. Do not reuse
  the name `BindingHandler`; `Dapr\Client\Handlers\BindingHandler` already exists.

## Acceptance

- Bindings:
  - `OPTIONS` on a registered binding route → `200`. An unregistered path falls through to the fallback, or `404`.
  - `POST` → handler called with `BindingEvent` (JSON-decoded data, or the raw string when the body is not JSON,
    plus the raw body, content type and header metadata) → `200`.
  - A non-null return value is the JSON body. A throwing handler → `500` B12 body.
  - A custom `route` such as `/bindings/cron` is honoured for both `OPTIONS` and `POST`.
- Jobs:
  - `POST /job/{name}` → the named handler; otherwise the catch-all; otherwise `404 ERR_JOB_HANDLER_NOT_FOUND`.
  - The data is JSON-decoded when the body is JSON. An empty body gives `null`. Otherwise the data is the raw string.
  - A throwing handler → `500`.
  - A job name with percent-encoded characters reaches its handler decoded.
- String handler IDs resolve lazily through `HandlerResolver`, exactly once per handler.

## Verification

- Unit tests send B3-shaped requests: `OPTIONS /cron`, `POST /cron` with headers, `POST /job/nightly` with a JSON
  body, an empty body and a non-JSON body, an unregistered job with and without a catch-all, and a throwing handler.
- The unit suite, `composer lint` and `composer analyze` are clean.
- CI-only: the sidecar's probe subscribing the binding and the scheduler calling `/job/{name}` are proven in ticket 04.

## Done when

Binding and job callbacks are tested and green.

---
status: todo
depends_on: []
---

# 022/01 — Dissolve callback `*Registration` classes into `LazyHandler` and `*Callbacks`

Spec: [022 AppCallback & Bridge Route Translation](../spec.md) (Criterion **C1**).

## Outcome

Give `LazyHandler` single ownership of once-only handler resolution, interface/closure type-checking, and `CallbackFailed` wrapping; delete the four duplicate `@internal` `*Registration` classes and the 5 `@mago-expect` suppressions in `AppCallbacks.php`.

## Completion Boundary

- Consolidate once-only resolution, expected-interface/closure invocation, and `CallbackFailed` wrapping in `src/AppCallback/LazyHandler.php`.
- Update `AppCallbacks`, `TopicCallbacks`, `BindingCallbacks`, `JobCallbacks`, and `InvocationCallbacks` to use `LazyHandler` directly (unifying path normalization in `AppCallbacks`), removing the 5 `@mago-expect` pragmas in `AppCallbacks.php`.
- Delete `src/AppCallback/TopicRegistration.php`, `src/AppCallback/BindingRegistration.php`, `src/AppCallback/JobRegistration.php`, and `src/AppCallback/InvocationRegistration.php`.
- Update internal-coupled assertions in `tests/HandlerResolverTest.php` and `tests/LaravelProviderTest.php` (lines 288–290) to assert at the callback seam instead of internal registration shapes.

## Contracts to Preserve

- Public `DaprAppBuilder`, `DaprAppHandler`, `HandlerResolver`, and all callback handler interfaces (`TopicHandler`, `InputBindingHandler`, `JobHandler`, `InvocationHandler`).
- Lazy once-only resolution on first delivery, `500 ERR_CALLBACK_FAILED` on unresolved/wrong-type/throwing handlers, and `DeliveryStatus` validation on topic handlers.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/PubSubCallbackTest.php tests/BindingJobCallbackTest.php tests/InvocationCallbackTest.php tests/DaprAppHandlerTest.php tests/HandlerResolverTest.php tests/LaravelProviderTest.php && composer analyze && composer lint
```

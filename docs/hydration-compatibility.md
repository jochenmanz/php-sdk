# Response hydration compatibility

Explicit hydration targets must name an existing class/interface or a supported raw selector:
`array`, `mixed`, `string`, `int`, `integer`, `float`, `double`, `bool`, `boolean`, `object`, or `null`.
Raw selectors pass decoded data through without coercion. Unknown targets now throw
`InvalidArgumentException` rather than silently returning raw data. Reflection-derived
property and parameter hydration continues to rely on PHP assignment type checks.

`StateManager::getState()` returns a `StateItem` containing `value`, `etag`, and metadata.
Its native return type now states this contract. `IManageState` retains native `mixed`
for compatibility with external implementations; its documented return is `StateItem`.

CloudEvent parsing rejects empty required `id`, `source`, and `type` attributes.
Invalid callback events are dropped through the existing parsing failure path.

---
status: todo
depends_on: []
---

# 021/07 — Remove redundant JSON passes in `Transaction`

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C4**).

## Outcome

Eliminate 2–4 redundant JSON encode/decode passes per state or actor transaction commit by keeping values unencoded inside `Dapr\State\Transaction` until the single serialization at the HTTP handler boundary, fixing empty-object (`{}` → `[]`) JSON corruption in the process.

## Completion Boundary

- Update `Transaction::merge()` in `src/State/Transaction.php` to combine internal entries directly without calling `getTransaction()`.
- Remove the `JsonHelper::decode(JsonHelper::encode(...))` round-trip in `Transaction::getTransaction()` and remove the unused `JsonHelper` import from `src/State/Transaction.php`.
- Add wire-body regression tests in `tests/TransactionalStateTest.php` and `tests/ActorStateTest.php` proving that an empty object (`new \stdClass()`) commits as JSON `{}` rather than `[]`.

## Contracts to Preserve

- Operation insertion ordering (`$counter`), last-write-wins per key, duplicate-key `InvalidArgumentException` in `Transaction::merge()`, `isEmpty()`, and `hasPendingDelete()`.
- Identical wire JSON for all existing scalar, array, object, `JsonSerializable`, enum, and date values (with empty objects now preserved as `{}`).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/TransactionalStateTest.php tests/ActorStateTest.php tests/ActorPendingDeleteTest.php tests/StateTransactionBodyTest.php && composer analyze && composer lint
```

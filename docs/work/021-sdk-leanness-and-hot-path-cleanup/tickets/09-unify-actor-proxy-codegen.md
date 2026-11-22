---
status: todo
depends_on: [021/08]
---

# 021/09 — Unify actor proxy dispatch at codegen and remove runtime reflection

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C5**).

## Outcome

Move all static interface-method dispatch decisions (HTTP verb, `> 1`-parameter rejection, and DTO hydration target class) into `ProxyClass` code generation, dissolve the single-caller `ProxyMethod` and `TypeDeclaration` files into `ProxyClass`, and remove all runtime `ReflectionClass` allocation from `InternalProxy`.

Depends on `021/08` so `ProxyClass`, `InternalProxy`, and `ActorTest` changes apply cleanly without merge conflict.

## Completion Boundary

- Inline `src/Actors/Internal/TypeDeclaration.php` and `src/Actors/Internal/ProxyMethod.php` into `src/Actors/Internal/ProxyClass.php`, then delete both files.
- Resolve all static method rules once at codegen time in `ProxyClass`:
  - `static`, `RUNTIME_ONLY` (`remind`, `onActivation`, `onDeactivation`), and `> 1`-parameter methods emit `throw new \BadMethodCallException(...)` directly.
  - `getId()` / `getType()` emit local `ActorReference` getters.
  - Remote methods emit the resolved HTTP verb (`GET`/`POST`/`PUT`/`DELETE`) and optional hydration target class (`?class-string`, skipping `self`/`static`) directly into `InternalProxy::invokeRemote(...)`.
- Remove all reflection from `src/Actors/Internal/InternalProxy.php` and have `__call()` throw `\BadMethodCallException` directly.
- Bump `ProxyClass::GENERATOR_VERSION` from `'2'` to `'3'` so cached v2 proxy files on disk are never loaded against the new `InternalProxy::invokeRemote()` signature.

## Contracts to Preserve

- Public `ActorProxy` constructor and `get(string $interface, string $id, ?string $actorType = null)`.
- `ProxyClass::for()` and `ProxyClass::warm()` signatures used by `ActorProxy`, `ActorProxyCacheWarmer`, and `GenerateActorProxies`.
- File-backed opcache-friendly generation (no `eval()`), content-hashed filenames, and exact exception types/messages (`InvalidArgumentException`, `BadMethodCallException`, `RuntimeException`).
- `self`/`static` return types do not attempt class hydration (preserving existing behavior).

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/ActorTest.php tests/SymfonyBundleTest.php tests/LaravelProviderTest.php && composer analyze && composer lint
```

# Architecture Audit and Review Findings

**Date:** 2026-11-20  
**Pinned revision:** `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6` (`HEAD` on `main`, fast-forwarded to `origin/main` after PR #14 / `04efc7c` and PR #12 / `26e500f`).

---

## 1. Scope and Baseline

This audit surveys the SDK after:
- **PR #13 (`fb747b4`)**: [010-actor-pending-state](010-actor-pending-state/spec.md) and [011-hosted-actor-identity](011-hosted-actor-identity/spec.md)
- **PR #14 (`04efc7c`)**: [020-actor-key-ownership](020-actor-key-ownership/spec.md) and [brainstorm](020-actor-key-ownership/brainstorm.md)
- **PR #12 (`26e500f`)**: workflow worker authentication (`0253c09`) and HTTP configuration subscriptions (`4bc9e15`, fixture under [009-http-configuration-contract](009-http-configuration-contract/))

Representative paths audited:
1. **Hosted actor turn, activation, and deactivation lifecycle:** [ActorCallbacks.php](../../src/AppCallback/ActorCallbacks.php) → [ActorRuntime.php](../../src/Actors/ActorRuntime.php) → `src/Actors/Internal/*` → [ActorStateManager.php](../../src/Actors/ActorStateManager.php) / [ActorState.php](../../src/Actors/ActorState.php) / [CacheInterface.php](../../src/Actors/Cache/CacheInterface.php)
2. **Outbound HTTP configuration, framework endpoint resolution, retry body replay, and polling budgets:** [SidecarConfig.php](../../src/Client/SidecarConfig.php), [DaprHttpClient.php](../../src/Client/DaprHttpClient.php), [IdempotentRetry.php](../../src/Client/Internal/IdempotentRetry.php), [BinaryStoreHandler.php](../../src/Client/Handlers/BinaryStoreHandler.php), [CryptoHandler.php](../../src/Client/Handlers/CryptoHandler.php), [WorkflowHandler.php](../../src/Client/Handlers/WorkflowHandler.php), [DaprExtension.php](../../src/Bridge/Symfony/DependencyInjection/DaprExtension.php), [DaprServiceProvider.php](../../src/Bridge/Laravel/DaprServiceProvider.php)
3. **Workflow gRPC worker execution, completion serialization, and connection lifecycle:** [WorkflowRuntime.php](../../src/Workflow/Runtime/WorkflowRuntime.php), [TaskHubGrpcWorker.php](../../src/Workflow/Runtime/TaskHubGrpcWorker.php), [JsonPayload.php](../../src/Workflow/Runtime/JsonPayload.php), [WorkflowActionMapper.php](../../src/Workflow/Runtime/WorkflowActionMapper.php), [GrpcConnection.php](../../src/Client/Grpc/GrpcConnection.php)
4. **State object hydration and streaming pub/sub cancellation:** [StateManager.php](../../src/State/StateManager.php), [TransactionalState.php](../../src/State/TransactionalState.php), [StreamingSubscription.php](../../src/PubSub/StreamingSubscription.php)
5. **Framework bridge parity:** [DaprRouteRegistrar.php](../../src/Bridge/Laravel/Routing/DaprRouteRegistrar.php), [DaprRouteLoader.php](../../src/Bridge/Symfony/Routing/DaprRouteLoader.php), [DaprLockStore.php](../../src/Bridge/Symfony/Lock/DaprLockStore.php)

### Measurements vs. Estimates

| Metric | Kind | Value |
|---|---|---|
| [ActorRuntime.php](../../src/Actors/ActorRuntime.php) size and complexity suppressions | Measurement | 786 lines; 3 `@mago-expect` suppressions (`cyclomatic-complexity`, `kan-defect`, `too-many-methods` at [lines 28–30](../../src/Actors/ActorRuntime.php#L28-L30)) |
| Actor key-lifecycle & scope classes in `src/Actors/Internal/` (`ActorActivation`, `ActivationPhase`, `ActivationReservation`, `ReservedCache`, `ReservedInstance`, `PendingDeactivation`, `PendingClearing`, `ReferenceScope`, `HelperReferences`) | Measurement | 9 files, 456 lines total |
| [HostedActorIdentityTest.php](../../tests/HostedActorIdentityTest.php) regression suite | Measurement | 2,883 lines (77 schedule-specific tests; 28 review findings across ~10 review rounds in [011-hosted-actor-identity/spec.md](011-hosted-actor-identity/spec.md#L14-L32)) |
| [TaskHubGrpcWorker.php](../../src/Workflow/Runtime/TaskHubGrpcWorker.php) size at `26e500f` | Measurement | 607 lines; 3 `@mago-expect` suppressions ([lines 28–30](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L28-L30)) |
| [IdempotentRetry.php](../../src/Client/Internal/IdempotentRetry.php) size at `26e500f` | Measurement | 56 lines |
| Projected `KeyLedger` + variants vs. `ActorRuntime` shell after Spec 020 | Estimate | ~250 lines (`KeyLedger` + slot variants/tickets) + ~350 lines (`ActorRuntime` shell), replacing ~1,242 combined lines |

---

## 2. Ranked Refactoring Candidates

| Rank | Candidate | Friction | Benefit | Risk | Effort (Est.) |
|---|---|---|---|---|---|
| **1** | **Centralize hosted actor key ownership in a pure `KeyLedger` ([Spec 020](020-actor-key-ownership/spec.md))** | Critical | High | Medium–High | Medium (4–6 slices) |
| **2** | **Decouple HTTP environment resolution from gRPC validation and unify framework HTTP endpoint defaults (Specs 007 / 019)** | High | High | Low–Medium | Small (2 slices) |
| **3** | **Enforce replayable request bodies in `IdempotentRetry` for streaming `PUT` calls (Spec 004)** | Medium–High | High | Low | Small (1 slice) |
| **4** | **Stage `StateManager::loadObject()` hydration before mutating target properties (Spec 016)** | Medium | Medium–High | Low | Small (1 slice) |
| **5** | **Keep `SubscriptionPhase::Closed` terminal in `StreamingSubscription` when a cancelling handler throws (Spec 017)** | Medium | Medium | Low | Trivial (1 slice) |
| **6** | **Enforce end-to-end deadline budgets across `WorkflowHandler` polling and per-poll HTTP requests (Spec 014)** | Medium | Medium | Low | Small (2 slices) |
| **7** | **Bound `TaskHubGrpcWorker` unary RPCs, align TLS/IPv6 target formatting, and make final result serialization failures explicit (Specs 005, 006, 008, 013)** | Medium | Medium–High | Medium | Medium (3–4 slices) |
| **8** | **Align Laravel route literal escaping and Symfony Lock fixed-lease contract with core/sidecar semantics (Specs 012, 015)** | Low–Medium | Medium | Low–Medium | Small (2 slices) |

---

## 3. Detailed Candidate Findings

### Candidate 1 (Top): Centralize Hosted Actor Key Ownership in a Pure `KeyLedger` ([Spec 020](020-actor-key-ownership/spec.md))

#### Caller Trace & Evidence
1. **Inbound admission:** `ActorCallbacks::turn()` ([ActorCallbacks.php:152–186](../../src/AppCallback/ActorCallbacks.php#L152-L186)) wraps the turn callback in a `CallbackLoan` ([CallbackLoan.php:20–55](../../src/Actors/Internal/CallbackLoan.php#L20-L55)) and calls `ActorRuntime::resolveActor()` ([ActorRuntime.php:109–129](../../src/Actors/ActorRuntime.php#L109-L129)).
2. **Distributed key state:** `resolveActivation()` ([ActorRuntime.php:190–220](../../src/Actors/ActorRuntime.php#L190-L220)) checks availability via `assertAvailable()` ([lines 140–157](../../src/Actors/ActorRuntime.php#L140-L157)) by consulting three separate maps (`$this->activeActors`, `$this->activating`, `$this->evicting`), and on a miss inserts an `ActivationReservation` into `$this->activating[$activationKey]` before calling `activate()` ([lines 227–246](../../src/Actors/ActorRuntime.php#L227-L246)).
3. **Suspension points between check and state change:** Every collaboration seam (`ObjectFactory::make()`, `CacheInterface::reset()`, `CacheInterface::clearActor()`, `onActivation()`, `onDeactivation()`, `getId()`/`getType()`, `ActorStateManager::commit()`, and `LoggerInterface::log()`) can suspend the current Fiber. Because a key's lifecycle is spread across four per-key maps (`$activeActors`, `$activating`, `$evicting`, `$pendingDeactivations` at [ActorRuntime.php:38–56](../../src/Actors/ActorRuntime.php#L38-L56)) plus two per-instance, per-Fiber `WeakMap` scope registries (`$helperScopes` and `$turns` at [ActorRuntime.php:65–77](../../src/Actors/ActorRuntime.php#L65-L77)), cleanup requires multi-map handoffs:
   - `clearCacheOf()` ([ActorRuntime.php:434–440](../../src/Actors/ActorRuntime.php#L434-L440)) claims every `PendingDeactivation` in `$this->pendingDeactivations[$activationKey]`.
   - `forgetUnlessAnotherIsActive()` ([ActorRuntime.php:720–757](../../src/Actors/ActorRuntime.php#L720-L757)) inspects `$pending->clearing`, `$this->activeActors[$activationKey]`, and `$this->activating[$activationKey]` (calling `$reservation->deferEviction()`), then branches on `$live->phase`.
4. **Open runtime defects at `26e500f`:**
   - **Destroyed/unwound Fiber leaks the active turn:** `resolveActor()` ([ActorRuntime.php:114–126](../../src/Actors/ActorRuntime.php#L114-L126)) calls `$activation->enterTurn()`, runs the turn inside `try { ... } catch (\Throwable) { $this->failTurn(...); }`, and calls `$this->succeedTurn(...)` after the `try`. When a suspended Fiber is force-closed/destroyed, PHP runs `finally` blocks but skips `catch (\Throwable)` blocks, and any `Fiber::suspend()` during unwind throws `FiberError`. Because `leaveTurn()` is not in a `finally` block with a non-suspending unwind path, `$this->turns` on `ActorActivation` never decrements and the key remains permanently stuck in `InTurn`.
   - **Non-exclusive rollback on nested turn failure:** `failTurn()` ([ActorRuntime.php:359–370](../../src/Actors/ActorRuntime.php#L359-L370)) calls `$activation->rollBack()` while `$this->turns > 0`. In `ActivationPhase::Failed`, `admitsTurns()` ([ActorActivation.php:43–50](../../src/Actors/Internal/ActorActivation.php#L43-L50)) still returns `true`. If `CacheInterface::reset()` suspends during `rollBack()`, another Fiber can enter or finish a turn on the shared `ActorState` objects mid-reset.
   - **Nested `NotFound` misattribution:** `ActorCallbacks::turn()` ([ActorCallbacks.php:170–171](../../src/AppCallback/ActorCallbacks.php#L170-L171)) catches any `NotFound`—including one thrown by application code inside a turn or from a nested call—and returns `404 ERR_ACTOR_NOT_FOUND`, unlike `ActorBusy` which is attributed at admission via `CallbackLoan::wasRefusedWith()`.

#### Simpler Structure vs. Keeping Today's Boundary
- **Keeping today's boundary:** Retains 4 maps and 9 internal coordination records. Any change to turn admission, rollback, or deactivation requires coordinated edits across `resolveActivation()`, `failTurn()`, `succeedTurn()`, `deactivateUnder()`, and `forgetUnlessAnotherIsActive()`, plus hand-crafted Fiber resume schedules in [HostedActorIdentityTest.php](../../tests/HostedActorIdentityTest.php).
- **Simpler structure (`KeyLedger`):**
  - **Invariant owner & enforcement point:** A single internal `KeyLedger` (zero constructor arguments, no user callbacks, no I/O, no logging) owns one slot per non-vacant key (`Activating | Active | Settling | Clearing | Evicting`), a monotonic `generation` counter, a dirty-key set, and a `WeakMap<Actor, string>` instance-to-key index.
  - Every suspending effect in `ActorRuntime` runs outside the ledger between a transition that issues a generation-bound ticket (`ActivationTicket`, `TurnTicket`, `SettleTicket`, `ClearTicket`, `EvictTicket`) and a transition that consumes it.
  - Deactivation of a held instance becomes a turn that raises monotonic `Retention` (`Keep < Drop < Clear < Poison`), unifying in-turn, idle, and pending deactivation paths.

#### Before & After Trace on the Same Path

```
BEFORE (at 26e500f):
ActorCallbacks::turn()
  └─ new CallbackLoan($ref, $loan)
  └─ ActorRuntime::resolveActor($ref, $loan)
       ├─ resolveActivation($key, $ref, $loan)
       │    ├─ registeredClass($ref)
       │    ├─ assertAvailable()  ── reads $activeActors, $activating, $evicting
       │    └─ (on miss) $activating[$key] = new ActivationReservation($ref)
       │         └─ activate()    ── suspends in factory / cache / onActivation()
       │              └─ if failed & reservation->cache === ClearedIfActivationFails:
       │                   clearCacheOf() -> claims $pendingDeactivations[$key]
       ├─ $activation->enterTurn()
       ├─ try { $turns[$actor]->run($ref, fn => $helperScopes[$actor]->run($ref, $loan)) }
       │  catch (Throwable) { failTurn() -> leaveTurn() -> rollBack() [unexclusive if nested!] }
       │  [DEFECT: if Fiber is destroyed while suspended in $loan, catch is skipped; turn never leaves]
       └─ succeedTurn() -> leaveTurn() -> stateManager->commit() -> endOutermostTurn() -> retire()
            └─ clearCacheOf() -> claims $pendingDeactivations[$key] -> unset($activeActors[$key])

AFTER (with KeyLedger):
ActorCallbacks::turn()
  └─ new CallbackOutcome($ref, $loan)
  └─ ActorRuntime::resolveActor($ref, $loan)
       ├─ inboundKey($ref) & registeredClass($ref)  (records lookup failure on CallbackOutcome)
       ├─ $admission = $ledger->admitTurn($key, $ref)
       │    ├─ Busy             -> records refusal on CallbackOutcome, throws ActorBusy
       │    ├─ ActivationTicket -> activate($class, $ticket)
       │    │                        ├─ if $ticket->clearFirst: clearCache(), $ledger->cleared($ticket)
       │    │                        ├─ $ledger->hold($ticket, $actor) (enforces 1 live key/instance)
       │    │                        ├─ onActivation()
       │    │                        └─ $ledger->activated($ticket, $states) -> TurnTicket
       │    └─ TurnTicket       -> proceeds directly
       └─ runTurn($turnTicket, $loan)
            ├─ try { $result = $loan($actor); $exit = TurnExit::Returned; }
            │  catch (Throwable $e) { $exit = TurnExit::Threw; throw $e; }
            └─ finally {
                 $next = $ledger->leaveTurn($turnTicket, $exit ?? TurnExit::Unwound);
                 // If Unwound: ledger marks slot Poison (if turns > 0) or vacant+dirty (if last); no I/O in finally.
                 // If SettleTicket(Commit|RollBack): runs commit/rollback exclusively under SettleTicket,
                 //   then transitions to Kept, Dropped, or ClearTicket -> clearCache() -> $ledger->cleared().
               }
```

- **Contracts to preserve & verified consumers:**
  - CodeGraph blast radius identifies 32 callers of `ActorRuntime` across [ActorCallbacks.php](../../src/AppCallback/ActorCallbacks.php), [DaprAppBuilder.php](../../src/AppCallback/DaprAppBuilder.php), [DaprServiceProvider.php](../../src/Bridge/Laravel/DaprServiceProvider.php), Symfony [services.php](../../src/Bridge/Symfony/Resources/config/services.php), [examples/config.php](../../examples/config.php), and 5 test suites.
  - Preserve public signatures: `ActorRuntime::__construct()` (4- and 5-argument forms), `resolveActor()`, `deactivateActor()`, `doMethod()`, `ObjectFactory`, `CacheInterface`, and `ActorProxy`.
  - `ActorRuntime::deactivateAddressed()` ([ActorRuntime.php:644–647](../../src/Actors/ActorRuntime.php#L644-L647)) is `public final` marked `@internal`; its only production caller is [ActorCallbacks.php:118](../../src/AppCallback/ActorCallbacks.php#L118).
- **Responsibilities & open uncertainties:**
  - `KeyLedger` owns all per-key state transitions and instance-to-key indexing; `ActorRuntime` executes effects around tickets.
  - Open compatibility dispositions recorded in [020-actor-key-ownership/brainstorm.md#open-decisions-for-the-user](020-actor-key-ownership/brainstorm.md#L653-L695): D1 (rejecting concurrent instance reuse across live keys vs. per-Fiber frame stack), D2 (committing writes from direct `deactivateActor()` hooks outside a turn), D3 (running `onDeactivation()` once per activation), D4 (`Evicting` refusing concurrent activations with `503`), and D5 (post-commit cache-clear failure outcome).
- **Verifiable first slice & named check:**
  - **Slice 0 + Slice 1 of Spec 020:** Build the deterministic Fiber schedule harness (`ScheduleExplorer` in `tests/Mocks/`) against `ActorRuntime` at `26e500f` to replay the lost-write, duplicate-clear, nested-rollback, and destroyed-Fiber schedules, alongside the standalone `KeyLedger` unit model test (`tests/KeyLedgerTest.php`) checking invariants I1–I6 across exhaustive event sequences before modifying `ActorRuntime`.
  - **Check:** `./vendor/bin/phpunit -c phpunit.xml --filter 'KeyLedgerTest|HostedActorIdentityTest' && composer analyze && composer lint`.

---

### Candidate 2: Decouple HTTP Environment Resolution from gRPC Validation and Unify Framework HTTP Endpoint Defaults

- **Caller trace & evidence:**
  - `DaprHttpClient::fromEnvironment()` ([DaprHttpClient.php:34–47](../../src/Client/DaprHttpClient.php#L34-L47)) and `DaprHttpClient::create()` ([DaprHttpClient.php:146–162](../../src/Client/DaprHttpClient.php#L146-L162)) call `SidecarConfig::fromEnvironment()` ([SidecarConfig.php:33–47](../../src/Client/SidecarConfig.php#L33-L47)).
  - `SidecarConfig::fromEnvironment()` eagerly validates `DAPR_GRPC_ENDPOINT` via `self::grpc()` ([SidecarConfig.php:52–67](../../src/Client/SidecarConfig.php#L52-L67)) and throws `InvalidArgumentException` when `DAPR_GRPC_ENDPOINT` has no host—breaking HTTP-only callers (`fromEnvironment()`, `sidecar()`, `create()`).
  - Framework bridges wire Guzzle `Client` through `DaprHttpClient::sidecar($httpPort)` ([DaprExtension.php:76–81](../../src/Bridge/Symfony/DependencyInjection/DaprExtension.php#L76-L81), [DaprServiceProvider.php:198–206](../../src/Bridge/Laravel/DaprServiceProvider.php#L198-L206)), bypassing `DAPR_HTTP_ENDPOINT`. Both bridges also expose `grpc_port` ([Configuration.php:50–52](../../src/Bridge/Symfony/DependencyInjection/Configuration.php#L50-L52), [DaprExtension.php:94](../../src/Bridge/Symfony/DependencyInjection/DaprExtension.php#L94), [dapr.php:7](../../src/Bridge/Laravel/Resources/config/dapr.php#L7)) which no SDK client or worker reads.
- **Simpler structure & invariant owner:**
  - Keep all `DAPR_*` environment reads in `SidecarConfig`, but separate HTTP endpoint/token resolution from gRPC endpoint validation so HTTP client construction never fails on `DAPR_GRPC_ENDPOINT`, and route default Symfony/Laravel HTTP clients through the shared HTTP endpoint resolver.
- **Contracts to preserve:** `SidecarConfig::fromEnvironment()` continues to reject malformed `DAPR_GRPC_ENDPOINT`; `DaprHttpClient::sidecar()` and `create()` signatures and case-insensitive `dapr-api-token` precedence ([DaprHttpClient.php:155–157](../../src/Client/DaprHttpClient.php#L155-L157)) are preserved; Symfony's `dapr.grpc_port` parameter remains present until a compatibility decision is made.
- **Uncertainties:** Confirming framework precedence (`explicit dapr.http_port` > `DAPR_HTTP_ENDPOINT` > `DAPR_HTTP_PORT` > `localhost:3500`) and whether `grpc_port` is wired into framework gRPC entry points or deprecated.
- **Verifiable first slice & check:** Isolate HTTP resolution in [SidecarConfig.php](../../src/Client/SidecarConfig.php) / [DaprHttpClient.php](../../src/Client/DaprHttpClient.php) and verify under a malformed `DAPR_GRPC_ENDPOINT` in [DaprHttpClientTest.php](../../tests/DaprHttpClientTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/DaprHttpClientTest.php tests/SidecarConfigTest.php`).

---

### Candidate 3: Enforce Replayable Request Bodies in `IdempotentRetry` for Streaming `PUT` Calls

- **Caller trace & evidence:**
  - `BinaryStoreHandler::setAsync(..., overwrite: true)` ([BinaryStoreHandler.php:31–44](../../src/Client/Handlers/BinaryStoreHandler.php#L31-L44)) and `CryptoHandler::encryptStreamAsync()` / `decryptStreamAsync()` ([CryptoHandler.php:110–160](../../src/Client/Handlers/CryptoHandler.php#L110-L160)) issue `PUT` requests with a caller-supplied `StreamInterface` body.
  - When opt-in retries are enabled (`DaprHttpClient::fromEnvironment(retries: N)` at [DaprHttpClient.php:92–94](../../src/Client/DaprHttpClient.php#L92-L94)), `IdempotentRetry::middleware()` ([IdempotentRetry.php:33–55](../../src/Client/Internal/IdempotentRetry.php#L33-L55)) judges only HTTP method, URI path exclusions, and `ConnectException` / `503`.
  - If the first attempt consumes a non-seekable `StreamInterface` before receiving `503`, Guzzle reuses the request with the exhausted stream on retry, sending empty or partial bytes.
- **Simpler structure & invariant owner:**
  - `IdempotentRetry` owns retry eligibility at the HTTP boundary and must require a replayable request body (empty or seekable and rewindable) before approving a retry, avoiding stream buffering in handlers.
- **Contracts to preserve:** Opt-in retry budget (`retries = 0` default), backoff timing, and exclusions for `/v1.0/invoke/`, `/v1.0/actors/`, `/v1.0/bindings/`, and configuration subscribe/unsubscribe ([IdempotentRetry.php:45–50](../../src/Client/Internal/IdempotentRetry.php#L45-L50)).
- **Uncertainties:** Handling seekable streams positioned at a non-zero initial offset before attempt 1.
- **Verifiable first slice & check:** Add body replayability check in [IdempotentRetry.php](../../src/Client/Internal/IdempotentRetry.php) and test consuming `503` sends for non-seekable and seekable streams in [DaprHttpClientTest.php](../../tests/DaprHttpClientTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/DaprHttpClientTest.php`).

---

### Candidate 4: Stage `StateManager::loadObject()` Hydration Before Mutating Target Properties

- **Caller trace & evidence:**
  - `StateManager::loadObject()` ([StateManager.php:162–191](../../src/State/StateManager.php#L162-L191)) loops over `$this->state->getBulk()` results and mutates `$into->$property = $value` as each item is processed ([lines 181–188](../../src/State/StateManager.php#L181-L188)), updating `$this->objMap[$into] = new ObjectEtags($etags)` only at the end ([line 190](../../src/State/StateManager.php#L190)).
  - If a later item in the bulk response carries `$item->error !== null` ([line 175](../../src/State/StateManager.php#L175)), fails `Hydrator::resolveFromProperty()` ([line 183](../../src/State/StateManager.php#L183)), or fails property type assignment ([line 186](../../src/State/StateManager.php#L186)), earlier properties on `$into` remain mutated while `$this->objMap[$into]` retains the prior load's ETag snapshot.
  - `TransactionalState::begin()` ([TransactionalState.php:60–71](../../src/State/TransactionalState.php#L60-L71)) currently compensates on `$firstBegin` with `DeclaredProperties::restoreDefaults()`, which does not protect subsequent `begin()` reloads or direct `StateManager::loadObject()` callers.
- **Simpler structure & invariant owner:**
  - `StateManager::loadObject()` owns atomic bulk-load application by staging all item error checks, hydrations, and property type validations before writing properties onto `$into` and publishing `ObjectEtags`.
- **Contracts to preserve:** Public `StateManager::loadObject()` and `TransactionalState::begin()` signatures, absent-key handling (`!$item->found`), and `ObjectEtags` spending semantics.
- **Uncertainties:** Custom PHP property hooks with external side effects remain outside the declared-property contract.
- **Verifiable first slice & check:** Stage hydration in [StateManager.php:174–191](../../src/State/StateManager.php#L174-L191) and verify partial-failure immutability in [StateTest.php](../../tests/StateTest.php) and [TransactionalStateTest.php](../../tests/TransactionalStateTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/StateTest.php tests/TransactionalStateTest.php`).

---

### Candidate 5: Keep `SubscriptionPhase::Closed` Terminal in `StreamingSubscription`

- **Caller trace & evidence:**
  - In `StreamingSubscription::processNext()` ([StreamingSubscription.php:87–160](../../src/PubSub/StreamingSubscription.php#L87-L160)), if a handler calls `$subscription->cancel()` (setting `$this->phase = SubscriptionPhase::StopRequested` at [lines 184–186](../../src/PubSub/StreamingSubscription.php#L184-L186)) and then throws:
    1. The inner `catch (\Throwable $error)` ([lines 132–135](../../src/PubSub/StreamingSubscription.php#L132-L135)) records `$status = DeliveryStatus::RETRY` and `$failure = $error`.
    2. After writing the `RETRY` acknowledgement, lines 146–150 observe `$stopRequested === true`, set `$this->phase = SubscriptionPhase::Open`, and call `$this->cancel()`, which transitions to `SubscriptionPhase::Closed` and invokes `$this->stream->cancel()` once.
    3. Line 152 rethrows `$failure` inside the outer `try`, so the outer `catch (\Throwable $error)` ([lines 155–159](../../src/PubSub/StreamingSubscription.php#L155-L159)) sets `$this->phase = SubscriptionPhase::Open` and calls `$this->cancel()` a **second time**.
- **Simpler structure & invariant owner:**
  - `StreamingSubscription` owns `SubscriptionPhase`; `Closed` must be terminal so `$this->stream->cancel()` runs at most once even if `TopicEventStream::cancel()` is not idempotent.
- **Contracts to preserve:** A throwing handler still sends one `RETRY` acknowledgement, closes the subscription, and propagates its exception.
- **Uncertainties:** None.
- **Verifiable first slice & check:** Keep `Closed` terminal in [StreamingSubscription.php:146–159](../../src/PubSub/StreamingSubscription.php#L146-L159) and assert single cancellation in [StreamingSubscriptionTest.php](../../tests/StreamingSubscriptionTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/StreamingSubscriptionTest.php`).

---

### Candidate 6: Enforce End-to-End Deadline Budgets Across `WorkflowHandler` Polling

- **Caller trace & evidence:**
  - `WorkflowHandler::waitFor()` ([WorkflowHandler.php:154–177](../../src/Client/Handlers/WorkflowHandler.php#L154-L177)) computes `$deadline = hrtime(true) + (int) ($timeoutSeconds * 1e9)` and loops:
    1. Calls `$this->getWorkflowState($instanceId)` without passing the remaining time budget to the transport (allowing a single poll to wait up to `DaprHttpClient::DEFAULT_TIMEOUT` = 60s plus retries).
    2. Accepts `$reached($state)` even if `$deadline` passed while the request was in flight ([lines 167–169](../../src/Client/Handlers/WorkflowHandler.php#L167-L169)).
    3. Sleeps the full `usleep($pollIntervalMs * 1000)` ([line 175](../../src/Client/Handlers/WorkflowHandler.php#L175)) without clamping to the remaining budget and starts the next poll before re-checking expiry.
- **Simpler structure & invariant owner:**
  - `WorkflowHandler::waitFor()` clamps sleep duration to remaining budget and checks expiry before each follow-up poll and late response; `GuzzleTransport::request()` ([GuzzleTransport.php:27–55](../../src/Client/Transport/GuzzleTransport.php#L27-L55)) forwards an optional per-call `timeout` option to Guzzle.
- **Contracts to preserve:** `timeoutSeconds = 0` performs one immediate probe; custom `SidecarTransport` implementations remain compatible.
- **Uncertainties:** Confirming strict deadline rejection for a terminal state that arrives after `$deadline` on a positive timeout.
- **Verifiable first slice & check:** Enforce polling loop deadline and sleep clamping in [WorkflowHandler.php:164–176](../../src/Client/Handlers/WorkflowHandler.php#L164-L176), verified in [WorkflowTest.php](../../tests/WorkflowTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/WorkflowTest.php`).

---

### Candidate 7: Bound `TaskHubGrpcWorker` Unary RPCs, Align TLS/IPv6 Target Formatting, and Make Final Result Serialization Failures Explicit

- **Caller trace & evidence (at `26e500f` after `0253c09`):**
  - Commit `0253c09` resolved worker token propagation (`CallMetadata::authenticated()` at [TaskHubGrpcWorker.php:279–283](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L279-L283)) and status mapping (`RpcResponse::assertStatus()` at [TaskHubGrpcWorker.php:289–296](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L289-L296)). Four architectural gaps remain at the worker boundary:
    1. **Unbounded unary RPCs & post-stop reconnect sleep:** `hello()` ([lines 310–321](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L310-L321)), `sendWorkflowResponse()` ([lines 550–554](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L550-L554)), and `sendActivityResponse()` ([lines 570–574](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L570-L574)) pass no `$options` timeout to the generated gRPC client calls, unlike `GrpcConnection::unary()` ([GrpcConnection.php:68, 134–138](../../src/Client/Grpc/GrpcConnection.php#L68)). And in `TaskHubGrpcWorker::serve()` ([lines 117–137](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L117-L137)), if a stream or completion fails after `stop()` was requested, the catch block still executes `usleep(max(0, $this->retryDelayMs($failures)) * 1000)` before the `while ($this->phase === WorkerPhase::Running)` loop condition exits.
    2. **IPv6 & TLS target discrepancy:** `GrpcConnection` brackets bare IPv6 hosts (`[host]:port` at [GrpcConnection.php:38–40](../../src/Client/Grpc/GrpcConnection.php#L38-L40)) and verifies TLS against the configured host, whereas `TaskHubGrpcWorker` concatenates `$this->daprHost . ':' . $this->daprPort` ([lines 208, 246](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L208)) and forces `'grpc.ssl_target_name_override' => 'localhost'` when `$this->useTls` is true ([lines 256–258](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L256-L258)).
    3. **Silent result omission on `json_encode` failure:** `JsonPayload::encode()` ([JsonPayload.php:39–51](../../src/Workflow/Runtime/JsonPayload.php#L39-L51)) returns `null` when `json_encode($value)` returns `false` (e.g., `NAN`, `INF`, invalid UTF-8). While an exception from `JsonSerializable::jsonSerialize()` fails the work item ([WorkflowCompletionDeliveryTest.php:98–120](../../tests/WorkflowCompletionDeliveryTest.php#L98-L120)), a non-throwing unencodable return value completes the workflow or activity as `COMPLETED` with an absent output.
    4. **Idle stream shutdown bound:** The worker requests `WORKER_CAPABILITY_HEALTH_PING` ([TaskHubGrpcWorker.php:328](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L328)), which relies on Dapr's 30s health ping cadence to wake a blocked native `GetWorkItems` read on `SIGTERM`.
- **Simpler structure & invariant owner:**
  - `TaskHubGrpcWorker` skips backoff sleep when `$this->isStopRequested()` is true, bounds unary handshake/completion calls with a finite deadline, shares IPv6 host bracketing with `GrpcConnection`, and fails final workflow/activity results explicitly when `json_encode()` fails on a non-null result.
- **Contracts to preserve:** Single completion attempt per work item (transport failures reach reconnect without sending a substitute failure response), `ReconnectBackoff` streak threshold, replay determinism, and protected subclass hooks.
- **Uncertainties:** Whether local TLS setups depend on `grpc.ssl_target_name_override = 'localhost'` and whether existing workflow histories depend on omitting unencodable non-result payloads (scheduled inputs/custom status).
- **Verifiable first slice & check:** Skip reconnect backoff sleep when `isStopRequested()` is true in [TaskHubGrpcWorker.php:126–137](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L126-L137) and bracket bare IPv6 hosts in [TaskHubGrpcWorker.php:208, 246](../../src/Workflow/Runtime/TaskHubGrpcWorker.php#L208), verified in [WorkerLifecycleTest.php](../../tests/WorkerLifecycleTest.php) and [WorkflowWorkerSidecarCallsTest.php](../../tests/WorkflowWorkerSidecarCallsTest.php).

---

### Candidate 8: Align Framework Adapter Contracts (Laravel Literal Route Escaping & Symfony Lock Lease Renewal)

- **Caller trace & evidence:**
  - **Laravel literal callback routes:** `DaprRouteRegistrar::uri()` ([DaprRouteRegistrar.php:50–58](../../src/Bridge/Laravel/Routing/DaprRouteRegistrar.php#L50-L58)) runs `rawurldecode($segment)` on every non-placeholder segment before passing the URI to Laravel's `Router::match()`. A percent-encoded literal segment containing braces (such as topic `a{b}`, encoded in `Subscription` as `a%7Bb%7D`) decodes to `a{b}` and is compiled by Laravel as a `{b}` route parameter that can intercept neighboring routes. Symfony's [DaprRouteLoader.php:110–132](../../src/Bridge/Symfony/Routing/DaprRouteLoader.php#L110-L132) already isolates such segments into regex-constrained `_dapr_literal_{n}` placeholders.
  - **Symfony Lock lease renewal:** `DaprLockStore::putOffExpiration()` ([DaprLockStore.php:77–94](../../src/Bridge/Symfony/Lock/DaprLockStore.php#L77-L94)) calls `$this->lockHandler->lock()` with the existing token. Symfony's `Lock::acquire()` calls `save()` and then immediately calls `putOffExpiration()` when configured with a TTL, whereas Dapr 1.19's Redis lock store (`SETNX`) rejects `TryLock` while the key is held even for the same `lockOwner`. The unit mock in [DaprLockStoreTest.php:22–35](../../tests/DaprLockStoreTest.php#L22-L35) permits same-owner reacquisition.
- **Simpler structure & invariant owner:**
  - `DaprRouteRegistrar` owns literal-segment regex constraints for decoded characters that Laravel's router treats as syntax (`{`, `}`).
  - `DaprLockStore` enforces Dapr's fixed-lease acquisition contract and surfaces unsupported lease renewal explicitly.
- **Verifiable first slice & check:** Constrain decoded literal segments containing braces in [DaprRouteRegistrar.php](../../src/Bridge/Laravel/Routing/DaprRouteRegistrar.php) and verify parity with [SymfonyBridgeTest.php](../../tests/SymfonyBridgeTest.php) in [LaravelRoutesTest.php](../../tests/LaravelRoutesTest.php) and [LaravelRouteCacheTest.php](../../tests/LaravelRouteCacheTest.php) (`./vendor/bin/phpunit -c phpunit.xml tests/LaravelRoutesTest.php tests/LaravelRouteCacheTest.php`).

---

## 4. Recommended Starting Order

1. **Candidate 1 ([Spec 020: Centralize actor key ownership](020-actor-key-ownership/spec.md)):** Start with Slice 0 (`ScheduleExplorer` deterministic Fiber harness in `tests/Mocks/`) and Slice 1 (pure `KeyLedger` state machine and model tests in `tests/KeyLedgerTest.php`) against the fast-forwarded `26e500f` baseline before migrating `ActorRuntime` in Slice 2.
2. **Candidates 2–5 (Independent single-boundary fixes):**
   - Isolate HTTP environment config from gRPC endpoint validation in [SidecarConfig.php](../../src/Client/SidecarConfig.php) / [DaprHttpClient.php](../../src/Client/DaprHttpClient.php) (Candidate 2).
   - Guard non-replayable streaming request bodies in [IdempotentRetry.php](../../src/Client/Internal/IdempotentRetry.php) (Candidate 3).
   - Stage bulk hydration in [StateManager.php](../../src/State/StateManager.php) (Candidate 4).
   - Keep `SubscriptionPhase::Closed` terminal in [StreamingSubscription.php](../../src/PubSub/StreamingSubscription.php) (Candidate 5).
3. **Candidates 6–8:** Enforce `WorkflowHandler` polling budgets (Candidate 6), bound `TaskHubGrpcWorker` unary calls and result serialization (Candidate 7), and align the Laravel/Symfony bridge contracts (Candidate 8).

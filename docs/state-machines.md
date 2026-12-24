# State machines

For people who change the SDK: every object whose behavior depends on what happened to it before, with its states, rules
and transitions. Words in capitals are defined in the [glossary](../GLOSSARY.md). Update this file together with the code.

Each section names what can happen in between, because most mistakes are there:

- a **suspension**: a Task waits for the Sidecar, and its siblings change the same object meanwhile;
- a **cancellation**: `TaskCancelled` is thrown at the wait, and only `finally` blocks run;
- a **stop**, a **drain** or a **lost connection** while work is under way;
- a **retry** or a **redelivery** of something that may have happened already.

Rules for all of them:

1. The object that holds a state guards it. Misuse by the caller throws `IllegalStateTransition` and changes nothing.
2. Input from the Sidecar never throws it: what does not fit the state is ignored, or ends the connection.
3. An enum or a set of readonly variants holds the state, not a combination of bools, null and timestamps. Machines that
   do not follow this yet are marked **implicit**.
4. An outcome that is not known (sent, but no answer) is a state of its own, not "it did not happen".

[Findings](#findings) lists what the code does against its table.

## Concurrent calls

### Task

One closure on its own fiber. `Concurrency\Internal\Task` guards the phases, `TaskRunner` moves them.

States: `TaskPhase` × `Cancellation`; a suspended Task also knows what it is suspended on (a promise or a Group).

Invariants: only a running Task suspends; `TaskCancelled` is thrown at most once; a finished Task stays finished; a Task
ends before its Group does.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| NotStarted, Suspended | `wake()` | cancellation is not Requested | Running | the fiber starts or goes on |
| NotStarted, Suspended | `wake()` | Requested | Running, Delivered | `TaskCancelled` is thrown into the fiber |
| Running | `suspendOn()` | not Requested | Suspended | |
| Running | `suspendOn()` a promise | Requested | Running, Delivered | the call is aborted; throws `TaskCancelled` instead of waiting |
| Running | `suspendOn()` a Group | Requested | Suspended, Requested | that Group is cancelled first; `wake()` once it has settled |
| NotStarted | cancel | | Finished | never runs |
| Suspended on a promise | cancel | None | Running, Delivered | the call is aborted, then `wake()` |
| Suspended on a Group | cancel | None | Suspended, Requested | the nested Group is cancelled first; `wake()` once it has settled |
| Running | cancel | None | Running, Requested | nothing until the next wait |
| Running | the fiber ends | | Finished | the Group records the outcome |
| any | cancel | Requested or Delivered, or Finished | unchanged | cleanup may wait normally |

Not allowed: waking or suspending in any other phase throws `IllegalStateTransition`.

In between: a Task is *running while siblings advance* only if it drives the Scheduler itself, by starting a Group in a
raw `\Fiber`. A sibling can fail there, so Running + Requested is reachable. A host library's own await inside a Task
(`Amp\delay()`) suspends the fiber behind the back of the Scheduler, which then never resumes it; the
[concurrency guide](concurrency.md) forbids it.

### Group

The Tasks of one `all()` or `race()`, in `Concurrency\Internal\Group`.

States: `GroupPhase` says whether the outcome is decided, `remaining` how many Tasks still have to end. The Group is
settled when none is left (**implicit**: `Running` with nothing left means that all have succeeded, or that
the Group was cancelled from outside, and nobody reads its results).

Invariants: the first failure, or the first success of a race, is the outcome and never changes; nobody reads the outcome
before the Group has settled; no Task or call outlives its Group.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| Running | a Task succeeds | `all()` | Running | its result is kept |
| Running | a Task succeeds | `race()` | Won | the others are cancelled |
| Running | a Task fails | not by its own cancellation | Failed | the others are cancelled |
| Running | a Task ends by its cancellation | | Running | the parent is being cancelled and never reads results |
| Won, Failed | a Task ends in any way | | unchanged | its outcome is dropped |
| any | the last Task ends | | settled | the parent goes on, or the Host loop is woken |

Not allowed: reading a failure or results in the wrong phase throws `IllegalStateTransition`.

In between: cleanup of a cancelled Task may suspend, so the Group settles later than it is decided. A top-level Group
waits through `HostWaiter`. If the Host's waiter throws, the Group is cancelled and driven to its end before the
exception goes on. A wake that is queued already may still run then; the adapters register one per wait.

### Delay

`DelayClock` keeps a pending promise per delay: pending → fired (deadline, or a blocking wait) or cancelled. Only the
first of these takes the entry, so a delay is never fulfilled twice.

### Retried call

`Client\Internal\CurlCalls` joins all attempts of a call (`CurlCall`) into one promise. A call is in its list `$calls` until it has
ended. Its `$attempt` is set while a request is in flight; between two attempts, `$retryAt` holds the time of the next one.

Invariants: at most one attempt is in flight; a call that has left the list never comes back, so no attempt starts after its end.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| In flight | answer or failure | worth another attempt | Backing off | remembers whether the attempt may have been sent |
| In flight | answer or failure | otherwise | Ended | becomes the result |
| Backing off | the time has come | | In flight | sends the request again |
| In flight, Backing off | cancel | | Ended | aborts the request or the pause |
| Ended | cancel | | Ended | ignored by the promise |

Retries: only idempotent calls (`IdempotentRetry`). Once an attempt may have been sent, the call never ends with
`ConnectionFailed`. cURL itself sends a request again when a kept connection dies without an answer;
`CurlAttempt` refuses that for a call with effects, and the call ends with a `SidecarUnavailable`.

## State

### Transactional state

`State\TransactionalState` stages property writes for one State transaction (`TransactionPhase`).

Invariants: a write after `begin()` is staged or refused, never lost; nothing is staged while the object is loaded or committed; a failed
`begin()` or `commit()` restores what was there.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| New | `begin()` | nothing written yet | Loading | the properties become virtual |
| New | `begin()` | written before | New | `IllegalStateTransition` |
| Open, Committed | `begin()` | | Loading | staged changes are dropped once the load succeeds |
| Loading | the store answers | values fit the types | Hydrating | |
| Hydrating | all values applied | | Open | empty transaction, new ETags |
| Loading, Hydrating | a failure or cancellation | | the phase before `begin()` | values and staged changes as before |
| Open | write, `unset()` | declared property | Open | staged |
| Open | `commit()` | | Committing | |
| Committing | the Sidecar confirms, or nothing was staged | | Committed | the ETags are spent if an operation carried one |
| Committing | a failure or cancellation | | Open | staged changes stay for another `commit()` |

Not allowed: a write is refused with `IllegalStateTransition` while the state is Loading, Committing or Committed. Before the first `begin()` a property is plain PHP, so a write is accepted, and `begin()` then throws
`IllegalStateTransition`; after a failed first `begin()` the write itself does. `IllegalStateTransition` also answers `begin()` while loading or committing, and `saveObject()`/`loadObject()` between `begin()` and the end of `commit()`.
Reads are allowed in every phase: while loading they show the
values from before, and a property whose delete is staged reads as its declared default (without one,
a property that cannot be null ends in PHP's `TypeError`).

In between: both `begin()` and `commit()` suspend. After a lost answer to `commit()` the store may have the values; the
next `commit()` then ends in `EtagConflict` if an operation carries an ETag, and writes the same values again otherwise.

### ETags of an object

`State\Internal\ObjectEtags`, per object in `StateObjects`: none → loaded (fresh) → spent.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| any | `loadObject()`, `begin()` | | fresh | remembers the key prefix |
| fresh | a write succeeds | same prefix, some ETag was loaded; for a transaction, an operation carried one | spent | |
| fresh | a write fails | | fresh | |
| spent | a write with ETags | | spent | `IllegalStateTransition`, nothing is sent |
| spent | an explicit last-write save, or a save under another prefix | | spent | sent without ETags |

In between: a load during a save replaces the ETags, and the save then does not spend the new ones. If that load was read
before the write, the next save ends in `EtagConflict` instead of `IllegalStateTransition`; nothing is overwritten.

### Lock lease

`Bridge\Symfony\Lock\DaprLockStore` keeps a `LockLease` in the Symfony key: none, AcquisitionUncertain,
Acquired, or ReleaseUncertain (`LockLeasePhase`). `PendingAcquisitions` holds the keys whose acquisition is under way; it is separate because it must
not be serialized with the key.

Invariants: a lease that the Sidecar may have granted can be released; one key has at most one acquisition under way.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| none, expired | `save()` | | pending | a new token is sent |
| pending | granted | | Acquired | |
| pending | held by another owner | | none, or the expired lease | `LockConflictedException` |
| pending | `save()`, `delete()` | | pending | `LockAcquiringException`, `LockReleasingException` |
| pending | certainly not sent (`ConnectionFailed`) | | none, or the expired lease | |
| pending | any other failure, or cancelled | | AcquisitionUncertain | the token is kept |
| AcquisitionUncertain | `save()` | | pending | unlocks with the old token first; if that fails, stays uncertain and throws `LockAcquiringException` |
| AcquisitionUncertain | `delete()` | | ReleaseUncertain | unlock is sent |
| Acquired | `save()` | time left | Acquired | nothing is sent |
| Acquired | `delete()` | | ReleaseUncertain | unlock is sent |
| ReleaseUncertain | an answer other than an internal error | the lease is still the same one | none | |
| ReleaseUncertain | a failure or cancellation | | ReleaseUncertain | `delete()` can be repeated with the same token |
| ReleaseUncertain | `save()` | | ReleaseUncertain | `LockAcquiringException`: release first |

### Cache pool

`Bridge\Symfony\Cache\DaprCachePool` keeps deferred entries with a generation: queued → written. `commit()` removes an
entry only if its generation is still the one it wrote, so an entry that a sibling queues, replaces or deletes meanwhile
keeps its own state. A failed write leaves the entry queued. Two writes of one key that are in flight at once reach the
store in any order, as with any other client.

## Actors

### Key ledger

`Actors\Internal\KeyLedger` decides who may use an Actor. It does no I/O and never suspends. `ActorRuntime`,
`Activation` and `Settlement` do the work between two transitions while they hold a ticket.

States, one per Actor: vacant, or a `Slot`: `Activating`, `Active` (with the open Turns, and a `Retention` of Keep < Drop
< Poison), `RollingBackNested`, `Settling`, `Evicting`.

The outermost Turn is the one that started while no other was open. The others are Nested turns as long as it is open. It may
leave first, for example when it gave up waiting for a call that leads back to the Actor. From then until no Turn is open, each
one commits for itself, and one that fails takes the open ones down with it.

Invariants: every slot except `Active` is exclusive; `Retention` only rises; only the ticket of a phase finishes it; an
instance belongs to one Activation; a Turn that is not nested reports success only after its commit; whoever gives a
ticket up in any way leaves the key usable: vacant, or open to the remaining Turns; `onDeactivation()` runs at most once per Activation.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| vacant | `admitTurn()` | | Activating | |
| vacant | deactivate an instance without Activation | | Evicting | |
| Activating, Active, RollingBackNested, Settling | deactivate another instance of the Actor | | unchanged | only that instance's hook runs |
| Activating | instance bound | | Activating | an instance held elsewhere is refused |
| Activating | succeed | bound | Active, one Turn | |
| Activating | fail | | vacant | |
| Active | `admitTurn()` | idle, the same Reentrancy token, or not a call from the Sidecar (deactivations included) | Active, one Turn more | |
| Active | deactivate its instance | | Active, one Turn more, at least Drop | |
| Active | a Nested turn returns | | Active | the turn fails if Poison |
| Active | a Nested turn throws | not a deactivation | RollingBackNested | at least Drop |
| Active | a Turn that is not nested returns | below Poison | Settling | saves all changes so far, also those of open Turns |
| Active | a Turn that is not nested, or a deactivation, throws | | vacant, or Active with Poison while Turns are open | nothing more is saved; the states are discarded |
| Active | a Turn that is not nested returns | Poison | vacant, or Active while Turns are open | that turn fails |
| RollingBackNested | an enclosing Turn leaves | | RollingBackNested, Poison | that turn fails |
| RollingBackNested | finished | Turns are open | Active | Poison if it failed |
| RollingBackNested | finished | no Turn is open | vacant | |
| Settling | an open Turn leaves | | Settling, Poison | that turn fails, and so does the commit if it is not sent yet; one that returns in a Task waits for the commit instead |
| Settling | saved | Keep, or Turns are open | Active | |
| Settling | saved | otherwise | vacant | |
| Settling | not saved | | vacant, or Active with Poison while Turns are open | |
| Evicting | finished | | vacant | |
| any | the holder unwinds | | vacant, or Active with Poison while Turns are open | |

Not allowed: a call to an exclusive slot, or of another call chain, is refused with `ActorBusy` and has no effect. A stale
ticket throws `IllegalStateTransition`; unwinding with one does nothing, so callers unwind in `finally`.

In between: everything that a ticket covers suspends. The Sidecar may call again after it has given up on a Turn, so a
Turn nests only with the token of the outermost one. A Turn whose commit got no answer counts as failed: the
Activation is forgotten, and the next one reads what the store has.

### Actor state

`Actors\Internal\ActorStates` (`ActorStatesPhase`) holds the state objects of one Activation, each in a `TrackedState`. The
objects are plain: they can be read and written in every phase. Whether they have changed is found by comparing the JSON
of each property with what was saved last.

| From | Trigger | To | Effect |
| --- | --- | --- | --- |
| Ready, Saving, RollingBack | `get()` | unchanged | the first one loads the state; one loaded while Saving is not part of that save |
| Ready | `save()` | Saving | the changes of all states are sent as one transaction |
| Saving | confirmed | Ready | what was sent counts as saved |
| Saving | a failure or cancellation | Ready | what was sent is *uncertain* |
| Ready | `rollBack()` | RollingBack | changed properties get the value that was saved last |
| RollingBack | uncertain keys are read again | Ready | |
| any | the Activation is poisoned while Turns are open | Discarded | no Turn, open or committing, can save the changes of a failed one |

Not allowed: a save or rollback while Discarded, or a rollback while Saving or RollingBack, throws
`IllegalStateTransition`. So does a save while Saving or RollingBack, except in a Task, where it waits.

Each property (`TrackedProperty`) is saved, changed or uncertain. An uncertain one, whose save was not confirmed, is sent with
the next save even if it has its old value again.

In between: a write while Saving stays a change. The next save sends it. After the save of the last open Turn, `Settlement`
undoes it and logs an error, because it would belong to no call. A Nested turn that fails while the outer one saves cannot roll
back, which poisons the Activation. Hydration and `jsonSerialize()` are code of the application and may suspend.

### Callback loan

`Actors\Internal\CallbackLoan` tells a refusal by the Actor runtime from the same exception thrown by the Actor's code:
Waiting → refused (`ActorBusy` or `NotFound`, the last one counts) or Invoked. Once invoked, no refusal is recorded.

## Connections

### HTTP/2 connection

`Grpc\Internal\Http2\Connection` (`ConnectionPhase`), one per Channel, never reopened.

Invariants: only Open takes calls; `closing()` settles once, at the first transition; when the socket is gone, every
stream has ended.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| Open | GOAWAY | error 0 | Draining | calls that the Sidecar did not take fail with `ConnectionFailed` |
| Open | stream numbers used up | | Draining | |
| Open | socket closed, protocol violation, GOAWAY with an error, too few streams, `close()` | | Lost | every stream fails |
| Draining | the same | | Drained | every stream fails, as part of the shutdown |
| Drained, Lost | any | | unchanged | |

Not allowed: `call()` throws `ConnectionFailed`, so that the caller knows that nothing was sent.

In between: GOAWAY may arrive several times with a lower last stream each time. `FrameSocket` below it is greeting →
open → ended with bytes left to read → closed (**implicit**); bytes that arrived before the end are read first, so the
reason of a shutdown is not lost.

### HTTP/2 stream

`Grpc\Internal\Http2\Stream` (`StreamPhase`). `Multiplexer` holds it back until the server permits one more.

Invariants: `ended()` settles once; messages that arrived are delivered before the failure; no byte follows END_STREAM.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| Open | `send()` | | Open | queued within the windows |
| Open | `finish()` | | Finishing | |
| Finishing | the last byte leaves | the server has permitted the stream, and the windows are large enough | Finished | END_STREAM |
| Open, Finishing, Finished | the server ends or resets it, deadline, connection lost | | Ended | with the status, or the failure |
| Open, Finishing, Finished | `cancel()` | | Ended | reset, unread messages are dropped |
| Ended | any | | Ended | a message is dropped |

Not allowed: `send()` after `finish()` throws `IllegalStateTransition`. In between: the
server may end a stream while the client still sends, so a worker asks `MessageQueue::canAnswer()` after each suspension.

## Workers

### Stream worker

`Worker\Internal\StreamWorker` runs every worker (`WorkerPhase`) and is the only one that reconnects.

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| Idle | `run()` | | Running | |
| Idle | `stop()` | | StopPending | |
| StopPending | `run()` | | Idle | returns at once |
| Running | `stop()`, stop signal | | Stopping | nothing new is taken |
| Running | the session ends or fails | fewer than 5 failures in a row, not refused | Running | reconnects after a backoff |
| Running | the session fails | otherwise | Idle | throws the failure |
| Stopping | the session ends or fails | fewer than 5 failures in a row, not refused | Idle | returns |
| Stopping | the session fails | otherwise | Idle | throws the failure |

Not allowed: `run()` while running throws `IllegalStateTransition`. `ReconnectBackoff` counts the failures in a row; a
session that ended normally or lasted a minute starts a new count.

In between: a connection that drained may abort its last calls, which is no failure if it has served anything. What the
session had not confirmed is redelivered, so handlers and Activities run at least once.

### Stop signals

`StopSignals` shares one handler among the workers of a process (**implicit**: two lists, a pending signal, a timestamp).

| From | Trigger | Guard | To | Effect |
| --- | --- | --- | --- | --- |
| not watching | a worker starts | | watching | installs the handlers |
| watching | signal | | stopping, repeats expected | stops all running workers |
| stopping, repeats expected | signal, or a worker starts | within 0.5 s | same | belongs to the same request |
| stopping | all workers drain, 0.5 s have passed | | next signal kills | default handlers, which also work in a system call |
| stopping | a worker starts | after 0.5 s | watching | this one gets a graceful stop of its own |
| any | the last worker ends | | not watching | previous handlers come back |

`SignalHandlers` keeps per signal: not installed → installed ⇄ released → restored. A handler that the App has replaced
meanwhile, and an ignored signal, are left alone. A handler only sets a flag; an interrupted write could corrupt a stream.

### Sessions

What a worker does on one connection. They share `MessageQueue`: open → draining (`canAnswer()`, not `isOpen()`) → ended.

- `WorkItemLoop`: a stop lets the work under way finish and reports it, but gives up waiting for an App that did not
  answer. A drain or the end of the stream cancels the work, because the Sidecar takes no more results.
- `TopicStreams`: a drain or stop lets the running Deliveries finish and confirms them; then the streams are half-closed.
  The end of the stream of any topic cancels the Deliveries of all topics; the new session subscribes to all again.
- `ActorStream` (**implicit**: a counter and a timestamp): serving → finishing (a stop or drain while Turns run; calls
  that these Turns may depend on are still served, after a stop for 10 s and then refused with 503) → closing. The end of
  the stream cancels the Turns. However a session ends, the Actors kept in memory are deactivated afterwards.
- `ConfigurationStream`, whose `ComparisonTimer` starts with the confirmation:

| From | Trigger | To | Effect |
| --- | --- | --- | --- |
| waiting | the first message confirms the subscription | settling | reads the whole store |
| settling | 2 s after the confirmation | watching | compares: a Component may have subscribed after it confirmed |
| settling, watching | a change | same | reads the changed keys |
| watching | a minute has passed | watching | compares the whole store |

The applied values outlive a connection, so a new one reports what was missed. An update counts as applied only after the
callback has taken it.

## Workflows

### Recorded history

`Workflow\Internal\Replay\RecordedHistory` folds the events of a Workflow instance (`OrchestrationPhase`) and is then only
read.

| From | Trigger | To | Effect |
| --- | --- | --- | --- |
| Active | suspended | Suspended | |
| Suspended | suspended | Suspended | nothing: one resume ends any number of suspends, as in Dapr |
| Suspended | a turn starts | Suspended | its patches and time count at once |
| Suspended | any other event | Suspended | kept until the resume, in the order of arrival |
| Suspended | resumed | Active | the kept events take their place in history now |
| Active, Suspended | terminated | Terminated | kept events are dropped |
| Active | resumed | Active | ignored |
| Terminated | any | Terminated | recorded, but nothing reads it; a second termination replaces the output |

Redelivery: Dapr 1.19 drops a second outcome of the same task before it is stored.

### Workflow task

`Workflow\Internal\Task\ResolvableTask`: pending → succeeded or failed, once. A second outcome throws
`IllegalStateTransition`. A result that does not fit the type in `as` fails the task, and a retry chain does not repeat it. The
kinds add:

- `RetryingTask`: `AttemptInFlight` → (failed, and the policy allows another attempt) → `RetryTimerInFlight` → (timer
  fired) → `AttemptInFlight`. It resolves only while an attempt is in flight.
- `EventWaitTask` (**implicit**: two nullable fields): without a timeout, covered by an event that is there already, or
  armed with a timer. A covered wait is armed when an earlier wait takes its event.
- `WhenAllTask`, `WhenAnyTask`: resolve from their children in the order of history, not of the arguments.

Invariants: outcomes apply in the order of history; sequence IDs are allocated in the same order on every replay.
Most workflow tests replay their history cut after every turn, with `tests/Mocks/ReplayHarness.php`.

### Fiber of a workflow turn

`Workflow\Internal\Replay\WorkflowFiber` (`WorkflowFiberPhase`) runs the workflow function of one turn. `await()` can be called in
every phase:

| Phase | `await()` in the workflow | `await()` in another fiber | Ends |
| --- | --- | --- | --- |
| Running | suspends the function, or returns the outcome that is there | throws, and the turn fails even if the function catches it | when the function returns, throws, or waits for a Task without an outcome |
| Closing | returns null; PHP runs the open `finally` blocks | throws | when these blocks have ended; what they asked for is dropped |
| Closed | throws; only a function whose fiber the app has stored gets here | throws | |

Something other than `await()` that suspends the function while it is Running gets an exception, and the turn fails too.
`RefusedWaits` counts everything that is refused. After 1,000 times a `finally` block gets an exception as well, and after 100,000
the process ends: the function catches everything and would go on for ever.

### End of a workflow turn

`OrchestrationExecutor` (**implicit**: spread over the replay). The first line that applies counts:

| The run | Answer |
| --- | --- |
| the instance was terminated | terminated, without running the function |
| the instance is suspended | nothing but the custom status |
| a Task differed from history, even if the function caught it | failed as non-deterministic; nothing is started |
| the function waited in a wrong way, even if it caught the error | failed; Independent workflows that it started before still start |
| the function threw | failed; Independent workflows that it started before still start |
| it ended before all recorded Tasks were reached | failed as non-deterministic |
| it asked to continue as new, even if it caught the exception | continued as new, after its starts are saved |
| it returned | completed |
| it waits | the new Tasks |

### Workflow tester

`Testing\Internal\TestedWorkflow` stands in for the Sidecar: Pending → Running ⇄ Suspended → Completed, Failed or
Terminated, and beside it *stalled* until the test deploys other code. A terminal instance takes no further Turn. Continue
as new starts another generation, for which timers and outcomes of the earlier one mean nothing.

## Not state machines

Reviewed, and simple enough as they are: `Workflow\Registry` (frozen by the first worker), `LazyHandler` (resolved once),
`HeaderBlock` in `ResponseReader`, `EndSignal`, `HttpExecutor` (two counters in one loop), the `HostLoop` bridges (timer
or none).

Implicit on purpose, because an enum would only repeat the data that decides:

- `StopSignals`: the workers in its two lists are needed anyway. Which list is empty, and the time of the stop, are the
  state.
- `SignalHandlers`: what to restore differs per signal. `tests/Fixtures/signalled-worker.php` pins the behavior.
- `Activating`: `tests/Actors/Internal/TurnScheduleTest.php` sends calls in every order, also while the actor activates.
- `ActorStream`: the number of running Turns is the state; the time of the stop only limits it.
- `EventWaitTask`: a timer without a deadline is the only combination that makes no sense, and nothing creates one.
- `OrchestrationExecutor::answer()`: the order of its conditions is the table above.
- `FrameSocket`: what ends the socket, and what is left to read, change independently.
- `Group`: settled is a question about the Tasks, not about the outcome.
- `TestedWorkflow`: `WorkflowActions` sets the result and the failure together with the terminal status. `record()` only
  moves between Running and Suspended.
- The nullable queue of a session: it exists from the subscription until `serve()` ends. Apart from `ActorStream`, which
  also looks at its running Turns, `release()` asks for nothing else.

## Findings

What the code did against the tables above. Order: by impact. Confirmed means that a script or test against the real
classes shows it.

### Confirmed

| # | Machine | What happens | Impact | Status |
| --- | --- | --- | --- | --- |
| 1 | Task, Group | A Task that is cancelled while it runs, and then makes a call or opens a Group, gets `TaskCancelled`, but the call or the Tasks go on without an owner. | A write that was reported as cancelled reaches the store later, during another Group; Tasks outlive their Group. In 5 % of random trees with a Group in a raw fiber, in none without. | fixed |
| 2 | Recorded history | A client suspends a Workflow instance twice and resumes it once. Dapr counts it as running, the replay as suspended. | The instance reports RUNNING and never goes on, until somebody resumes it again. | fixed |
| 3 | End of a workflow turn | The function catches the mismatch with history and throws an exception of its own. The answer reports that one, and starts its Independent workflows. | Workflows are started that nobody may have asked for; the failure hides that the code has changed. | fixed |
| 4 | Lock lease | The answer to an acquisition is lost, or its Task is cancelled. The token is forgotten. | `release()` reports success although the lock is held; nobody gets it until the lease ends, 300 s by default. | fixed |
| 5 | Transactional state | A read during a reload returns the declared default: neither the value before nor the one in the store. A read after `unset()` of a typed property ends in a `TypeError`. | Decisions based on a value that never existed. | fixed, except for a property that has no default and cannot be null: reading it after `unset()` still ends in a `TypeError` |
| 6 | Configuration stream | The 2 s of the settling step start with the connection. When the Sidecar confirms later than that, the step is skipped. | A change of that moment is noticed up to 60 s late. | fixed |
| 7 | HTTP/2 connection, stream | A connection that is lost while it drains stays Draining. `send()` after `finish()` is accepted; it is lost once END_STREAM has left. | Wrong report only; no caller sends after `finish()`. | fixed |

### Latent

- `RecordedHistory` keeps the last of several outcomes of one Task, and prefers a failure whatever its position. A second
  one would change what earlier turns have decided. Dapr 1.19 and later never store a second one of the same kind.
- A stop signal that arrives between the last look at it and the end of the last worker is forgotten. It asks for a stop
  of the workers, and these have ended.

- `begin()` of a `TransactionalState` with a hooked property fails, because PHP cannot unset it, and leaves the object
  hydrating. Such a class has never worked.
- The `taskId` of an event wait stays -1 when its timer is armed later. The SDK does not read it.

### Not confirmed

- A wake of a Host loop that runs after its wait was given up: the wake and the wait would have to end in one `pump()`.
- Two writes of one cache key, or a write and a delete, that overtake each other: only the order of the calls decides.

### How this was checked

Random sequences against the real classes: 16,000 trees of Groups, 10,000 sequences of frames and calls on an HTTP/2
connection, 2,000 runs of topic and actor workers with stops, drains and lost connections, 8,000 runs of two Tasks on one
Transactional state. `tests/Actors/Internal/*ScheduleTest.php` explore the interleavings of turns on one
actor on every test run.

# What the SDK supports

The features of Dapr 1.19 that this SDK offers, and what is missing. *Alpha* means that Dapr itself may still change the
feature, so the [stability promise](client.md#api-stability) does not cover it.

## Supported

| Area | You can | In Dapr |
| --- | --- | --- |
| [Service invocation](building-blocks.md#service-invocation) | call other apps over HTTP, and serve their calls | stable |
| [State](building-blocks.md#state) | read and write one or many keys, detect conflicts, change several keys together | stable |
| [State queries](building-blocks.md#queries) | search by the fields of the values, if the store can | alpha |
| [Outbox](building-blocks.md#data-and-event-together-outbox) | save data and publish an event about it, without losing either | stable |
| [Publishing](pubsub.md#publishing) | send one or many events, with a CloudEvent of your own or raw data | stable |
| [Subscribing](pubsub.md#subscribing) | receive events one by one or in bulk, with routing rules and dead letters | stable |
| [Subscribing without a web server](pubsub.md#receiving-events-without-a-web-server) | receive events in a worker | alpha |
| [Bindings](building-blocks.md#bindings) | send to outside systems and receive from them | stable |
| [Secrets](building-blocks.md#secrets) | read one or all | stable |
| [Configuration](building-blocks.md#configuration) | read settings and follow their changes | stable |
| [Jobs](building-blocks.md#jobs) | run something later or regularly, list and delete jobs | stable |
| [Actors](actors.md) | state, timers, reminders, reentrancy, typed proxies | stable |
| [Actors without a web server](actors.md#hosting-actors-without-a-web-server) | host actors in a worker | alpha |
| [Workflows](workflows.md) | activities, timers, events, retries, child workflows, parallel steps | stable |
| [Workflow management](workflows.md#managing-instances) | start now or later, pause, stop, list, inspect and rerun, also in another app | stable |
| [Changing workflows](workflows.md#changing-a-workflow) | patches and named versions for instances that are running | stable |
| [Workflows across apps](workflows.md#in-another-app) | call steps of other apps, share the history with them | stable |
| [MCP tools](workflows.md#tools-of-an-mcp-server) | call the tools of an MCP server as workflows | stable |
| [Tracing](integration.md#tracing) | keep one trace across apps, and record spans with OpenTelemetry | stable |
| [Distributed lock](building-blocks.md#distributed-lock) | let only one process do something | alpha |
| [Cryptography](building-blocks.md#cryptography) | encrypt data and streams with a key that the app never sees | alpha |
| [Conversation](building-blocks.md#conversation) | talk to language models, let them call functions, get JSON | alpha |
| [Sidecar](client.md#waiting-for-and-stopping-the-sidecar) | wait until it is ready, stop it, read and extend its metadata, protect both ways with [tokens](integration.md#tokens) | stable |
| [Binary store, search, vectors](building-blocks.md#alpha-data-apis) | store files, search text, compare vectors | alpha |

On top of that, the SDK has bundles for [Symfony](integration.md#symfony) and [Laravel](integration.md#laravel),
[concurrent calls](concurrency.md), and [stand-ins for Dapr in unit tests](testing.md).

## Not supported

| Missing | What to do instead |
| --- | --- |
| The low-level crypto calls (*subtle crypto*): sign, verify, wrap a key, read a public key | Dapr contains them only in builds of its own developers; a released one answers `501`. [Encrypt and decrypt](building-blocks.md#cryptography) work |
| Calling the gRPC services of another app through Dapr | Offer the method over HTTP, or call it with a gRPC client of your own |
| An expiry time for single keys of an actor's state (preview in Dapr 1.19) | Store the time with the value, and delete it with a [reminder](actors.md#timers-and-reminders) |
| Different settings, such as timeouts or reentrancy, for the actor types of one app | Host the types in separate apps |
| Moving large workflow inputs and results to another store | Save them in a [state](building-blocks.md#state) or [binary store](building-blocks.md#binary-store) and pass the key |
| Loading secrets into the configuration of Symfony or Laravel | Read them with the [client](building-blocks.md#secrets) where you need them, or let Kubernetes set variables |
| Sending an event from a workflow to another one | [Raise it in an activity](workflows.md#without-waiting-for-it). Dapr 1.19 rejects the direct way |
| A result or a reason when you terminate or suspend a workflow | [Send an event](workflows.md#waiting-for-an-event), and let the workflow end itself |
| Workflows on a schedule | Dapr 1.19 cannot do it. Start them from a [job](building-blocks.md#jobs) |
| Workflows with a priority or in a fixed order | Needs a later version of Dapr |

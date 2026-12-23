# Workflow Example

[worker.php](worker.php) hosts an approval workflow, and [index.php](index.php) starts an instance and controls
it: pausing, resuming, approving, and terminating it. It then reads the history of the instance, runs the workflow again from
one of its steps, and purges both instances.

From the repository root, with the Dapr CLI installed (`dapr init`), start the worker with its sidecar:

```bash
dapr run --app-id approvals --dapr-http-port 3500 --dapr-grpc-port 50001 -- php examples/workflow/worker.php
```

In another terminal:

```bash
DAPR_HTTP_PORT=3500 DAPR_GRPC_PORT=50001 php examples/workflow/index.php
```

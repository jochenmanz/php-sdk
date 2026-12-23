# Workflow Example

[worker.php](worker.php) hosts an approval workflow, and [index.php](index.php) starts an instance and controls it
over HTTP: pausing, resuming, approving, terminating, and purging it.

From the repository root, with the Dapr CLI installed (`dapr init`), start the worker with its sidecar:

```bash
dapr run --app-id approvals --dapr-http-port 3500 -- php examples/workflow/worker.php
```

In another terminal:

```bash
DAPR_HTTP_PORT=3500 php examples/workflow/index.php
```

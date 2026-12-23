# Workflow example

[worker.php](worker.php) serves an approval workflow, and [index.php](index.php) starts an instance and steers it over HTTP:
it pauses, resumes, approves, terminates and purges it.

From the repository root, with the Dapr CLI installed (`dapr init`), start the worker with its sidecar:

```bash
dapr run --app-id approvals --dapr-http-port 3500 -- php examples/workflow/worker.php
```

In another terminal:

```bash
DAPR_HTTP_PORT=3500 php examples/workflow/index.php
```

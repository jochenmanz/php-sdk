# Managing workflows

Run the worker separately. This SDK manages instances over HTTP and cannot execute activities or orchestrators.

```php
$client = \Dapr\Client\DaprClient::create();
$id = $client->workflow->scheduleNewWorkflow('Checkout', input: ['item' => 'book']);
$state = $client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 120); // throws WaitTimedOut

match ($state->runtimeStatus) {
    \Dapr\Workflow\WorkflowStatus::COMPLETED => $receipt = $state->getOutput(),
    \Dapr\Workflow\WorkflowStatus::FAILED => throw new RuntimeException($state->getFailureMessage() ?? 'failed'),
    default => null,
};

```

For running instances use `raiseEvent()`, `suspendWorkflow()`, `resumeWorkflow()` or `terminateWorkflow()`. Use `purgeWorkflow()` after completion.

`getWorkflowState()` reports `WorkflowStatus::STALLED` (nonterminal) when an instance requires a workflow version the
app does not provide. An unrecognized runtime status throws a `Dapr\Exceptions\DaprException` naming the status.
